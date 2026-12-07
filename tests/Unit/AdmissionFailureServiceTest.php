<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AdmissionFailureService;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCP\DB\IResult;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AdmissionFailureServiceTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'logs' => [],
            'stored' => null,
            'notified' => [],
            'clearedNotifications' => [],
        ];

        $a = new Application();
        $a->setId(7);
        $a->setStatus($options['status'] ?? Application::STATUS_PROCESSING);
        $a->setIntegrationStep($options['step'] ?? 'member_created');
        $a->setProcessingError($options['error'] ?? null);
        $a->setCompletedAt($options['completedAt'] ?? null);
        $a->setUpdatedAt(1);

        $world->stored = $a;

        $db = $this->createStub(IDBConnection::class);
        $result = $this->createStub(IResult::class);
        $mapper = $this->createStub(ApplicationMapper::class);
        $logger = $this->createStub(LoggerInterface::class);

        $db->method('inTransaction')
            ->willReturn($options['inTransaction'] ?? false);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(
                static function () use ($world, $method, $options): void {
                    if (($options['failOn'] ?? null) === $method) {
                        throw new RuntimeException($method . ' failed');
                    }
                    $world->log[] = $method;
                }
            );
        }

        if (isset($options['queryFails'])) {
            $db->method('executeQuery')
                ->willThrowException($options['queryFails']);
        } else {
            $db->method('executeQuery')->willReturn($result);
        }

        $result->method('fetchOne')->willReturn(
            array_key_exists('lockedId', $options)
                ? $options['lockedId']
                : 7
        );

        $mapper->method('find')->willReturnCallback(
            static fn () => clone $world->stored
        );

        $mapper->method('update')->willReturnCallback(
            static function (Application $app) use ($world, $options) {
                if ($options['updateFails'] ?? false) {
                    throw new RuntimeException('Update failed');
                }

                $world->log[] = 'update';
                $world->stored = clone $app;

                return $app;
            }
        );

        foreach (['warning', 'error', 'info'] as $level) {
            $logger->method($level)->willReturnCallback(
                static function ($message, array $context = []) use (
                    $world,
                    $level
                ): void {
                    $world->logs[] = [$level, $message, $context];
                }
            );
        }

        $notifications = $this->createStub(NotificationService::class);

        $notifications->method('notifyStop')->willReturnCallback(
            static function (Application $app, string $reason) use ($world, $options): void {
                // Only after the stop was committed.
                $world->notified[] = [
                    $app->getId(),
                    $reason,
                    end($world->log),
                ];

                if ($options['notifyFails'] ?? false) {
                    throw new RuntimeException('notify');
                }
            }
        );

        $notifications->method('clearStop')->willReturnCallback(
            static function (int $id) use ($world): void {
                $world->clearedNotifications[] = [$id, end($world->log)];
            }
        );

        return [
            'service' => new AdmissionFailureService(
                $db,
                $mapper,
                $logger,
                $notifications
            ),
            'world' => $world,
        ];
    }

    // ----- describe -----

    public function testDomainMessageIsShown(): void {

        $f = $this->createFixture();

        self::assertSame(
            'Der Beitragsbeginn liegt in der Vergangenheit.',
            $f['service']->describe(new DomainException(
                "  Der Beitragsbeginn liegt\n in der   Vergangenheit.  "
            ))
        );
    }

    #[DataProvider('technicalErrors')]
    public function testTechnicalErrorIsHidden(\Throwable $error): void {

        $f = $this->createFixture();

        self::assertSame(
            AdmissionFailureService::TECHNICAL_ERROR,
            $f['service']->describe($error)
        );
    }

    public static function technicalErrors(): array {
        return [
            'runtime' => [new RuntimeException(
                'SQLSTATE: Duplicate entry peter@example.org'
            )],
            'native argument' => [new InvalidArgumentException(
                'Dieses Nextcloud-Konto ist bereits mit Peter Meier verknüpft'
            )],
            'logic' => [new LogicException('Transaktion aktiv')],
            'json' => [new \JsonException('Syntax error')],
            'type error' => [new \TypeError('x')],
            'empty domain' => [new DomainException('   ')],
        ];
    }

    public function testLongMessageIsShortened(): void {

        $f = $this->createFixture();

        $message = $f['service']->describe(
            new DomainException(str_repeat('ä', 700))
        );

        self::assertSame(500, mb_strlen($message));
        self::assertStringEndsWith('…', $message);
    }

    // ----- record -----

    #[DataProvider('stoppableStatuses')]
    public function testRecordStop(string $status): void {

        $f = $this->createFixture(['status' => $status]);

        $stored = $f['service']->record(
            7,
            new DomainException('Name vergeben.')
        );

        self::assertSame('Name vergeben.', $stored);
        self::assertSame(
            'Name vergeben.',
            $f['world']->stored->getProcessingError()
        );
        self::assertSame($status, $f['world']->stored->getStatus());
        self::assertSame(
            'member_created',
            $f['world']->stored->getIntegrationStep()
        );
        self::assertGreaterThan(1, $f['world']->stored->getUpdatedAt());
        self::assertSame(
            ['beginTransaction', 'update', 'commit'],
            $f['world']->log
        );
        self::assertSame(
            [[7, 'Name vergeben.', 'commit']],
            $f['world']->notified
        );
    }

    public function testNotificationFailureKeepsStop(): void {

        $f = $this->createFixture(['notifyFails' => true]);

        self::assertSame(
            'Grund.',
            $f['service']->record(7, new DomainException('Grund.'))
        );
        self::assertSame('Grund.', $f['world']->stored->getProcessingError());
        self::assertCount(1, $f['world']->notified);
    }

    public static function stoppableStatuses(): array {
        return [
            [Application::STATUS_APPROVED],
            [Application::STATUS_PROCESSING],
        ];
    }

    public function testRecordTechnicalStopHidesDetails(): void {

        $f = $this->createFixture();

        $f['service']->record(
            7,
            new RuntimeException('SQLSTATE secret peter@example.org')
        );

        self::assertSame(
            AdmissionFailureService::TECHNICAL_ERROR,
            $f['world']->stored->getProcessingError()
        );
        self::assertSame(
            AdmissionFailureService::TECHNICAL_ERROR,
            $f['world']->notified[0][1]
        );

        foreach ($f['world']->logs as [, , $context]) {
            self::assertStringNotContainsString(
                'peter@example.org',
                json_encode($context)
            );
        }

        self::assertSame(
            RuntimeException::class,
            $f['world']->logs[0][2]['exceptionClass']
        );
    }

    public function testFirstReasonIsKept(): void {

        $f = $this->createFixture(['error' => 'Erster Grund.']);

        self::assertSame(
            'Erster Grund.',
            $f['service']->record(7, new DomainException('Zweiter Grund.'))
        );
        self::assertSame(
            'Erster Grund.',
            $f['world']->stored->getProcessingError()
        );
        self::assertNotContains('update', $f['world']->log);
        // Already reported with the first reason.
        self::assertSame([], $f['world']->notified);
    }

    public function testRepeatedRecordIsStable(): void {

        $f = $this->createFixture();

        $f['service']->record(7, new DomainException('Grund.'));
        $f['service']->record(7, new DomainException('Grund.'));

        self::assertSame(
            1,
            count(array_keys($f['world']->log, 'update', true))
        );
        self::assertCount(1, $f['world']->notified);
    }

    #[DataProvider('notStoppable')]
    public function testRecordIgnoresFinishedApplications(array $options): void {

        $f = $this->createFixture($options);

        self::assertNull(
            $f['service']->record(7, new DomainException('Grund.'))
        );
        self::assertNull($f['world']->stored->getProcessingError());
        self::assertNotContains('update', $f['world']->log);
        self::assertSame([], $f['world']->notified);
    }

    public static function notStoppable(): array {
        return [
            [['status' => Application::STATUS_COMPLETED]],
            [['status' => Application::STATUS_REJECTED]],
            [['status' => Application::STATUS_PENDING_VOTE]],
            [['status' => 'failed']],
            [['completedAt' => 123]],
            [['lockedId' => false]],
            [['lockedId' => 8]],
        ];
    }

    #[DataProvider('recordFailures')]
    public function testRecordNeverThrows(array $options): void {

        $f = $this->createFixture($options);

        self::assertNull(
            $f['service']->record(7, new DomainException('Grund.'))
        );

        self::assertContains(
            'error',
            array_column($f['world']->logs, 0)
        );
        self::assertSame([], $f['world']->notified);

        // The simulated mapper has no transaction; only check the
        // stored state where no update reached it.
        if (($options['failOn'] ?? null) !== 'commit') {
            self::assertNull($f['world']->stored->getProcessingError());
        } else {
            self::assertContains('rollBack', $f['world']->log);
        }
    }

    public static function recordFailures(): array {
        return [
            'active transaction' => [['inTransaction' => true]],
            'update fails' => [['updateFails' => true]],
            'lock fails' => [['queryFails' => new RuntimeException('x')]],
            'commit fails' => [['failOn' => 'commit']],
            'begin fails' => [['failOn' => 'beginTransaction']],
        ];
    }

    public function testRecordInvalidId(): void {

        $f = $this->createFixture();

        self::assertNull(
            $f['service']->record(0, new DomainException('Grund.'))
        );
        self::assertSame([], $f['world']->log);
    }

    // ----- clear -----

    public function testClearStop(): void {

        $f = $this->createFixture(['error' => 'Grund.']);

        $f['service']->clear(7, 'admin.user');

        self::assertNull($f['world']->stored->getProcessingError());
        self::assertSame(
            'member_created',
            $f['world']->stored->getIntegrationStep()
        );
        self::assertSame(
            ['beginTransaction', 'update', 'commit'],
            $f['world']->log
        );
        self::assertSame('admin.user', $f['world']->logs[0][2]['actor']);
        self::assertSame([[7, 'commit']], $f['world']->clearedNotifications);
    }

    #[DataProvider('invalidClears')]
    public function testInvalidClear(array $options, int $id = 7): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->clear($id, 'admin.user');
            self::fail('Expected exception');
        } catch (DomainException $e) {
            self::assertNotContains('update', $f['world']->log);
            self::assertNotContains('commit', $f['world']->log);
            self::assertSame([], $f['world']->clearedNotifications);
        }
    }

    public static function invalidClears(): array {
        return [
            'no stop' => [[]],
            'completed' => [['error' => 'x', 'status' => Application::STATUS_COMPLETED]],
            'completed at' => [['error' => 'x', 'completedAt' => 5]],
            'rejected' => [['error' => 'x', 'status' => Application::STATUS_REJECTED]],
            'not found' => [['error' => 'x', 'lockedId' => false]],
            'invalid id' => [['error' => 'x'], 0],
        ];
    }

    public function testClearInTransactionFails(): void {

        $f = $this->createFixture([
            'error' => 'x',
            'inTransaction' => true,
        ]);

        $this->expectException(LogicException::class);

        $f['service']->clear(7, 'admin.user');
    }

    public function testClearUpdateFailureRollsBack(): void {

        $f = $this->createFixture(['error' => 'x', 'updateFails' => true]);

        try {
            $f['service']->clear(7, 'admin.user');
            self::fail('Expected exception');
        } catch (RuntimeException $e) {
            self::assertContains('rollBack', $f['world']->log);
            self::assertSame('x', $f['world']->stored->getProcessingError());
            self::assertSame([], $f['world']->clearedNotifications);
        }
    }
}
