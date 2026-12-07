<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use RuntimeException;
use OCA\Vereinsaufnahme\Controller\ApplicationController;
use OCA\Vereinsaufnahme\Controller\VerificationController;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Token;
use OCA\Vereinsaufnahme\Service\ApplicationService;
use OCA\Vereinsaufnahme\Service\CountryService;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCA\Vereinsaufnahme\Service\SubmissionService;
use OCA\Vereinsaufnahme\Service\VerificationService;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The two public controllers: application form and verification link.
 */
final class PublicApplicationControllerTest extends TestCase {

    private static function headers(TemplateResponse $response): array {
        return (new \ReflectionProperty(
            \OCP\AppFramework\Http\Response::class,
            'headers'
        ))->getValue($response);
    }

    private static function attributes(string $class, string $method): array {
        return array_map(
            static fn (\ReflectionAttribute $a) => $a->getName(),
            (new \ReflectionMethod($class, $method))->getAttributes()
        );
    }

    private static function assertPrivateResponse(TemplateResponse $response): void {
        $headers = self::headers($response);

        self::assertSame('no-store', $headers['Cache-Control']);
        self::assertSame('no-referrer', $headers['Referrer-Policy']);
        self::assertSame('blank', $response->getRenderAs());
    }

    // ----- application form -----

    private function createApplicationController(array $params, array $options = []): array {

        $world = (object)['submitted' => null, 'logs' => []];

        $request = $this->createStub(IRequest::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, $default = null) => $params[$key] ?? $default
        );

