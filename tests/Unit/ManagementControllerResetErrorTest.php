<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use RuntimeException;
use OCA\Vereinsaufnahme\Controller\ManagementController;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AdmissionFailureService;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use OCP\AppFramework\Db\DoesNotExistException;
use OCA\Vereinsaufnahme\Service\InvitationService;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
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

final class ManagementControllerResetErrorTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)[
            'cleared' => [],
            'resent' => [],
            'recorded' => [],
            'scheduled' => [],
        ];

        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('admin.user');
        $user->method('isEnabled')->willReturn($options['enabled'] ?? true);

        $session = $this->createStub(IUserSession::class);
        $session->method('getUser')->willReturn(
            ($options['loggedIn'] ?? true) ? $user : null
        );
        $session->method('getImpersonatingUserID')
            ->willReturn($options['impersonator'] ?? null);

        $groups = $this->createStub(IGroupManager::class);
        $groups->method('isAdmin')->willReturn($options['admin'] ?? true);
        // Board membership alone must not be sufficient.
        $groups->method('isInGroup')->willReturn(true);

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturnCallback(
            static fn ($route, $params = []) =>
                $route . '?' . http_build_query($params)
        );

        $failure = $this->createStub(AdmissionFailureService::class);
        $failure->method('clear')->willReturnCallback(
            static function (int $id, string $actor) use ($world, $options) {
                if (isset($options['clearFails'])) {
                    throw $options['clearFails'];
                }

                $world->cleared[] = [$id, $actor];
            }
        );

        $failure->method('record')->willReturnCallback(
            static function (int $id, \Throwable $e) use ($world) {
                $world->recorded[] = [$id, $e];

                return 'x';
            }
        );

        $invitation = $this->createStub(InvitationService::class);
        $invitation->method('resend')->willReturnCallback(
            static function (int $id, string $actor) use ($world, $options) {
                if (isset($options['resendFails'])) {
                    throw $options['resendFails'];
                }

                $world->resent[] = [$id, $actor];
            }
        );

        $scheduler = $this->createStub(AdmissionStarter::class);
        $scheduler->method('isEnabled')
            ->willReturn($options['automatic'] ?? true);
        $scheduler->method('start')->willReturnCallback(
            static function (int $id) use ($world, $options): bool {
                $world->scheduled[] = $id;

                return $options['scheduled'] ?? true;
            }
        );

        $application = new Application();
        $application->setId(7);
        $application->setStatus($options['status'] ?? Application::STATUS_APPROVED);
        $application->setIntegrationStep($options['step'] ?? null);
        $application->setProcessingError($options['error'] ?? null);

        $applications = $this->createStub(ApplicationMapper::class);

        if ($options['notFound'] ?? false) {
            $applications->method('find')
                ->willThrowException(new DoesNotExistException('none'));
        } else {
            $applications->method('find')->willReturn($application);
        }

        $controller = new ManagementController(
            'vereinsaufnahme',
            $this->createStub(IRequest::class),
            $this->createStub(IConfig::class),
            $this->createStub(IDBConnection::class),
            $groups,
            $session,
            $urls,
            $applications,
            $this->createStub(NotificationService::class),
            $this->createStub(LoggerInterface::class),
            $failure,
            $invitation,
            $scheduler
        );

        return ['controller' => $controller, 'world' => $world];
    }

    public function testAdminClearsStop(): void {

        $f = $this->createFixture();

        $response = $f['controller']->resetError(7, '1');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(
            'vereinsaufnahme.page.detail?id=7',
            $response->getRedirectURL()
        );
        self::assertSame([[7, 'admin.user']], $f['world']->cleared);
        // Continues automatically after the release.
        self::assertSame([7], $f['world']->scheduled);
    }

    public function testFailedClearSchedulesNothing(): void {

        $f = $this->createFixture([
            'clearFails' => new DomainException('Kein Stopp.'),
        ]);

        $f['controller']->resetError(7, '1');

        self::assertSame([], $f['world']->scheduled);
    }

    #[DataProvider('forbidden')]
    public function testForbidden(array $options): void {

        $f = $this->createFixture($options);

        $response = $f['controller']->resetError(7, '1');

        self::assertInstanceOf(DataResponse::class, $response);
        self::assertSame(403, $response->getStatus());
        self::assertSame([], $f['world']->cleared);
    }

    public static function forbidden(): array {
        return [
            'not logged in' => [['loggedIn' => false]],
            'disabled' => [['enabled' => false]],
            'board member only' => [['admin' => false]],
            'impersonated' => [['impersonator' => 'someone']],
        ];
    }

    #[DataProvider('unconfirmed')]
    public function testConfirmationRequired(string $confirm): void {

        $f = $this->createFixture();

        $response = $f['controller']->resetError(7, $confirm);

        self::assertSame(400, $response->getStatus());
        self::assertSame([], $f['world']->cleared);
    }

    public static function unconfirmed(): array {
        return [[''], ['0'], ['yes'], ['true']];
    }

    public function testNoStopReturnsConflict(): void {

        $f = $this->createFixture([
            'clearFails' => new DomainException(
                'Für diesen Antrag liegt kein Stopp vor.'
            ),
        ]);

        $response = $f['controller']->resetError(7, '1');

        self::assertSame(409, $response->getStatus());
        self::assertSame(
            'Für diesen Antrag liegt kein Stopp vor.',
            $response->getData()['error']
        );
    }

    public function testTechnicalFailureHidesDetails(): void {

        $f = $this->createFixture([
            'clearFails' => new RuntimeException('SQLSTATE secret'),
        ]);

        $response = $f['controller']->resetError(7, '1');

        self::assertSame(500, $response->getStatus());
        self::assertStringNotContainsString(
            'SQLSTATE',
            json_encode($response->getData())
        );
    }

    // ----- resend invitation -----

    public function testAdminResendsInvitation(): void {

        $f = $this->createFixture();

        $response = $f['controller']->resendInvitation(7, '1');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(
            'vereinsaufnahme.page.detail?id=7',
            $response->getRedirectURL()
        );
        self::assertSame([[7, 'admin.user']], $f['world']->resent);
        self::assertSame([], $f['world']->recorded);
    }

    #[DataProvider('forbidden')]
    public function testResendForbidden(array $options): void {

        $f = $this->createFixture($options);

        $response = $f['controller']->resendInvitation(7, '1');

        self::assertSame(403, $response->getStatus());
        self::assertSame([], $f['world']->resent);
    }

    #[DataProvider('unconfirmed')]
    public function testResendNeedsConfirmation(string $confirm): void {

        $f = $this->createFixture();

        $response = $f['controller']->resendInvitation(7, $confirm);

        self::assertSame(400, $response->getStatus());
        self::assertSame([], $f['world']->resent);
    }

    public function testResendNotPossibleReturnsConflict(): void {

        $f = $this->createFixture([
            'resendFails' => new DomainException('Noch keine Einladung möglich.'),
        ]);

        $response = $f['controller']->resendInvitation(7, '1');

        self::assertSame(409, $response->getStatus());
        self::assertSame(
            'Noch keine Einladung möglich.',
            $response->getData()['error']
        );
        self::assertSame([], $f['world']->recorded);
    }

    public function testResendFailureIsRecordedAsStop(): void {

        $error = new RuntimeException('SMTP secret');

        $f = $this->createFixture(['resendFails' => $error]);

        $response = $f['controller']->resendInvitation(7, '1');

        self::assertSame(500, $response->getStatus());
        self::assertSame([[7, $error]], $f['world']->recorded);
        self::assertStringNotContainsString(
            'SMTP',
            json_encode($response->getData())
        );
    }

    // ----- start admission -----

    public function testAdminStartsAdmission(): void {

        $f = $this->createFixture();

        $response = $f['controller']->startAdmission(7, '1');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame([7], $f['world']->scheduled);
    }

    #[DataProvider('forbidden')]
    public function testStartForbidden(array $options): void {

        $f = $this->createFixture($options);

        $response = $f['controller']->startAdmission(7, '1');

        self::assertSame(403, $response->getStatus());
        self::assertSame([], $f['world']->scheduled);
    }

    #[DataProvider('unconfirmed')]
    public function testStartNeedsConfirmation(string $confirm): void {

        $f = $this->createFixture();

        self::assertSame(
            400,
            $f['controller']->startAdmission(7, $confirm)->getStatus()
        );
        self::assertSame([], $f['world']->scheduled);
    }

    #[DataProvider('notStartable')]
    public function testStartRejected(array $options, int $status): void {

        $f = $this->createFixture($options);

        $response = $f['controller']->startAdmission(7, '1');

        self::assertSame($status, $response->getStatus());
        self::assertSame([], $f['world']->scheduled);
    }

    public static function notStartable(): array {
        return [
            'automatic disabled' => [['automatic' => false], 409],
            'not found' => [['notFound' => true], 404],
            'pending vote' => [['status' => Application::STATUS_PENDING_VOTE], 409],
            'rejected' => [['status' => Application::STATUS_REJECTED], 409],
            'already processing' => [[
                'status' => Application::STATUS_PROCESSING,
                'step' => 'validated',
            ], 409],
            'claimed' => [['step' => 'validated'], 409],
            'stopped' => [['error' => 'x'], 409],
            'completed' => [[
                'status' => Application::STATUS_COMPLETED,
                'step' => 'completed',
            ], 409],
        ];
    }

    public function testStartSchedulingFailure(): void {

        $f = $this->createFixture(['scheduled' => false]);

        $response = $f['controller']->startAdmission(7, '1');

        self::assertSame(500, $response->getStatus());
        self::assertSame(
            ['error' => 'Die Aufnahme konnte nicht gestartet werden.'],
            $response->getData()
        );
    }
}
