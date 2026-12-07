<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Controller;

use OCP\IRequest;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use Psr\Log\LoggerInterface;
use OCA\Vereinsaufnahme\Service\SubmissionService;
use OCA\Vereinsaufnahme\Service\ApplicationService;

class ApplicationController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private SubmissionService $submissionService,
        private ApplicationService $applicationService,
        private LoggerInterface $logger
    ) {
        parent::__construct($appName, $request);
    }

    #[PublicPage]
    #[AnonRateLimit(limit: 5, period: 900)]
    #[UserRateLimit(limit: 5, period: 900)]
    public function submit(): TemplateResponse {

        // Honeypot: Automatisierte Anfragen unauffällig abweisen.

        if ($this->request->getParam('website', '') !== '') {
            return $this->renderResult(true);
        }

        $fields = [
            'firstName',
            'lastName',
            'street',
            'postalCode',
            'city',
            'country',
            'email',
            'phone',
            'membershipType',
            'remarks',
            'bindingApplication',
            'acceptStatutes',
            'acceptContributionRules',
            'acknowledgePrivacy',
            'mediaConsent',
        ];

        $data = [];

        foreach ($fields as $field) {
            $data[$field] = $this->request->getParam(
                $field,
                ''
            );
        }

        try {

            $this->applicationService->validate($data);

        } catch (\InvalidArgumentException $e) {

            return $this->renderResult(
                false,
                'Bitte überprüfe deine Angaben und fülle alle Pflichtfelder aus.',
                Http::STATUS_BAD_REQUEST
            );
        }

        try {

            $this->submissionService->submit($data);

        } catch (\Throwable $e) {

            $this->logger->error(
                'Verarbeitung eines Mitgliedsantrags fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'exceptionClass' => get_class($e),
                ]
            );

            // Neutrale Antwort, auch bei Versandproblemen.
            // Keine Offenlegung vorhandener Anträge.
        }

        return $this->renderResult(true);
    }

    private function renderResult(
        bool $success,
        string $message = '',
        int $status = Http::STATUS_OK
    ): TemplateResponse {

        $response = new TemplateResponse(
            'vereinsaufnahme',
            'submission-result',
            [
                'success' => $success,
                'message' => $message,
            ],
            'blank'
        );

        $response->setStatus($status);
        $response->addHeader('Cache-Control', 'no-store');
        $response->addHeader(
            'Referrer-Policy',
            'no-referrer'
        );

        return $response;
    }
}
