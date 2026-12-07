<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Controller\VerificationController;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\Token;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCA\Vereinsaufnahme\Service\VerificationService;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Public confirmation pages: wrong links are throttled, other failures
 * (e.g. an incomplete board) are not.
 */
final class VerificationControllerTest extends TestCase {

    private const VALID = 'valid-token';

    private function createFixture(array $options = []): array {

        $world = (object)['notified' => 0, 'warnings' => [], 'errors' => []];

        $verification = $this->createStub(VerificationService::class);
        $verification->method('validateToken')->willReturnCallback(
            static function (string $token) use ($options): Token {
                if ($token !== self::VALID || ($options['consumed'] ?? false)) {
                    throw new RuntimeException('Ungültiger Bestätigungslink.');
                }

                return new Token();
            }
        );
        $verification->method('confirm')->willReturnCallback(
            static function (string $token) use ($options): Application {
                if (isset($options['confirmFails'])) {
                    throw $options['confirmFails'];
                }

                if ($token !== self::VALID) {
                    throw new RuntimeException('Ungültiger Bestätigungslink.');
                }

                $application = new Application();
                $application->setId(7);

                return $application;
            }
        );

        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('notifyBoard')->willReturnCallback(
            static function () use ($world, $options): void {
                if ($options['notifyFails'] ?? false) {
                    throw new RuntimeException('SQLSTATE secret');
                }

                $world->notified++;
            }
        );

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturn('/confirm');

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->warnings[] = $context;
            }
        );
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->errors[] = $context;
            }
        );

        $controller = new VerificationController(
            'vereinsaufnahme',
            $this->createStub(IRequest::class),
            $verification,
            $notifications,
            $urls,
            $logger
        );

        return ['controller' => $controller, 'world' => $world];
    }

    private static function assertPage(TemplateResponse $response, string $state, int $status): void {
        self::assertSame($state, $response->getParams()['state']);
        self::assertSame($status, $response->getStatus());
    }

    private static function assertThrottled(TemplateResponse $response): void {
        self::assertTrue($response->isThrottled());
        self::assertSame(
            ['action' => VerificationController::BRUTE_FORCE_ACTION],
            $response->getThrottleMetadata()
        );
    }

    // ----- show -----

    public function testValidLinkShowsForm(): void {

        $response = $this->createFixture()['controller']->show(self::VALID);

        self::assertPage($response, 'valid', 200);
        self::assertSame(self::VALID, $response->getParams()['token']);
        self::assertFalse($response->isThrottled());
    }

    #[DataProvider('wrongTokens')]
    public function testWrongLinkIsThrottled(string $token): void {

        $response = $this->createFixture()['controller']->show($token);

        self::assertPage($response, 'invalid', 400);
        self::assertSame('', $response->getParams()['token']);
        self::assertThrottled($response);
    }

    public static function wrongTokens(): array {
        return [
            'unknown' => [str_repeat('a', 64)],
            'empty' => [''],
            'garbage' => ['<script>'],
        ];
    }

    public function testUsedLinkIsThrottled(): void {

        $response = $this->createFixture(['consumed' => true])['controller']->show(self::VALID);

        self::assertPage($response, 'invalid', 400);
        self::assertThrottled($response);
    }

    // ----- confirm -----

    public function testConfirmNotifiesBoard(): void {

        $f = $this->createFixture();

        $response = $f['controller']->confirm(self::VALID);

        self::assertPage($response, 'success', 200);
        self::assertFalse($response->isThrottled());
        self::assertSame(1, $f['world']->notified);
    }

    public function testFailedNotificationStillConfirms(): void {

        $f = $this->createFixture(['notifyFails' => true]);

        $response = $f['controller']->confirm(self::VALID);

        self::assertPage($response, 'success', 200);
        self::assertFalse($response->isThrottled());
        self::assertSame(7, $f['world']->errors[0]['applicationId']);
        self::assertStringNotContainsString('secret', json_encode($f['world']->errors));
    }

    public function testWrongLinkOnConfirmIsThrottled(): void {

        $f = $this->createFixture();

        $response = $f['controller']->confirm(str_repeat('b', 64));

        self::assertPage($response, 'invalid', 400);
        self::assertThrottled($response);
        self::assertSame(0, $f['world']->notified);
        self::assertSame(RuntimeException::class, $f['world']->warnings[0]['exceptionClass']);
    }

    public function testIncompleteBoardIsNotThrottled(): void {

        // Valid link, but the confirmation cannot be done right now.
        $f = $this->createFixture([
            'confirmFails' => new RuntimeException('Die Vorstandsgruppe muss genau drei aktive Mitglieder enthalten.'),
        ]);

        $response = $f['controller']->confirm(self::VALID);

        self::assertPage($response, 'invalid', 400);
        self::assertFalse($response->isThrottled());
        self::assertSame(0, $f['world']->notified);
    }

    public function testLinkUsedInParallelIsThrottled(): void {

        // Confirmed by a parallel request: the link is no longer valid.
        $f = $this->createFixture([
            'consumed' => true,
            'confirmFails' => new RuntimeException('Dieser Bestätigungslink wurde bereits verwendet.'),
        ]);

        self::assertThrottled($f['controller']->confirm(self::VALID));
    }

    public function testSecurityAttributes(): void {

        $class = new \ReflectionClass(VerificationController::class);

        $attributes = static function (string $method) use ($class): array {
            $result = [];

            foreach ($class->getMethod($method)->getAttributes() as $attribute) {
                $result[$attribute->getName()] = $attribute->getArguments();
            }

            return $result;
        };

        $show = $attributes('show');
        $confirm = $attributes('confirm');

        self::assertArrayHasKey(PublicPage::class, $show);
        self::assertSame(['action' => 'vereinsaufnahme_verification'], $show[BruteForceProtection::class]);
        self::assertArrayHasKey(PublicPage::class, $confirm);
        self::assertSame(['action' => 'vereinsaufnahme_verification'], $confirm[BruteForceProtection::class]);
        // Confirming changes data and must keep the CSRF check.
        self::assertArrayNotHasKey(NoCSRFRequired::class, $confirm);
    }
}
