<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Controller;

use RuntimeException;
use Psr\Log\LoggerInterface;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCA\Vereinsaufnahme\Service\VerificationService;
use OCA\Vereinsaufnahme\Service\NotificationService;

/**
 * Public pages of the e-mail confirmation. Invalid links are throttled
 * by Nextcloud's brute force protection, as for the password link.
 */
class VerificationController extends Controller {

    public const BRUTE_FORCE_ACTION = 'vereinsaufnahme_verification';

    public function __construct(
        string $appName,
        IRequest $request,
        private VerificationService $verificationService,
        private NotificationService $notificationService,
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

            $this->verificationService->validateToken($token);

            return $this->renderPage('valid', '', $token);

        } catch (RuntimeException $e) {

            $response = $this->renderPage(
                'invalid',
                'Dieser Bestätigungslink ist ungültig, abgelaufen oder wurde bereits verwendet.',
                '',
                Http::STATUS_BAD_REQUEST
            );

            $response->throttle(['action' => self::BRUTE_FORCE_ACTION]);

            return $response;
        }
    }

    #[PublicPage]
    #[BruteForceProtection(action: self::BRUTE_FORCE_ACTION)]
    public function confirm(string $token = ''): TemplateResponse {

        try {

            $application = $this->verificationService->confirm($token);

            try {

                $this->notificationService->notifyBoard(
                    $application,
                    NotificationService::EVENT_PENDING
                );

            } catch (\Throwable $e) {

                $this->logger->error(
                    'Benachrichtigung des Vorstands fehlgeschlagen.',
                    [
                        'app' => 'vereinsaufnahme',
                        'applicationId' => $application->getId(),
                        'exceptionClass' => get_class($e),
                    ]
                );
            }

            return $this->renderPage(
                'success',
                'Deine E-Mail-Adresse wurde erfolgreich bestätigt.'
            );

        } catch (\Throwable $e) {

            $this->logger->warning(
                'Bestätigung eines Mitgliedsantrags fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'exceptionClass' => get_class($e),
                ]
            );

            $response = $this->renderPage(
                'invalid',
                'Die Bestätigung konnte nicht durchgeführt werden. Der Link ist möglicherweise nicht mehr gültig. Bitte wende dich bei Bedarf an den Vorstand.',
                '',
                Http::STATUS_BAD_REQUEST
            );

            // Only wrong links count as attempts, not e.g. an incomplete
            // board, which the applicant cannot influence.
            if (!$this->isValidToken($token)) {
                $response->throttle(['action' => self::BRUTE_FORCE_ACTION]);
            }

            return $response;
        }
    }

    private function isValidToken(string $token): bool {

        try {
            $this->verificationService->validateToken($token);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function renderPage(
        string $state,
        string $message = '',
        string $token = '',
        int $status = Http::STATUS_OK
    ): TemplateResponse {

        $response = new TemplateResponse(
            'vereinsaufnahme',
            'verification',
            [
                'state' => $state,
                'message' => $message,
                'token' => $token,
                'confirmUrl' => $this->urlGenerator->linkToRoute(
                    'vereinsaufnahme.verification.confirm'
                ),
            ],
            'blank'
        );

        // The request token for the form is assigned by Nextcloud.

        $response->setStatus($status);
        $response->addHeader('Cache-Control', 'no-store');
        $response->addHeader('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
