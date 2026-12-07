<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use RuntimeException;
use OCA\Vereinsaufnahme\Controller\ManagementController;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AdmissionFailureService;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use OCA\Vereinsaufnahme\Service\InvitationService;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Deleting an unprocessed application (test mode only).
 */
final class ManagementControllerDeleteTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)['log' => [], 'sql' => [], 'cleared' => [], 'logs' => []];

        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('vorstand.a');
        $user->method('isEnabled')->willReturn($options['enabled'] ?? true);

        $session = $this->createStub(IUserSession::class);
        $session->method('getUser')->willReturn(($options['loggedIn'] ?? true) ? $user : null);

        $groups = $this->createStub(IGroupManager::class);
        $groups->method('isInGroup')->willReturnCallback(
            static fn (string $uid, string $gid) => $gid === 'Vorstand' && ($options['board'] ?? true)
        );
        $groups->method('isAdmin')->willReturn(true);

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, $default = '') =>
                $key === 'test_mode' ? ($options['testMode'] ?? 'yes') : $default
        );

        $application = new Application();
        $application->setId(7);
        $application->setEmail('peter.meier@example.org');

        $applications = $this->createStub(ApplicationMapper::class);

        if ($options['notFound'] ?? false) {
            $applications->method('find')->willThrowException(new DoesNotExistException('none'));
        } else {
            $applications->method('find')->willReturn($application);
        }

        $db = $this->createStub(IDBConnection::class);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(
                static function () use ($world, $method): void {
                    $world->log[] = $method;
                }
            );
        }

        $db->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use ($world, $options): int {
                $kind = str_contains($sql, 'DELETE FROM') ? 'delete' : 'lock';
                $world->log[] = $kind;
                $world->sql[$kind] = [preg_replace('/\s+/', ' ', $sql), $params];

                if ($kind === 'delete' && ($options['deleteFails'] ?? false)) {
                    throw new RuntimeException('SQLSTATE peter.meier@example.org');
                }

                return $kind === 'delete' ? ($options['deleted'] ?? 1) : 1;
            }
        );

        $db->method('getQueryBuilder')->willReturnCallback(
            function () use ($world) {
                $qb = $this->createStub(IQueryBuilder::class);
                $expr = $this->createStub(IExpressionBuilder::class);
                $state = (object)['table' => null, 'param' => null];

                $qb->method('delete')->willReturnCallback(
                    static function (string $table) use ($qb, $state) {
                        $state->table = $table;

                        return $qb;
                    }
                );
                $qb->method('where')->willReturnSelf();
                $qb->method('expr')->willReturn($expr);
                $qb->method('createNamedParameter')->willReturnCallback(
                    static function ($value) use ($state) {
                        $state->param = $value;

                        return '?';
                    }
                );
                $expr->method('eq')->willReturn('x');
                $qb->method('executeStatement')->willReturnCallback(
                    static function () use ($world, $state): int {
                        $world->log[] = 'clean:' . $state->table . '=' . $state->param;

                        return 1;
                    }
                );

                return $qb;
            }
        );

        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('clearPending')->willReturnCallback(
            static function (int $id) use ($world, $options): void {
                $world->cleared[] = $id;

                if ($options['clearFails'] ?? false) {
                    throw new RuntimeException('notifications');
                }
            }
        );

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturnCallback(static fn (string $route) => '/' . $route);

        $logger = $this->createStub(LoggerInterface::class);

        foreach (['error', 'warning'] as $level) {
            $logger->method($level)->willReturnCallback(
                static function (string $message, array $context = []) use ($world, $level): void {
                    $world->logs[] = [$level, $message, $context];
                }
            );
        }

        return [
            'controller' => new ManagementController(
                'vereinsaufnahme',
                $this->createStub(IRequest::class),
                $config,
                $db,
                $groups,
                $session,
                $urls,
                $applications,
                $notifications,
                $logger,
                $this->createStub(AdmissionFailureService::class),
                $this->createStub(InvitationService::class),
                $this->createStub(AdmissionStarter::class)
            ),
            'world' => $world,
        ];
    }

    public function testDeleteUnprocessedApplication(): void {

        $f = $this->createFixture();

        $response = $f['controller']->delete(7, '1');
        $hash = hash('sha256', 'peter.meier@example.org');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/vereinsaufnahme.page.index', $response->getRedirectURL());
        self::assertSame(
            [
                'beginTransaction',
                'lock',
                'delete',
                'clean:va_tokens=7',
                'clean:va_votes=7',
                'clean:va_submission_locks=' . $hash,
                'commit',
            ],
            $f['world']->log
        );
        self::assertSame([$hash], $f['world']->sql['lock'][1]);

        // Only applications that were never processed.
        [$sql, $params] = $f['world']->sql['delete'];

        foreach ([
            'status IN (?, ?)',
            'member_id IS NULL',
            'nc_user_id IS NULL',
            'integration_step IS NULL',
            'processing_started_at IS NULL',
            'processing_attempts = 0',
        ] as $condition) {
            self::assertStringContainsString($condition, $sql);
        }

        self::assertSame(
            [7, Application::STATUS_PENDING_VERIFICATION, Application::STATUS_PENDING_VOTE],
            $params
        );
        self::assertSame([7], $f['world']->cleared);
    }

    #[DataProvider('forbidden')]
    public function testForbidden(array $options): void {

        $f = $this->createFixture($options);

        $response = $f['controller']->delete(7, '1');

        self::assertSame(403, $response->getStatus());
        self::assertSame([], $f['world']->log);
    }

    public static function forbidden(): array {
        return [
            'not logged in' => [['loggedIn' => false]],
            'disabled' => [['enabled' => false]],
            'admin, not board' => [['board' => false]],
            'test mode off' => [['testMode' => 'no']],
            'test mode other value' => [['testMode' => 'true']],
        ];
    }

    #[DataProvider('unconfirmed')]
    public function testConfirmationRequired(string $confirm): void {

        $f = $this->createFixture();

        self::assertSame(400, $f['controller']->delete(7, $confirm)->getStatus());
        self::assertSame([], $f['world']->log);
    }

    public static function unconfirmed(): array {
        return [[''], ['0'], ['yes']];
    }

    public function testUnknownApplication(): void {

        $f = $this->createFixture(['notFound' => true]);

        self::assertSame(404, $f['controller']->delete(7, '1')->getStatus());
        self::assertSame([], $f['world']->log);
    }

    public function testProcessedApplicationIsKept(): void {

        $f = $this->createFixture(['deleted' => 0]);

        $response = $f['controller']->delete(7, '1');

        self::assertSame(409, $response->getStatus());
        self::assertSame(['beginTransaction', 'lock', 'delete', 'rollBack'], $f['world']->log);
        self::assertSame([], $f['world']->cleared);
    }

    public function testFailureIsRolledBackAndHidden(): void {

        $f = $this->createFixture(['deleteFails' => true]);

        $response = $f['controller']->delete(7, '1');

        self::assertSame(500, $response->getStatus());
        self::assertSame('rollBack', end($f['world']->log));
        self::assertNotContains('commit', $f['world']->log);
        self::assertSame([], $f['world']->cleared);
        self::assertStringNotContainsString('example.org', json_encode([$response->getData(), $f['world']->logs]));
    }

    public function testNotificationCleanupFailureKeepsDeletion(): void {

        $f = $this->createFixture(['clearFails' => true]);

        $response = $f['controller']->delete(7, '1');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertContains('commit', $f['world']->log);
        self::assertSame('warning', $f['world']->logs[0][0]);
    }
}
