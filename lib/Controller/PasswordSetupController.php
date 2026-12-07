<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Controller;

use InvalidArgumentException;
use OCA\Vereinsaufnahme\Service\PasswordSetupService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Public page on which a newly admitted member sets an own password.
 * Invalid links are throttled by the brute force protection. The
 * template receives requesttoken from Nextcloud automatically.
 */
class PasswordSetupController extends Controller {

    public const BRUTE_FORCE_ACTION = 'vereinsaufnahme_password_setup';

    private const INVALID_MESSAGE =
        'Dieser Link ist ungültig, abgelaufen oder wurde bereits '
        . 'verwendet. Bitte wende dich an den Vorstand, wenn du einen '
        . 'neuen Link benötigst.';

    public function __construct(
        string $appName,
        IRequest $request,
        private PasswordSetupService $passwordSetupService,
        private IURLGenerator $urlGenerator,
        private LoggerInterface $logger
    ) {
        parent::__construct($appName, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: self::BRUTE_FORCE_ACTION)]
    public function show(string $token = ''): TemplateResponse {

        try {
            $uid = $this->passwordSetupService->inspect($token);
        } catch (\Throwable $e) {
            return $this->invalid($e);
        }

        return $this->render('form', $uid, $token);
    }

    #[PublicPage]
    #[BruteForceProtection(action: self::BRUTE_FORCE_ACTION)]
    #[AnonRateLimit(limit: 10, period: 900)]
    #[UserRateLimit(limit: 10, period: 900)]
    public function set(
        string $token = '',
        string $password = '',
        string $passwordConfirmation = ''
    ): TemplateResponse {

        try {
            $uid = $this->passwordSetupService->inspect($token);
        } catch (\Throwable $e) {
            return $this->invalid($e);
        }

        if (!hash_equals($password, $passwordConfirmation)) {
            return $this->render(
                'form',
                $uid,
                $token,
                'Die beiden Passwörter stimmen nicht überein.',
                Http::STATUS_BAD_REQUEST
            );
        }

        try {
            $uid = $this->passwordSetupService->setPassword($token, $password);
        } catch (InvalidArgumentException $e) {
            // Password rejected; the link stays valid.
            return $this->render(
                'form',
                $uid,
                $token,
                $e->getMessage(),
                Http::STATUS_BAD_REQUEST
            );
        } catch (\Throwable $e) {
            return $this->invalid($e);
        }

        $this->logger->info(
            'Passwort für neues Mitgliedskonto gesetzt.',
            ['app' => 'vereinsaufnahme']
        );

        return $this->render('success', $uid);
    }

    private function invalid(\Throwable $e): TemplateResponse {

        $this->logger->warning(
            'Passwortlink für Mitgliedskonto abgelehnt.',
            [
                'app' => 'vereinsaufnahme',
                'exceptionClass' => get_class($e),
            ]
        );

        $response = $this->render(
            'invalid',
            '',
            '',
            self::INVALID_MESSAGE,
            Http::STATUS_BAD_REQUEST
        );

        $response->throttle(['action' => self::BRUTE_FORCE_ACTION]);

        return $response;
    }

    private function render(
        string $state,
        string $uid = '',
        string $token = '',
        string $message = '',
        int $status = Http::STATUS_OK
    ): TemplateResponse {

        $response = new TemplateResponse(
            'vereinsaufnahme',
            'password-setup',
            [
                'state' => $state,
                'uid' => $uid,
                'token' => $token,
                'message' => $message,
                'minLength' => PasswordSetupService::MIN_LENGTH,
                'submitUrl' => $this->urlGenerator->linkToRoute(
                    'vereinsaufnahme.password_setup.set'
                ),
                'loginUrl' => $this->urlGenerator->linkToRoute(
                    'core.login.showLoginForm'
                ),
            ],
            'blank'
        );

        $response->setStatus($status);
        $response->addHeader('Cache-Control', 'no-store');
        $response->addHeader('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
