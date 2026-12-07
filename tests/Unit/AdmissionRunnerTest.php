<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use RuntimeException;
use OCA\Vereinsaufnahme\BackgroundJob\ProcessAdmissionJob;
use OCA\Vereinsaufnahme\Service\AdmissionProcessor;
use OCA\Vereinsaufnahme\Service\AdmissionRunner;
use OCA\Vereinsaufnahme\Service\AdmissionScheduler;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AdmissionRunnerTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'jobs' => $options['existingJobs'] ?? [],
            'locks' => [],
        ];

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')
            ->willReturn($options['enabled'] ?? 'yes');

        $jobs = $this->createStub(IJobList::class);

        $jobs->method('has')->willReturnCallback(
            static fn ($job, $argument) =>
                in_array([$job, $argument], $world->jobs, true)
        );

        $jobs->method('add')->willReturnCallback(
            static function ($job, $argument = null) use ($world, $options): void {
                if ($options['addFails'] ?? false) {
                    throw new RuntimeException('db');
                }

                $world->jobs[] = [$job, $argument];
            }
        );

        $locking = $this->createStub(ILockingProvider::class);

        $locking->method('acquireLock')->willReturnCallback(
            static function (string $path, int $type) use ($world, $options): void {
                self::assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);

                if (isset($options['lockFails'])) {
                    throw $options['lockFails'];
                }

                $world->log[] = 'lock:' . $path;
                $world->locks[$path] = true;
            }
        );

        $locking->method('releaseLock')->willReturnCallback(
            static function (string $path) use ($world): void {
                $world->log[] = 'unlock:' . $path;
                unset($world->locks[$path]);
            }
        );

        $processor = $this->createStub(AdmissionProcessor::class);

        $processor->method('process')->willReturnCallback(
            static function (int $id) use ($world, $options) {
                self::assertArrayHasKey(
                    'vereinsaufnahme/admission/' . $id,
                    $world->locks
                );
                $world->log[] = 'process:' . $id;

                if (isset($options['processFails'])) {
                    throw $options['processFails'];
                }

                return 'completed';
            }
        );

        $logger = $this->createStub(LoggerInterface::class);

        $scheduler = new AdmissionScheduler($config, $jobs, $logger);

        return [
            'scheduler' => $scheduler,
            'runner' => new AdmissionRunner(
                $scheduler,
                $locking,
                $processor,
                $logger
            ),
            'world' => $world,
        ];
    }

    // ----- scheduler -----

    public function testScheduleQueuesJob(): void {

        $f = $this->createFixture();

        self::assertTrue($f['scheduler']->schedule(7));

        self::assertSame(
            [[ProcessAdmissionJob::class, ['applicationId' => 7]]],
            $f['world']->jobs
        );
    }

    public function testScheduleDoesNotQueueTwice(): void {

        $f = $this->createFixture();

        $f['scheduler']->schedule(7);
        self::assertTrue($f['scheduler']->schedule(7));
        $f['scheduler']->schedule(8);

        self::assertCount(2, $f['world']->jobs);
    }

    #[DataProvider('notScheduled')]
    public function testNothingIsQueued(array $options, int $id): void {

        $f = $this->createFixture($options);

        self::assertFalse($f['scheduler']->schedule($id));
        self::assertSame([], $f['world']->jobs);
    }

    public static function notScheduled(): array {
        return [
            'disabled' => [['enabled' => 'no'], 7],
            'disabled other value' => [['enabled' => 'true'], 7],
            'invalid id' => [[], 0],
            'queue fails' => [['addFails' => true], 7],
        ];
    }

    // ----- runner -----

    public function testRunProcessesUnderLock(): void {

        $f = $this->createFixture();

        self::assertSame('completed', $f['runner']->run(7));
        self::assertSame(
            [
                'lock:vereinsaufnahme/admission/7',
                'process:7',
                'unlock:vereinsaufnahme/admission/7',
            ],
            $f['world']->log
        );
    }

    #[DataProvider('processErrors')]
    public function testFailedRunReleasesLockAndDoesNotThrow(
        \Throwable $error
    ): void {

        $f = $this->createFixture(['processFails' => $error]);

        self::assertNull($f['runner']->run(7));
        self::assertSame(
            'unlock:vereinsaufnahme/admission/7',
            end($f['world']->log)
        );
        // Nothing is retried or queued again.
        self::assertSame([], $f['world']->jobs);
    }

    public static function processErrors(): array {
        return [
            [new DomainException('Gestoppt.')],
            [new RuntimeException('db')],
            [new \Error('fatal')],
        ];
    }

    #[DataProvider('lockErrors')]
    public function testLockedAdmissionIsSkipped(\Throwable $error): void {

        $f = $this->createFixture(['lockFails' => $error]);

        self::assertNull($f['runner']->run(7));
        self::assertNotContains('process:7', $f['world']->log);
    }

    public static function lockErrors(): array {
        return [
            'already running' => [new LockedException('vereinsaufnahme/admission/7')],
            'locking broken' => [new RuntimeException('memcache')],
        ];
    }

    #[DataProvider('notRun')]
    public function testRunDoesNothing(array $options, int $id): void {

        $f = $this->createFixture($options);

        self::assertNull($f['runner']->run($id));
        self::assertSame([], $f['world']->log);
    }

    public static function notRun(): array {
        return [
            'disabled' => [['enabled' => 'no'], 7],
            'invalid id' => [[], 0],
        ];
    }

    // ----- job -----

    #[DataProvider('jobArguments')]
    public function testJobArgument(mixed $argument, ?int $expected): void {

        $runner = $this->createMock(AdmissionRunner::class);

        if ($expected === null) {
            $runner->expects(self::never())->method('run');
        } else {
            $runner->expects(self::once())->method('run')->with($expected);
        }

        $job = new ProcessAdmissionJob(
            $this->createStub(ITimeFactory::class),
            $runner
        );

        $method = new \ReflectionMethod($job, 'run');
        $method->invoke($job, $argument);
    }

    public static function jobArguments(): array {
        return [
            'valid' => [['applicationId' => 7], 7],
            'string id' => [['applicationId' => '7'], null],
            'zero' => [['applicationId' => 0], null],
            'missing' => [[], null],
            'scalar' => [7, null],
            'null' => [null, null],
        ];
    }

    public function testJobDoesNotRunInParallel(): void {

        $job = new ProcessAdmissionJob(
            $this->createStub(ITimeFactory::class),
            $this->createStub(AdmissionRunner::class)
        );

        self::assertFalse($job->getAllowParallelRuns());
    }
}
