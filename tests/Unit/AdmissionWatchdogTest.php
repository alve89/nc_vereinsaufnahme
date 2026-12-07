<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use RuntimeException;
use OCA\Vereinsaufnahme\BackgroundJob\AdmissionWatchdogJob;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AdmissionFailureService;
use OCA\Vereinsaufnahme\Service\AdmissionScheduler;
use OCA\Vereinsaufnahme\Service\AdmissionWatchdog;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AdmissionWatchdogTest extends TestCase {

    private const NOW = 1_800_000_000;

    private static function app(
        int $id,
        string $status,
        ?string $step = null,
        array $set = []
    ): Application {

        $a = new Application();
        $a->setId($id);
        $a->setStatus($status);
        $a->setIntegrationStep($step);
        $a->setDecidedAt($set['decidedAt'] ?? self::NOW - 3600);
        $a->setUpdatedAt($set['updatedAt'] ?? self::NOW - 7200);
        $a->setProcessingError($set['error'] ?? null);
        $a->setCompletedAt($set['completedAt'] ?? null);

        return $a;
    }

    /**
     * @param list<Application> $applications
     */
    private function createFixture(array $applications, array $options = []): array {

        $world = (object)[
            'apps' => [],
            'scheduled' => [],
            'recorded' => [],
            'locks' => [],
            'log' => [],
            'errors' => 0,
        ];

        foreach ($applications as $a) {
            $world->apps[$a->getId()] = $a;
        }

        $scheduler = $this->createStub(AdmissionScheduler::class);
        $scheduler->method('isEnabled')->willReturn($options['enabled'] ?? true);
        $scheduler->method('schedule')->willReturnCallback(
            static function (int $id) use ($world, $options): bool {
                $world->scheduled[] = $id;

                return $options['scheduleResult'] ?? true;
            }
        );

        $mapper = $this->createStub(ApplicationMapper::class);

        $mapper->method('findByStatus')->willReturnCallback(
            static function (string $status) use ($world, $options): array {
                if (in_array($status, $options['loadFails'] ?? [], true)) {
                    throw new RuntimeException('db');
                }

                return array_values(array_filter(
                    $world->apps,
                    static fn (Application $a) => $a->getStatus() === $status
                ));
            }
        );

        $mapper->method('find')->willReturnCallback(
            static function (int $id) use ($world, $options): Application {
                // A concurrent run may have moved on before the lock.
                if (isset($options['changedBeforeLock'][$id])) {
                    $options['changedBeforeLock'][$id]($world->apps[$id]);
                }

                $world->log[] = 'find:' . $id;

                return $world->apps[$id];
            }
        );

        $locking = $this->createStub(ILockingProvider::class);

        $locking->method('acquireLock')->willReturnCallback(
            static function (string $path, int $type) use ($world, $options): void {
                self::assertSame(ILockingProvider::LOCK_EXCLUSIVE, $type);

                if (in_array($path, $options['locked'] ?? [], true)) {
                    throw new LockedException($path);
                }

                if ($options['lockBroken'] ?? false) {
                    throw new RuntimeException('memcache');
                }

                $world->locks[$path] = true;
                $world->log[] = 'lock:' . $path;
            }
        );

        $locking->method('releaseLock')->willReturnCallback(
            static function (string $path) use ($world): void {
                unset($world->locks[$path]);
                $world->log[] = 'unlock:' . $path;
            }
        );

        $failure = $this->createStub(AdmissionFailureService::class);
        $failure->method('record')->willReturnCallback(
            static function (int $id, \Throwable $e) use ($world, $options): ?string {
                // Only while the run lock is held.
                self::assertArrayHasKey('vereinsaufnahme/admission/' . $id, $world->locks);
                self::assertInstanceOf(DomainException::class, $e);

                if ($options['recordFails'] ?? false) {
                    throw new RuntimeException('db');
                }

                $world->recorded[] = [$id, $e->getMessage()];

                return $options['recordResult'] ?? $e->getMessage();
            }
        );

        $time = $this->createStub(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function () use ($world): void {
                $world->errors++;
            }
        );

        return [
            'watchdog' => new AdmissionWatchdog(
                $scheduler,
                $mapper,
                $locking,
                $failure,
                $time,
                $logger
            ),
            'world' => $world,
        ];
    }

    // ----- lost starts -----

    public function testLostStartIsQueued(): void {

        $f = $this->createFixture([self::app(7, Application::STATUS_APPROVED)]);

        self::assertSame(
            ['started' => [7], 'stopped' => []],
            $f['watchdog']->check()
        );
        self::assertSame([7], $f['world']->scheduled);
        self::assertSame([], $f['world']->recorded);
    }

    #[DataProvider('notLostStarts')]
    public function testNoStart(Application $application): void {

        $f = $this->createFixture([$application]);

        $f['watchdog']->check();

        self::assertSame([], $f['world']->scheduled);
    }

    public static function notLostStarts(): array {
        $approved = Application::STATUS_APPROVED;

        return [
            'just approved' => [self::app(7, $approved, null, ['decidedAt' => self::NOW - 60])],
            'grace boundary' => [self::app(7, $approved, null, ['decidedAt' => self::NOW - AdmissionWatchdog::START_GRACE + 1])],
            'too old' => [self::app(7, $approved, null, ['decidedAt' => self::NOW - AdmissionWatchdog::START_WINDOW - 1])],
            'stopped' => [self::app(7, $approved, null, ['error' => 'x'])],
            'pending vote' => [self::app(7, Application::STATUS_PENDING_VOTE)],
            'rejected' => [self::app(7, Application::STATUS_REJECTED)],
            'completed' => [self::app(7, Application::STATUS_COMPLETED, 'completed', ['completedAt' => 1])],
            'already started' => [self::app(7, Application::STATUS_PROCESSING, 'validated', ['updatedAt' => self::NOW - 60])],
        ];
    }

    public function testStartWindowBoundariesAreIncluded(): void {

        $f = $this->createFixture([
            self::app(7, Application::STATUS_APPROVED, null, ['decidedAt' => self::NOW - AdmissionWatchdog::START_GRACE]),
            self::app(8, Application::STATUS_APPROVED, null, ['decidedAt' => self::NOW - AdmissionWatchdog::START_WINDOW]),
        ]);

        $f['watchdog']->check();

        self::assertSame([7, 8], $f['world']->scheduled);
    }

    public function testFailedQueueingIsNotReportedAsStarted(): void {

        $f = $this->createFixture(
            [self::app(7, Application::STATUS_APPROVED)],
            ['scheduleResult' => false]
        );

        self::assertSame([], $f['watchdog']->check()['started']);
    }

    // ----- interrupted runs -----

    #[DataProvider('interruptedRuns')]
    public function testInterruptedRunIsStopped(Application $application): void {

        $f = $this->createFixture([$application]);

        self::assertSame(
            ['started' => [], 'stopped' => [7]],
            $f['watchdog']->check()
        );
        self::assertSame([[7, AdmissionWatchdog::INTERRUPTED]], $f['world']->recorded);
        // Never resumed automatically.
        self::assertSame([], $f['world']->scheduled);
        self::assertSame([], $f['world']->locks);
    }

    public static function interruptedRuns(): array {
        $processing = Application::STATUS_PROCESSING;

        return [
            'number reserved' => [self::app(7, $processing, 'number_reserved')],
            'account pending' => [self::app(7, $processing, 'account_pending')],
            'invitation pending' => [self::app(7, $processing, 'invitation_pending')],
            'claimed, still approved' => [self::app(7, Application::STATUS_APPROVED, 'validated')],
            'stale boundary' => [self::app(7, $processing, 'validated', ['updatedAt' => self::NOW - AdmissionWatchdog::STALE_AFTER])],
        ];
    }

    #[DataProvider('activeRuns')]
    public function testActiveOrFinishedRunIsLeftAlone(Application $application): void {

        $f = $this->createFixture([$application]);

        $f['watchdog']->check();

        self::assertSame([], $f['world']->recorded);
        self::assertSame([], $f['world']->scheduled);
    }

    public static function activeRuns(): array {
        $processing = Application::STATUS_PROCESSING;

        return [
            'recent progress' => [self::app(7, $processing, 'validated', ['updatedAt' => self::NOW - AdmissionWatchdog::STALE_AFTER + 1])],
            'already stopped' => [self::app(7, $processing, 'validated', ['error' => 'x'])],
            'completed step' => [self::app(7, $processing, 'completed')],
            'completed at' => [self::app(7, $processing, 'invitation_sent', ['completedAt' => 1])],
            'completed status' => [self::app(7, Application::STATUS_COMPLETED, 'completed', ['completedAt' => 1])],
        ];
    }

    public function testRunningAdmissionIsNotStopped(): void {

        $f = $this->createFixture(
            [self::app(7, Application::STATUS_PROCESSING, 'validated')],
            ['locked' => ['vereinsaufnahme/admission/7']]
        );

        self::assertSame([], $f['watchdog']->check()['stopped']);
        self::assertSame([], $f['world']->recorded);
        self::assertSame(0, $f['world']->errors);
    }

    public function testProgressBeforeLockIsRespected(): void {

        $f = $this->createFixture(
            [self::app(7, Application::STATUS_PROCESSING, 'validated')],
            ['changedBeforeLock' => [
                7 => static fn (Application $a) => $a->setUpdatedAt(self::NOW),
            ]]
        );

        self::assertSame([], $f['watchdog']->check()['stopped']);
        self::assertSame([], $f['world']->recorded);
        self::assertSame(
            [
                'lock:vereinsaufnahme/admission/7',
                'find:7',
                'unlock:vereinsaufnahme/admission/7',
            ],
            $f['world']->log
        );
    }

    public function testExistingStopReasonIsNotReportedAsNewStop(): void {

        $f = $this->createFixture(
            [self::app(7, Application::STATUS_PROCESSING, 'validated')],
            ['recordResult' => 'Erster Grund.']
        );

        self::assertSame([], $f['watchdog']->check()['stopped']);
    }

    // ----- failures and switches -----

    public function testDisabledDoesNothing(): void {

        $f = $this->createFixture(
            [
                self::app(7, Application::STATUS_APPROVED),
                self::app(8, Application::STATUS_PROCESSING, 'validated'),
            ],
            ['enabled' => false]
        );

        self::assertSame(['started' => [], 'stopped' => []], $f['watchdog']->check());
        self::assertSame([], $f['world']->scheduled);
        self::assertSame([], $f['world']->recorded);
        self::assertSame([], $f['world']->log);
    }

    #[DataProvider('failures')]
    public function testFailuresAreLoggedAndOthersContinue(array $options, int $errors): void {

        $f = $this->createFixture(
            [
                self::app(7, Application::STATUS_PROCESSING, 'validated'),
                self::app(8, Application::STATUS_APPROVED),
            ],
            $options
        );

        $result = $f['watchdog']->check();

        self::assertSame([], $result['stopped']);
        self::assertSame([8], $result['started']);
        self::assertSame($errors, $f['world']->errors);
        self::assertSame([], $f['world']->locks);
    }

    public static function failures(): array {
        return [
            'lock broken' => [['lockBroken' => true], 1],
            'record fails' => [['recordFails' => true], 1],
            'processing list fails' => [['loadFails' => [Application::STATUS_PROCESSING]], 1],
        ];
    }

    public function testApprovedListFailureStillChecksRuns(): void {

        $f = $this->createFixture(
            [self::app(7, Application::STATUS_PROCESSING, 'validated')],
            ['loadFails' => [Application::STATUS_APPROVED]]
        );

        self::assertSame([7], $f['watchdog']->check()['stopped']);
        self::assertSame(2, $f['world']->errors);
    }

    // ----- job -----

    public function testJobRunsEveryQuarterHourWithoutParallelRuns(): void {

        $watchdog = $this->createMock(AdmissionWatchdog::class);
        $watchdog->expects(self::once())->method('check')
            ->willReturn(['started' => [], 'stopped' => []]);

        $job = new AdmissionWatchdogJob($this->createStub(ITimeFactory::class), $watchdog);

        self::assertSame(900, $job->getInterval());
        self::assertFalse($job->getAllowParallelRuns());

        (new \ReflectionMethod($job, 'run'))->invoke($job, null);
    }
}
