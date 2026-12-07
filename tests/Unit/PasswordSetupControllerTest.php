<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use InvalidArgumentException;
use RuntimeException;
use OCA\Vereinsaufnahme\Controller\PasswordSetupController;
use OCA\Vereinsaufnahme\Service\PasswordSetupService;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class PasswordSetupControllerTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)['set' => [], 'logs' => []];

        $service = $this->createStub(PasswordSetupService::class);

        $service->method('inspect')->willReturnCallback(
            static function (string $token) use ($options) {
                if (isset($options['inspectFails'])) {
                    throw $options['inspectFails'];
                }

                return 'peter.meier';
            }
        );

        $service->method('setPassword')->willReturnCallback(
            static function (string $token, string $password) use (
                $world,
                $options
            ) {
                $world->set[] = [$token, $password];

                if (isset($options['setFails'])) {
                    throw $options['setFails'];
                }

                return 'peter.meier';
            }
        );

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturnArgument(0);

        $logger = $this->createStub(LoggerInterface::class);

        foreach (['info', 'warning'] as $level) {
            $logger->method($level)->willReturnCallback(
                static function ($message, array $context = []) use ($world): void {
                    $world->logs[] = json_encode([$message, $context]);
                }
            );
        }

        return [
            'controller' => new PasswordSetupController(
                'vereinsaufnahme',
                $this->createStub(IRequest::class),
                $service,
                $urls,
                $logger
            ),
            'world' => $world,
        ];
    }

    private static function assertPage(
        TemplateResponse $response,
        string $state,
        int $status
    ): void {
        self::assertSame('password-setup', $response->getTemplateName());
        self::assertSame('blank', $response->getRenderAs());
        self::assertSame($state, $response->getParams()['state']);
        self::assertSame($status, $response->getStatus());
        // getHeaders() needs a running Nextcloud server.
        $headers = (new \ReflectionProperty(
            \OCP\AppFramework\Http\Response::class,
            'headers'
        ))->getValue($response);

        self::assertSame('no-store', $headers['Cache-Control']);
        self::assertSame(
            'no-referrer',
            $headers['Referrer-Policy']
        );
    }

    public function testShowForm(): void {

        $f = $this->createFixture();

        $response = $f['controller']->show('tok');

        self::assertPage($response, 'form', 200);
        self::assertSame('peter.meier', $response->getParams()['uid']);
        self::assertSame('tok', $response->getParams()['token']);
        self::assertFalse($response->isThrottled());
    }

    #[DataProvider('linkErrors')]
    public function testInvalidLinkIsThrottled(\Throwable $error): void {

        $f = $this->createFixture(['inspectFails' => $error]);

        foreach ([
            $f['controller']->show('tok'),
            $f['controller']->set('tok', 'pw-pw-pw-pw', 'pw-pw-pw-pw'),
        ] as $response) {
            self::assertPage($response, 'invalid', 400);
            self::assertTrue($response->isThrottled());
            self::assertSame('', $response->getParams()['uid']);
            self::assertSame('', $response->getParams()['token']);
        }

        self::assertSame([], $f['world']->set);

        foreach ($f['world']->logs as $log) {
            self::assertStringNotContainsString('tok', $log);
            self::assertStringNotContainsString('pw-pw', $log);
        }
    }

    public static function linkErrors(): array {
        return [
            'invalid' => [new DomainException('ungültig')],
            'technical' => [new RuntimeException('SQLSTATE')],
        ];
    }

    public function testSetPassword(): void {

        $f = $this->createFixture();

        $response = $f['controller']->set('tok', 'ein-gutes-Pw', 'ein-gutes-Pw');

        self::assertPage($response, 'success', 200);
        self::assertSame('peter.meier', $response->getParams()['uid']);
        self::assertSame('', $response->getParams()['token']);
        self::assertSame(
            'core.login.showLoginForm',
            $response->getParams()['loginUrl']
        );
        self::assertSame([['tok', 'ein-gutes-Pw']], $f['world']->set);
        self::assertFalse($response->isThrottled());

        foreach ($f['world']->logs as $log) {
            self::assertStringNotContainsString('ein-gutes-Pw', $log);
        }
    }

    public function testMismatchKeepsForm(): void {

        $f = $this->createFixture();

        $response = $f['controller']->set('tok', 'ein-gutes-Pw', 'ein-gutes-PW');

        self::assertPage($response, 'form', 400);
        self::assertStringContainsString(
            'nicht überein',
            $response->getParams()['message']
        );
        self::assertSame('tok', $response->getParams()['token']);
        self::assertSame([], $f['world']->set);
        self::assertFalse($response->isThrottled());
    }

    public function testRejectedPasswordKeepsForm(): void {

        $f = $this->createFixture([
            'setFails' => new InvalidArgumentException('Zu einfach.'),
        ]);

        $response = $f['controller']->set('tok', 'ein-gutes-Pw', 'ein-gutes-Pw');

        self::assertPage($response, 'form', 400);
        self::assertSame('Zu einfach.', $response->getParams()['message']);
        self::assertSame('tok', $response->getParams()['token']);
        self::assertFalse($response->isThrottled());
    }

    #[DataProvider('linkErrors')]
    public function testFailedUseIsThrottled(\Throwable $error): void {

        $f = $this->createFixture(['setFails' => $error]);

        $response = $f['controller']->set('tok', 'ein-gutes-Pw', 'ein-gutes-Pw');

        self::assertPage($response, 'invalid', 400);
        self::assertTrue($response->isThrottled());
        self::assertStringNotContainsString(
            'SQLSTATE',
            $response->getParams()['message']
        );
    }

    public function testSecurityAttributes(): void {

        $class = new \ReflectionClass(PasswordSetupController::class);

        $names = static fn (string $method) => array_map(
            static fn ($a) => $a->getName(),
            $class->getMethod($method)->getAttributes()
        );

        self::assertContains(PublicPage::class, $names('show'));
        self::assertContains(BruteForceProtection::class, $names('show'));
        self::assertContains(PublicPage::class, $names('set'));
        self::assertContains(BruteForceProtection::class, $names('set'));
        // Setting the password must keep the CSRF check.
        self::assertNotContains(NoCSRFRequired::class, $names('set'));
    }
}
