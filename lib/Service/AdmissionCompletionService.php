<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use LogicException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Last admission step: invitation_sent → completed. Sets the status
 * completed, writes an audit log entry with the application reference
 * and the board decision and notifies the board after the commit.
 */
class AdmissionCompletionService {

    public const STEP_COMPLETED = 'completed';

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private AdmissionCheckpointGuard $guard,
        private NotificationService $notificationService,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @return string the reached checkpoint
     */
    public function complete(int $applicationId): string {

        if (
            $this->config->getAppValue(
                'vereinsaufnahme',
                'automatic_admission_enabled',
                'no'
            ) !== 'yes'
        ) {
            throw new DomainException(
                'Die automatische Aufnahme ist deaktiviert.'
            );
        }

        if ($applicationId <= 0) {
            throw new DomainException('Ungültige Antrags-ID.');
        }

        if ($this->db->inTransaction()) {
            throw new LogicException(
                'Es ist bereits eine Datenbanktransaktion aktiv.'
            );
        }

        $this->db->beginTransaction();

        try {

            $application = $this->guard->lock($applicationId);

            if (self::isCompleted($application)) {
                // Done before: no second notification.
                $this->db->commit();

                return self::STEP_COMPLETED;
            }

            $decision = $this->guard
                ->validateAdmission($application, $applicationId)['decision'];

            if (
                $application->getIntegrationStep() !==
                    InvitationService::STEP_SENT
            ) {
                throw new DomainException(
                    AdmissionCheckpointGuard::INVALID_STATE
                );
            }

            $this->guard->assertReferences($application);

            $this->guard->validateLinkedMember($application, $applicationId);

            $now = time();

            $application->setStatus(Application::STATUS_COMPLETED);
            $application->setIntegrationStep(self::STEP_COMPLETED);
            $application->setCompletedAt($now);
            $application->setUpdatedAt($now);

            $this->applicationMapper->update($application);

            $this->db->commit();

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }

        $this->logger->info(
            'Mitgliederaufnahme abgeschlossen.',
            [
                'app' => 'vereinsaufnahme',
                'applicationId' => $applicationId,
                'memberId' => $application->getMemberId(),
                'assignmentId' => $application->getAssignmentId(),
                'accountAction' => $application->getAccountAction(),
                'decidedAt' => $application->getDecidedAt(),
                'approvals' => $decision['approvals'],
                'rejections' => $decision['rejections'],
            ]
        );

        try {
            $this->notificationService->notifyBoard(
                $application,
                NotificationService::EVENT_COMPLETED
            );
        } catch (\Throwable $e) {
            // The admission is complete; a missing notice is no stop.
            $this->logger->error(
                'Benachrichtigung über abgeschlossene Aufnahme '
                . 'fehlgeschlagen.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $applicationId,
                    'exceptionClass' => get_class($e),
                ]
            );
        }

        return self::STEP_COMPLETED;
    }

    public static function isCompleted(Application $application): bool {

        return
            $application->getStatus() === Application::STATUS_COMPLETED &&
            $application->getIntegrationStep() === self::STEP_COMPLETED &&
            $application->getCompletedAt() !== null &&
            $application->getProcessingError() === null;
    }
}