        $submission = $this->createStub(SubmissionService::class);
        $submission->method('submit')->willReturnCallback(
            static function (array $data) use ($world, $options): void {
                $world->submitted = $data;

                if (isset($options['submitFails'])) {
                    throw $options['submitFails'];
                }
            }
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->logs[] = [$message, $context];
            }
        );

        return [
            'controller' => new ApplicationController(
                'vereinsaufnahme',
                $request,
                $submission,
                new ApplicationService($this->createStub(ApplicationMapper::class), new CountryService(), $this->createStub(\OCP\IConfig::class)),
                $logger
            ),
            'world' => $world,
        ];
    }

    private static function form(array $changes = []): array {

        return array_merge([
            'firstName' => 'Peter',
            'lastName' => 'Meier',
            'street' => 'Hauptstraße 1',
            'postalCode' => '12345',
            'city' => 'Musterstadt',
            'country' => 'DE',
            'email' => 'peter.meier@example.org',
            'membershipType' => 'active',
            'bindingApplication' => '1',
            'acceptStatutes' => '1',
            'acceptContributionRules' => '1',
            'acknowledgePrivacy' => '1',
        ], $changes);
    }

    public function testValidFormIsSubmitted(): void {

        $f = $this->createApplicationController(self::form(['status' => 'approved', 'website' => '']));

        $response = $f['controller']->submit();

        self::assertSame(200, $response->getStatus());
        self::assertSame('submission-result', $response->getTemplateName());
        self::assertTrue($response->getParams()['success']);
        self::assertSame('peter.meier@example.org', $f['world']->submitted['email']);
        self::assertSame('', $f['world']->submitted['phone']);
        // Only the form fields are passed on.
        self::assertArrayNotHasKey('status', $f['world']->submitted);
        self::assertArrayNotHasKey('website', $f['world']->submitted);
        self::assertCount(15, $f['world']->submitted);
        self::assertPrivateResponse($response);
    }

    public function testHoneypotLooksSuccessfulButStoresNothing(): void {

        $f = $this->createApplicationController(self::form(['website' => 'http://spam.example']));

        $response = $f['controller']->submit();

        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getParams()['success']);
        self::assertNull($f['world']->submitted);
    }

    #[DataProvider('invalidForms')]
    public function testInvalidFormShowsGenericError(array $changes): void {

        $f = $this->createApplicationController(self::form($changes));

        $response = $f['controller']->submit();

        self::assertSame(400, $response->getStatus());
        self::assertFalse($response->getParams()['success']);
        self::assertSame(
            'Bitte überprüfe deine Angaben und fülle alle Pflichtfelder aus.',
            $response->getParams()['message']
        );
        self::assertNull($f['world']->submitted);
        self::assertPrivateResponse($response);
    }

    public static function invalidForms(): array {
        return [
            'no email' => [['email' => '']],
            'privacy missing' => [['acknowledgePrivacy' => '']],
            'wrong type' => [['membershipType' => 'vip']],
        ];
    }

    #[DataProvider('submitFailures')]
    public function testFailureIsNotRevealed(\Throwable $error): void {

        $f = $this->createApplicationController(self::form(), ['submitFails' => $error]);

        $response = $f['controller']->submit();

        // Same answer as for a successful or duplicate application.
        self::assertSame(200, $response->getStatus());
        self::assertTrue($response->getParams()['success']);
        self::assertSame(get_class($error), $f['world']->logs[0][1]['exceptionClass']);
        self::assertStringNotContainsString('example.org', json_encode($f['world']->logs));
    }

    public static function submitFailures(): array {
        return [
            [new RuntimeException('Die Bestätigungsmail konnte nicht versendet werden.')],
            [new RuntimeException('SQLSTATE peter.meier@example.org')],
            [new \Error('fatal')],
        ];
    }

    public function testFormIsPublicAndRateLimited(): void {

        $attributes = (new \ReflectionMethod(ApplicationController::class, 'submit'))->getAttributes();
        $names = array_map(static fn ($a) => $a->getName(), $attributes);

        self::assertContains(PublicPage::class, $names);
        self::assertNotContains(NoCSRFRequired::class, $names);

        foreach ($attributes as $attribute) {
            if (in_array($attribute->getName(), [AnonRateLimit::class, UserRateLimit::class], true)) {
                self::assertSame(['limit' => 5, 'period' => 900], $attribute->getArguments());
            }
        }

        self::assertContains(AnonRateLimit::class, $names);
        self::assertContains(UserRateLimit::class, $names);
    }

    // ----- verification link -----

    private function createVerificationController(array $options = []): array {

        $world = (object)['notified' => [], 'logs' => [], 'confirmed' => null];

        $verification = $this->createStub(VerificationService::class);

        $verification->method('validateToken')->willReturnCallback(
            static function (string $token) use ($options): Token {
                if ($options['invalid'] ?? false) {
                    throw new RuntimeException('Dieser Bestätigungslink ist abgelaufen.');
                }

                return new Token();
            }
        );

        $verification->method('confirm')->willReturnCallback(
            static function (string $token) use ($world, $options): Application {
                $world->confirmed = $token;

                if (isset($options['confirmFails'])) {
                    throw $options['confirmFails'];
                }

                $a = new Application();
                $a->setId(7);

                return $a;
            }
        );

        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('notifyBoard')->willReturnCallback(
            static function (Application $a, string $event) use ($world, $options): void {
                $world->notified[] = [$a->getId(), $event];

                if ($options['notifyFails'] ?? false) {
                    throw new RuntimeException('notify');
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
            'controller' => new VerificationController(
                'vereinsaufnahme',
                $this->createStub(IRequest::class),
                $verification,
                $notifications,
                $urls,
                $logger
            ),
            'world' => $world,
        ];
    }

    public function testValidLinkShowsConfirmationForm(): void {

        $f = $this->createVerificationController();

        $response = $f['controller']->show('abc');
        $params = $response->getParams();

        self::assertSame(200, $response->getStatus());
        self::assertSame('verification', $response->getTemplateName());
        self::assertSame('valid', $params['state']);
        self::assertSame('abc', $params['token']);
        self::assertSame('/vereinsaufnahme.verification.confirm', $params['confirmUrl']);
        // Nextcloud adds the request token itself; it must not be overwritten.
        self::assertArrayNotHasKey('requesttoken', $params);
        // Showing the link changes nothing.
        self::assertNull($f['world']->confirmed);
        self::assertPrivateResponse($response);
    }

    public function testInvalidLinkDoesNotEchoToken(): void {

        $f = $this->createVerificationController(['invalid' => true]);

        $response = $f['controller']->show('abc');

        self::assertSame(400, $response->getStatus());
        self::assertSame('invalid', $response->getParams()['state']);
        self::assertSame('', $response->getParams()['token']);
        // One text for every reason; the specific one is not shown.
        self::assertSame(
            'Dieser Bestätigungslink ist ungültig, abgelaufen oder wurde bereits verwendet.',
            $response->getParams()['message']
        );
        self::assertPrivateResponse($response);
    }

    public function testConfirmNotifiesBoard(): void {

        $f = $this->createVerificationController();

        $response = $f['controller']->confirm('abc');

        self::assertSame(200, $response->getStatus());
        self::assertSame('success', $response->getParams()['state']);
        self::assertSame('abc', $f['world']->confirmed);
        self::assertSame([[7, NotificationService::EVENT_PENDING]], $f['world']->notified);
        self::assertPrivateResponse($response);
    }

    public function testFailedNotificationKeepsConfirmation(): void {

        $f = $this->createVerificationController(['notifyFails' => true]);

        $response = $f['controller']->confirm('abc');

        self::assertSame('success', $response->getParams()['state']);
        self::assertSame('error', $f['world']->logs[0][0]);
        self::assertSame(7, $f['world']->logs[0][2]['applicationId']);
    }

    #[DataProvider('confirmFailures')]
    public function testFailedConfirmationIsGeneric(\Throwable $error): void {

        $f = $this->createVerificationController(['confirmFails' => $error]);

        $response = $f['controller']->confirm('abc');

        self::assertSame(400, $response->getStatus());
        self::assertSame('invalid', $response->getParams()['state']);
        self::assertStringNotContainsString('SQL', $response->getParams()['message']);
        self::assertSame([], $f['world']->notified);
        self::assertSame(['warning'], array_column($f['world']->logs, 0));
        self::assertPrivateResponse($response);
    }

    public static function confirmFailures(): array {
        return [
            [new RuntimeException('Die Vorstandsgruppe muss genau drei aktive Mitglieder enthalten.')],
            [new RuntimeException('SQLSTATE deadlock')],
            [new \Error('fatal')],
        ];
    }

    public function testOnlyShowingTheLinkSkipsCsrfCheck(): void {

        $show = self::attributes(VerificationController::class, 'show');
        $confirm = self::attributes(VerificationController::class, 'confirm');

        self::assertContains(PublicPage::class, $show);
        self::assertContains(NoCSRFRequired::class, $show);

        // Confirming changes data and needs the form's request token.
        self::assertContains(PublicPage::class, $confirm);
        self::assertNotContains(NoCSRFRequired::class, $confirm);
    }
}
