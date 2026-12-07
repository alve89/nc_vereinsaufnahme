<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Periodic check of the automatic admission (only while enabled):
 *
 * - Lost starts: an application approved recently whose admission was
 *   never started (e.g. queueing failed) is queued again. Older
 *   approvals are left to the administrator ("Aufnahme starten"), so
 *   enabling the automation never starts old applications in bulk.
 *
 * - Interrupted runs: a started admission without progress for a long
 *   time and without an active run is stopped for manual review. It is
 *   never resumed automatically, because the interrupted step may have
 *   had an external effect.
 */
class AdmissionWatchdog {

    /** The job queued at approval gets this time to run first. */
    public const START_GRACE = 600;

    /** Only approvals of the last day are started automatically. */
    public const START_WINDOW = 86400;

    /** A run without progress for this long counts as interrupted. */
    public const STALE_AFTER = 3600;

    public const INTERRUPTED =
        'Die Aufnahmeverarbeitung wurde unterbrochen. '
        . 'Eine manuelle Prüfung ist erforderlich.';

    public function __construct(
        private AdmissionScheduler $scheduler,
        private ApplicationMapper $applicationMapper,
        private ILockingProvider $lockingProvider,
        private AdmissionFailureService $failureService,
        private ITimeFactory $timeFactory,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Never throws.
     *
     * @return array{started: list<int>, stopped: list<int>}
     */
    public function check(): array {

        $result = ['started' => [], 'stopped' => []];

        if (!$this->scheduler->isEnabled()) {
            return $result;
        }

        $now = $this->timeFactory->getTime();

        foreach ($this->load(Application::STATUS_APPROVED) as $application) {

            if (
                $application->getIntegrationStep() === null &&
                $this->isLostStart($application, $now) &&
                $this->scheduler->schedule((int)$application->getId())
            ) {
                $result['started'][] = (int)$application->getId();
            }
        }

        foreach (
            [Application::STATUS_APPROVED, Application::STATUS_PROCESSING]
            as $status
        ) {
            foreach ($this->load($status) as $application) {

                if (
                    $this->isStale($application, $now) &&
                    $this->stopInterrupted((int)$application->getId(), $now)
                ) {
                    $result['stopped'][] = (int)$application->getId();
                }
            }
        }

        if ($result['started'] !== [] || $result['stopped'] !== []) {
            $this->logger->info(
                'Überwachung der Mitgliederaufnahme.',
                ['app' => 'vereinsaufnahme'] + $result
            );
        }

        return $result;
    }

    private function isLostStart(Application $application, int $now): bool {

        $decidedAt = $application->getDecidedAt();

        return
            $application->getStatus() === Application::STATUS_APPROVED &&
            $application->getProcessingError() === null &&
            $application->getCompletedAt() === null &&
            is_int($decidedAt) &&
            $now - $decidedAt >= self::START_GRACE &&
            $now - $decidedAt <= self::START_WINDOW;
    }

    private function isStale(Application $application, int $now): bool {

        $updatedAt = $application->getUpdatedAt();
        $step = $application->getIntegrationStep();

        return
            in_array(
                $application->getStatus(),
                [Application::STATUS_APPROVED, Application::STATUS_PROCESSING],
                true
            ) &&
            $step !== null &&
            $step !== AdmissionCompletionService::STEP_COMPLETED &&
            $application->getProcessingError() === null &&
            $application->getCompletedAt() === null &&
            is_int($updatedAt) &&
            $now - $updatedAt >= self::STALE_AFTER;
    }

    /**
     * Holds the run lock, so no run can be active, and checks again.
     */
    private function stopInterrupted(int $applicationId, int $now): bool {

        $lock = AdmissionRunner::lockPath($applicationId);

        try {
            $this->lockingProvider->acquireLock(
                $lock,
                ILockingProvider::LOCK_EXCLUSIVE
            );
        } catch (LockedException) {
            // Still running.
            return false;
        } catch (\Throwable $e) {
            $this->logError($applicationId, $e);

            return false;
        }

        try {

            $application = $this->applicationMapper->find($applicationId);

            if (!$this->isStale($application, $now)) {
                return false;
            }

            return $this->failureService->record(
                $applicationId,
                new DomainException(self::INTERRUPTED)
            ) === self::INTERRUPTED;

        } catch (\Throwable $e) {
            $this->logError($applicationId, $e);

            return false;

        } finally {

            try {
                $this->lockingProvider->releaseLock(
                    $lock,
                    ILockingProvider::LOCK_EXCLUSIVE
                );
            } catch (\Throwable $e) {
                $this->logError($applicationId, $e);
            }
        }
    }

    /**
     * @return list<Application>
     */
    private function load(string $status): array {

        try {
            return $this->applicationMapper->findByStatus($status);
        } catch (\Throwable $e) {
            $this->logError(0, $e);

            return [];
        }
    }

    private function logError(int $applicationId, \Throwable $e): void {

        $this->logger->error(
            'Überwachung der Mitgliederaufnahme fehlgeschlagen.',
            [
                'app' => 'vereinsaufnahme',
                'applicationId' => $applicationId,
                'exceptionClass' => get_class($e),
            ]
        );
    }
}
