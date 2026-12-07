<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IRequest;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Service\AdmissionFailureService;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use OCA\Vereinsaufnahme\Service\InvitationService;
use OCA\Vereinsaufnahme\Service\NotificationService;

class ManagementController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private IConfig $config,
        private IDBConnection $db,
        private IGroupManager $groupManager,
        private IUserSession $userSession,
        private IURLGenerator $urlGenerator,
        private ApplicationMapper $applicationMapper,
        private NotificationService $notificationService,
        private LoggerInterface $logger,
        private AdmissionFailureService $failureService,
        private InvitationService $invitationService,
        private AdmissionStarter $admissionStarter
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Sends a new invitation (new password link) after an explicit
     * administrator decision, e.g. expired link or unclear delivery.
     * Nextcloud administrators only; not while impersonating.
     */
    public function resendInvitation(
        int $id,
        string $confirm = ''
    ): DataResponse|RedirectResponse {

        $user = $this->userSession->getUser();

        if (
            $user === null ||
            !$user->isEnabled() ||
            !$this->groupManager->isAdmin($user->getUID()) ||
            $this->userSession->getImpersonatingUserID() !== null
        ) {
            return new DataResponse(
                ['error' => 'Keine Berechtigung.'],
                Http::STATUS_FORBIDDEN
            );
        }

        if ($confirm !== '1') {
            return new DataResponse(
                ['error' => 'Versand nicht bestätigt.'],
                Http::STATUS_BAD_REQUEST
            );
        }

        try {
            $this->invitationService->resend($id, $user->getUID());
        } catch (\DomainException $e) {
            return new DataResponse(
                ['error' => $e->getMessage()],
                Http::STATUS_CONFLICT
            );
        } catch (\Throwable $e) {
            // Delivery state unclear: make it visible on the page.
            $this->failureService->record($id, $e);

            $this->logger->error(
                'Erneuter Versand der Einladung fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $id,
                    'exceptionClass' => get_class($e),
                ]
            );

            return new DataResponse(
                ['error' => 'Die Einladung konnte nicht gesendet werden.'],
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

    /**
     * Releases a stopped admission after manual review.
     * Nextcloud administrators only (no NoAdminRequired attribute) and
     * additionally checked here; not while impersonating.
     */
    public function resetError(
        int $id,
        string $confirm = ''
    ): DataResponse|RedirectResponse {

        $user = $this->userSession->getUser();

        if (
            $user === null ||
            !$user->isEnabled() ||
            !$this->groupManager->isAdmin($user->getUID()) ||
            $this->userSession->getImpersonatingUserID() !== null
        ) {
            return new DataResponse(
                ['error' => 'Keine Berechtigung.'],
                Http::STATUS_FORBIDDEN
            );
        }

        if ($confirm !== '1') {
            return new DataResponse(
                ['error' => 'Freigabe nicht bestätigt.'],
                Http::STATUS_BAD_REQUEST
            );
        }

        try {
            $this->failureService->clear($id, $user->getUID());
        } catch (\DomainException $e) {
            return new DataResponse(
                ['error' => $e->getMessage()],
                Http::STATUS_CONFLICT
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                'Aufheben eines Aufnahmestopps fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $id,
                    'exceptionClass' => get_class($e),
                ]
            );

            return new DataResponse(
                ['error' => 'Der Stopp konnte nicht aufgehoben werden.'],
                Http::STATUS_INTERNAL_SERVER_ERROR
            );
        }

        // Continue directly (only while enabled); every step
        // validates its state again.
        $this->admissionStarter->start($id);

        return new RedirectResponse(
            $this->urlGenerator->linkToRoute(
                'vereinsaufnahme.page.detail',
                ['id' => $id]
            )
        );
    }

    /**
     * Starts the automatic admission for an approved application that
     * was not started, e.g. approved while automatic admission was
     * disabled. Nextcloud administrators only; not while impersonating.
     */
    public function startAdmission(
        int $id,
        string $confirm = ''
    ): DataResponse|RedirectResponse {

        $user = $this->userSession->getUser();

        if (
            $user === null ||
            !$user->isEnabled() ||
            !$this->groupManager->isAdmin($user->getUID()) ||
            $this->userSession->getImpersonatingUserID() !== null
        ) {
            return new DataResponse(
                ['error' => 'Keine Berechtigung.'],
                Http::STATUS_FORBIDDEN
            );
        }

        if ($confirm !== '1') {
            return new DataResponse(
                ['error' => 'Start nicht bestätigt.'],
                Http::STATUS_BAD_REQUEST
            );
        }

        if (!$this->admissionStarter->isEnabled()) {
            return new DataResponse(
                ['error' => 'Die automatische Aufnahme ist deaktiviert.'],
                Http::STATUS_CONFLICT
            );
        }

        try {
            $application = $this->applicationMapper->find($id);
        } catch (\Throwable $e) {
            return new DataResponse(
                ['error' => 'Der Antrag wurde nicht gefunden.'],
                Http::STATUS_NOT_FOUND
            );
        }

        if (
            $application->getStatus() !== Application::STATUS_APPROVED ||
            $application->getIntegrationStep() !== null ||
            $application->getProcessingError() !== null
        ) {
            return new DataResponse(
                ['error' => 'Die Aufnahme kann für diesen Antrag nicht '
                    . 'gestartet werden.'],
                Http::STATUS_CONFLICT
            );
        }

        if (!$this->admissionStarter->start($id)) {
            return new DataResponse(
                ['error' => 'Die Aufnahme konnte nicht gestartet werden.'],
                Http::STATUS_INTERNAL_SERVER_ERROR
            );
        }

        $this->logger->info(
            'Automatische Mitgliederaufnahme manuell gestartet.',
            [
                'app' => 'vereinsaufnahme',
                'applicationId' => $id,
                'actor' => $user->getUID(),
            ]
        );

        return new RedirectResponse(
            $this->urlGenerator->linkToRoute(
                'vereinsaufnahme.page.detail',
                ['id' => $id]
            )
        );
    }

    #[NoAdminRequired]
    public function delete(
        int $id,
        string $confirm = ''
    ): DataResponse|RedirectResponse {

        $user = $this->userSession->getUser();

        if (
            $user === null ||
            !$user->isEnabled() ||
            !$this->groupManager->isInGroup(
                $user->getUID(),
                'Vorstand'
            )
        ) {
            return new DataResponse(
                ['error' => 'Keine Berechtigung.'],
                Http::STATUS_FORBIDDEN
            );
        }

        if (
            $this->config->getAppValue(
                'vereinsaufnahme',
                'test_mode',
                'no'
            ) !== 'yes'
        ) {
            return new DataResponse(
                ['error' => 'Der Testmodus ist deaktiviert.'],
                Http::STATUS_FORBIDDEN
            );
        }

        if ($confirm !== '1') {
            return new DataResponse(
                ['error' => 'Löschung nicht bestätigt.'],
                Http::STATUS_BAD_REQUEST
            );
        }

        try {
            $application = $this->applicationMapper->find($id);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(
                ['error' => 'Antrag nicht gefunden.'],
                Http::STATUS_NOT_FOUND
            );
        }

        $emailHash = hash(
            'sha256',
            $application->getEmail()
        );

        $this->db->beginTransaction();

        try {

            // Gleiche Sperre wie bei der Antragstellung.

            $this->db->executeStatement(
                'INSERT INTO *PREFIX*va_submission_locks
                 (email_hash) VALUES (?)
                 ON DUPLICATE KEY UPDATE email_hash = email_hash',
                [$emailHash]
            );

            // Nur unverarbeitete Anträge dürfen gelöscht werden.

            $affected = $this->db->executeStatement(
                'DELETE FROM *PREFIX*va_applications
                 WHERE id = ?
                 AND status IN (?, ?)
                 AND member_id IS NULL
                 AND nc_user_id IS NULL
                 AND integration_step IS NULL
                 AND processing_started_at IS NULL
                 AND processing_attempts = 0',
                [
                    $id,
                    Application::STATUS_PENDING_VERIFICATION,
                    Application::STATUS_PENDING_VOTE,
                ]
            );

            if ($affected !== 1) {

                $this->db->rollBack();

                return new DataResponse(
                    ['error' => 'Dieser Antrag darf nicht gelöscht werden.'],
                    Http::STATUS_CONFLICT
                );
            }

            foreach (['va_tokens', 'va_votes'] as $table) {

                $qb = $this->db->getQueryBuilder();

                $qb->delete($table)
                    ->where(
                        $qb->expr()->eq(
                            'application_id',
                            $qb->createNamedParameter($id)
                        )
                    )
                    ->executeStatement();
            }

            $qb = $this->db->getQueryBuilder();

            $qb->delete('va_submission_locks')
                ->where(
                    $qb->expr()->eq(
                        'email_hash',
                        $qb->createNamedParameter($emailHash)
                    )
                )
                ->executeStatement();

            $this->db->commit();

        } catch (\Throwable $e) {

            $this->db->rollBack();

            $this->logger->error(
                'Löschen eines Mitgliedsantrags fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $id,
                    'exceptionClass' => get_class($e),
                ]
            );

            return new DataResponse(
                ['error' => 'Der Antrag konnte nicht gelöscht werden.'],
                Http::STATUS_INTERNAL_SERVER_ERROR
            );
        }

        // Benachrichtigungen erst nach erfolgreicher Löschung entfernen.

        try {

            $this->notificationService->clearPending($id);

        } catch (\Throwable $e) {

            $this->logger->warning(
                'Entfernen der Benachrichtigungen fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $id,
                    'exceptionClass' => get_class($e),
                ]
            );
        }

        return new RedirectResponse(
            $this->urlGenerator->linkToRoute(
                'vereinsaufnahme.page.index'
            )
        );
    }
}
