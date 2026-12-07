<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Controller;

use DomainException;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use Psr\Log\LoggerInterface;
use OCA\Vereinsaufnahme\Service\VotingService;

class VotingController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private VotingService $votingService,
        private IURLGenerator $urlGenerator,
        private LoggerInterface $logger
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function vote(
        int $id,
        string $decision = '',
        string $confirm = ''
    ): DataResponse|RedirectResponse {

        if ($confirm !== '1') {
            return new DataResponse(
                ['error' => 'Die Stimmabgabe wurde nicht bestätigt.'],
                Http::STATUS_BAD_REQUEST
            );
        }

        try {

            $this->votingService->castVote(
                $id,
                $decision
            );

        } catch (DomainException $e) {

            return new DataResponse(
                ['error' => $e->getMessage()],
                Http::STATUS_CONFLICT
            );

        } catch (\Throwable $e) {

            $this->logger->error(
                'Stimmabgabe fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $id,
                    'exceptionClass' => get_class($e),
                ]
            );

            return new DataResponse(
                ['error' => 'Die Stimme konnte nicht verarbeitet werden.'],
                Http::STATUS_INTERNAL_SERVER_ERROR
            );
        }

        return new RedirectResponse(
            $this->urlGenerator->linkToRoute(
                'vereinsaufnahme.page.detail',
                ['id' => $id]
            )
        );
    }
}
