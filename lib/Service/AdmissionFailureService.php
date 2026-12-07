<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Makes stopped admissions visible.
 *
 * A stopped admission keeps its status (approved or processing) and its
 * integration step; the stored processing error blocks every further
 * automatic step until an administrator clears it after manual review.
 */
class AdmissionFailureService {

    public const TECHNICAL_ERROR =
        'Technischer Fehler bei der Aufnahmeverarbeitung. '
        . 'Eine manuelle Prüfung ist erforderlich.';

    private const MAX_LENGTH = 500;

    private const STOPPABLE_STATUSES = [
        Application::STATUS_APPROVED,
        Application::STATUS_PROCESSING,
    ];

    public function __construct(
        private IDBConnection $db,
        private ApplicationMapper $applicationMapper,
        private LoggerInterface $logger,
        private NotificationService $notificationService
    ) {
    }

    /**
     * Only own domain messages are shown; technical messages may contain
     * internal or personal data and are replaced by a generic text.
     */
    public function describe(\Throwable $error): string {

        if (!$error instanceof DomainException) {
            return self::TECHNICAL_ERROR;
        }

        $message = trim(
            preg_replace('/\s+/u', ' ', $error->getMessage()) ?? ''
        );

        if ($message === '') {
            return self::TECHNICAL_ERROR;
        }

        if (mb_strlen($message) > self::MAX_LENGTH) {
            $message = mb_substr($message, 0, self::MAX_LENGTH - 1) . '…';
        }

        return $message;
    }

    /**
     * Records the stop of an admission. Never throws: a failure while
     * recording must not hide the original error.
     *
     * @return string|null the stored message, null if nothing was stored
     */
    public function record(int $applicationId, \Throwable $error): ?string {

        $context = [
            'app' => 'vereinsaufnahme',
            'applicationId' => $applicationId,
            'exceptionClass' => get_class($error),
        ];

        if ($error instanceof DomainException) {
            $context['reason'] = $this->describe($error);
        }

        $this->logger->warning(
            'Automatische Mitgliederaufnahme gestoppt.',
            $context
        );

        if ($applicationId <= 0 || $this->db->inTransaction()) {
            $this->logger->error(
                'Stopp der Mitgliederaufnahme konnte nicht '
                . 'gespeichert werden.',
                ['app' => 'vereinsaufnahme', 'applicationId' => $applicationId]
            );

            return null;
        }

        $message = $this->describe($error);

        try {

            $this->db->beginTransaction();

            try {

                $application = $this->lock($applicationId);

                if (
                    $application === null ||
                    !in_array(
                        $application->getStatus(),
                        self::STOPPABLE_STATUSES,
                        true
                    ) ||
                    $application->getCompletedAt() !== null
                ) {
                    $this->db->rollBack();

                    return null;
                }

                // Keep the first reason of a stop.
                if ($application->getProcessingError() !== null) {
                    $this->db->rollBack();

                    return $application->getProcessingError();
                }

                $application->setProcessingError($message);
                $application->setUpdatedAt(time());

                $this->applicationMapper->update($application);

                $this->db->commit();

            } catch (\Throwable $e) {

                $this->db->rollBack();

                throw $e;
            }

        } catch (\Throwable $e) {

            $this->logger->error(
                'Stopp der Mitgliederaufnahme konnte nicht '
                . 'gespeichert werden.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $applicationId,
                    'exceptionClass' => get_class($e),
                ]
            );

            return null;
        }

        // Only a new stop is reported. The stop is stored already, a
        // failed notification must not change the result.
        try {
            $this->notificationService->notifyStop($application, $message);
        } catch (\Throwable) {
        }

        return $message;
    }

    /**
     * Releases a stopped admission for a new automatic attempt after
     * manual review. Every step validates its state again.
     */
    public function clear(int $applicationId, string $actorUid): void {

        if ($applicationId <= 0) {
            throw new DomainException('Ungültige Antrags-ID.');
        }

        if ($this->db->inTransaction()) {
            throw new \LogicException(
                'Es ist bereits eine Datenbanktransaktion aktiv.'
            );
        }

        $this->db->beginTransaction();

        try {

            $application = $this->lock($applicationId);

            if ($application === null) {
                throw new DomainException(
                    'Der Antrag wurde nicht gefunden.'
                );
            }

            if (
                $application->getProcessingError() === null ||
                !in_array(
                    $application->getStatus(),
                    self::STOPPABLE_STATUSES,
                    true
                ) ||
                $application->getCompletedAt() !== null
            ) {
                throw new DomainException(
                    'Für diesen Antrag liegt kein Stopp vor.'
                );
            }

            $application->setProcessingError(null);
            $application->setUpdatedAt(time());

            $this->applicationMapper->update($application);

            $this->db->commit();

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }

        $this->notificationService->clearStop($applicationId);

        $this->logger->info(
            'Stopp der Mitgliederaufnahme aufgehoben.',
            [
                'app' => 'vereinsaufnahme',
                'applicationId' => $applicationId,
                'actor' => $actorUid,
            ]
        );
    }

    private function lock(int $applicationId): ?Application {

        $result = $this->db->executeQuery(
            'SELECT id FROM *PREFIX*va_applications
             WHERE id = ? FOR UPDATE',
            [$applicationId]
        );

        try {
            $lockedId = $result->fetchOne();
        } finally {
            $result->closeCursor();
        }

        if (
            (!is_int($lockedId) && !is_string($lockedId)) ||
            (string)$lockedId !== (string)$applicationId
        ) {
            return null;
        }

        return $this->applicationMapper->find($applicationId);
    }
}
