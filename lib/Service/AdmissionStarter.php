<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use Psr\Log\LoggerInterface;

/**
 * Starts the automatic admission directly in the current request
 * (board decision, manual start, released stop), so it does not wait
 * for the next cron run.
 *
 * Only if the admission did not begin at all (for example because the
 * lock was not available) it is queued as background job instead. A run
 * that began and was interrupted is never started again here; the
 * watchdog stops it for manual review.
 */
class AdmissionStarter {

    /** Seconds a web request may take for one admission. */
    public const TIME_LIMIT = 300;

    public function __construct(
        private AdmissionScheduler $scheduler,
        private AdmissionRunner $runner,
        private ApplicationMapper $applicationMapper,
        private LoggerInterface $logger
    ) {
    }

    public function isEnabled(): bool {
        return $this->scheduler->isEnabled();
    }

    /**
     * Never throws.
     *
     * @return bool whether the admission ran or is queued
     */
    public function start(int $applicationId): bool {

        if ($applicationId <= 0 || !$this->scheduler->isEnabled()) {
            return false;
        }

        $this->keepRunning();

        // Records stops itself and never throws.
        $this->runner->run($applicationId);

        try {
            $application = $this->applicationMapper->find($applicationId);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Stand der Mitgliederaufnahme nicht lesbar.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $applicationId,
                    'exceptionClass' => get_class($e),
                ]
            );

            return false;
        }

        if (!self::notBegun($application)) {
            return true;
        }

        // Nothing has happened yet, so queueing is no repetition.
        return $this->scheduler->schedule($applicationId);
    }

    private static function notBegun(Application $application): bool {
        return
            $application->getStatus() === Application::STATUS_APPROVED &&
            $application->getIntegrationStep() === null &&
            $application->getProcessingError() === null &&
            $application->getCompletedAt() === null;
    }

    /**
     * The admission must not end halfway because the browser was closed
     * or the request time limit was reached.
     */
    protected function keepRunning(): void {

        ignore_user_abort(true);

        $limit = (int)ini_get('max_execution_time');

        if ($limit > 0 && $limit < self::TIME_LIMIT) {
            @set_time_limit(self::TIME_LIMIT);
        }
    }
}
