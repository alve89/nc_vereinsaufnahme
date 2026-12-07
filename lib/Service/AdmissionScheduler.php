<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCA\Vereinsaufnahme\BackgroundJob\ProcessAdmissionJob;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Queues the automatic admission as background job, only while it is
 * enabled. Callers (voting, released stops) are never interrupted.
 */
class AdmissionScheduler {

    public function __construct(
        private IConfig $config,
        private IJobList $jobList,
        private LoggerInterface $logger
    ) {
    }

    public function isEnabled(): bool {

        return $this->config->getAppValue(
            'vereinsaufnahme',
            'automatic_admission_enabled',
            'no'
        ) === 'yes';
    }

    /**
     * Never throws.
     *
     * @return bool whether a run is queued
     */
    public function schedule(int $applicationId): bool {

        if ($applicationId <= 0 || !$this->isEnabled()) {
            return false;
        }

        $argument = ['applicationId' => $applicationId];

        try {

            if (!$this->jobList->has(ProcessAdmissionJob::class, $argument)) {
                $this->jobList->add(ProcessAdmissionJob::class, $argument);
            }

            return true;

        } catch (\Throwable $e) {

            $this->logger->error(
                'Automatische Mitgliederaufnahme konnte nicht '
                . 'eingeplant werden.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $applicationId,
                    'exceptionClass' => get_class($e),
                ]
            );

            return false;
        }
    }
}
