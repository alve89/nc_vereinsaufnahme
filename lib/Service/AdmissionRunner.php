<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Runs the automatic admission once, in the background job.
 *
 * Holds an exclusive lock per application, so two runs never work on
 * the same admission at the same time. Errors are recorded as visible
 * stop by the AdmissionProcessor and only logged here; nothing is
 * retried.
 */
class AdmissionRunner {

    public static function lockPath(int $applicationId): string {
        return 'vereinsaufnahme/admission/' . $applicationId;
    }

    public function __construct(
        private AdmissionScheduler $scheduler,
        private ILockingProvider $lockingProvider,
        private AdmissionProcessor $processor,
        private LoggerInterface $logger
    ) {
    }

    /**
     * Never throws.
     *
     * @return string|null the reached checkpoint, null if not finished
     */
    public function run(int $applicationId): ?string {

        if ($applicationId <= 0 || !$this->scheduler->isEnabled()) {
            return null;
        }

        $lock = self::lockPath($applicationId);

        try {
            $this->lockingProvider->acquireLock(
                $lock,
                ILockingProvider::LOCK_EXCLUSIVE
            );
        } catch (LockedException $e) {
            $this->logger->info(
                'Mitgliederaufnahme läuft bereits.',
                ['app' => 'vereinsaufnahme', 'applicationId' => $applicationId]
            );

            return null;
        } catch (\Throwable $e) {
            $this->logger->error(
                'Sperre für Mitgliederaufnahme nicht verfügbar.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $applicationId,
                    'exceptionClass' => get_class($e),
                ]
            );

            return null;
        }

        try {

            return $this->processor->process($applicationId);

        } catch (\Throwable $e) {

            $this->logger->warning(
                'Automatische Mitgliederaufnahme nicht abgeschlossen.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $applicationId,
                    'exceptionClass' => get_class($e),
                ]
            );

            return null;

        } finally {

            try {
                $this->lockingProvider->releaseLock(
                    $lock,
                    ILockingProvider::LOCK_EXCLUSIVE
                );
            } catch (\Throwable $e) {
                $this->logger->error(
                    'Sperre für Mitgliederaufnahme nicht freigegeben.',
                    [
                        'app' => 'vereinsaufnahme',
                        'applicationId' => $applicationId,
                        'exceptionClass' => get_class($e),
                    ]
                );
            }
        }
    }
}
