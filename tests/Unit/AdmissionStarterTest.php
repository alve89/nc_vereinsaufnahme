<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AdmissionRunner;
use OCA\Vereinsaufnahme\Service\AdmissionScheduler;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Direct start of the admission in the current request, with the
 * background job only for admissions that did not begin at all.
 */
final class AdmissionStarterTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)['log' => [], 'errors' => []];

        $scheduler = $this->createStub(AdmissionScheduler::class);
        $scheduler->method('isEnabled')->willReturn($options['enabled'] ?? true);
        $scheduler->method('schedule')->willReturnCallback(
            static function (int $id) use ($world, $options): bool {
                $world->log[] = 'schedule:' . $id;

                return $options['queued'] ?? true;
            }
        );

        $runner = $this->createStub(AdmissionRunner::class);
        $runner->method('run')->willReturnCallback(
            static function (int $id) use ($world): ?string {
                $world->log[] = 'run:' . $id;

                return null;
            }
        );

        // State of the application after the run.
        $application = new Application();
        $application->setId(7);
        $application->setStatus($options['status'] ?? Application::STATUS_APPROVED);
        $application->setIntegrationStep($options['step'] ?? null);
        $application->setProcessingError($options['error'] ?? null);
        $application->setCompletedAt($options['completedAt'] ?? null);

        $applications = $this->createStub(ApplicationMapper::class);

        if ($options['findFails'] ?? false) {
            $applications->method('find')->willThrowException(new RuntimeException('SQLSTATE secret'));
        } else {
            $applications->method('find')->willReturn($application);
        }

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->errors[] = [$message, $context];
            }
        );

        $starter = new class($scheduler, $runner, $applications, $logger, $world) extends AdmissionStarter {

            public function __construct($scheduler, $runner, $applications, $logger, private object $world) {
                parent::__construct($scheduler, $runner, $applications, $logger);
            }

            protected function keepRunning(): void {
                $this->world->log[] = 'keepRunning';
            }
        };

        return ['starter' => $starter, 'world' => $world];
    }

    public function testRunsDirectly(): void {

        $f = $this->createFixture(['status' => Application::STATUS_COMPLETED, 'step' => 'completed', 'completedAt' => 1]);

        self::assertTrue($f['starter']->start(7));
        self::assertSame(['keepRunning', 'run:7'], $f['world']->log);
    }

    #[DataProvider('begun')]
    public function testBegunAdmissionIsNeverQueued(array $state): void {

        $f = $this->createFixture($state);

        self::assertTrue($f['starter']->start(7));
        self::assertSame(['keepRunning', 'run:7'], $f['world']->log);
    }

    public static function begun(): array {
        return [
            'stopped before first step' => [['error' => 'Mitgliedsnummer fehlt.']],
            'stopped during run' => [['step' => 'member_created', 'error' => 'Gestoppt.']],
            'interrupted or still running' => [['step' => 'account_created']],
            'processing' => [['status' => Application::STATUS_PROCESSING, 'step' => 'member_created']],
            'completed' => [['completedAt' => 1]],
        ];
    }

    public function testNotBegunIsQueued(): void {

        $f = $this->createFixture();

        self::assertTrue($f['starter']->start(7));
        self::assertSame(['keepRunning', 'run:7', 'schedule:7'], $f['world']->log);
    }

    public function testQueueFailureIsReported(): void {

        $f = $this->createFixture(['queued' => false]);

        self::assertFalse($f['starter']->start(7));
    }

    #[DataProvider('notApproved')]
    public function testOnlyApprovedApplicationsAreQueued(string $status): void {

        $f = $this->createFixture(['status' => $status]);

        $f['starter']->start(7);

        self::assertNotContains('schedule:7', $f['world']->log);
    }

    public static function notApproved(): array {
        return [
            [Application::STATUS_PENDING_VOTE],
            [Application::STATUS_REJECTED],
            [Application::STATUS_COMPLETED],
        ];
    }

    public function testDisabledDoesNothing(): void {

        $f = $this->createFixture(['enabled' => false]);

        self::assertFalse($f['starter']->start(7));
        self::assertFalse($f['starter']->isEnabled());
        self::assertSame([], $f['world']->log);
    }

    #[DataProvider('invalidIds')]
    public function testInvalidIdDoesNothing(int $id): void {

        $f = $this->createFixture();

        self::assertFalse($f['starter']->start($id));
        self::assertSame([], $f['world']->log);
    }

    public static function invalidIds(): array {
        return [[0], [-1]];
    }

    public function testUnreadableStateIsLoggedAndNotQueued(): void {

        $f = $this->createFixture(['findFails' => true]);

        self::assertFalse($f['starter']->start(7));
        self::assertNotContains('schedule:7', $f['world']->log);
        self::assertSame(7, $f['world']->errors[0][1]['applicationId']);
        self::assertStringNotContainsString('secret', json_encode($f['world']->errors));
    }

    public function testEnabledIsDelegated(): void {

        self::assertTrue($this->createFixture()['starter']->isEnabled());
    }

    public function testRequestKeepsRunning(): void {

        $starter = new AdmissionStarter(
            $this->createStub(AdmissionScheduler::class),
            $this->createStub(AdmissionRunner::class),
            $this->createStub(ApplicationMapper::class),
            $this->createStub(LoggerInterface::class)
        );
        $method = new \ReflectionMethod(AdmissionStarter::class, 'keepRunning');

        $abort = ignore_user_abort();
        $limit = ini_get('max_execution_time');

        try {
            // Short web limit is raised, browser abort is ignored.
            ini_set('max_execution_time', '30');
            ignore_user_abort(false);
            $method->invoke($starter);

            self::assertSame(1, ignore_user_abort());
            self::assertSame((string)AdmissionStarter::TIME_LIMIT, ini_get('max_execution_time'));

            // Unlimited (CLI, background job) stays unlimited.
            ini_set('max_execution_time', '0');
            $method->invoke($starter);

            self::assertSame('0', ini_get('max_execution_time'));

            // A longer limit is not shortened.
            ini_set('max_execution_time', '600');
            $method->invoke($starter);

            self::assertSame('600', ini_get('max_execution_time'));
        } finally {
            ignore_user_abort((bool)$abort);
            set_time_limit((int)$limit);
        }
    }
}
