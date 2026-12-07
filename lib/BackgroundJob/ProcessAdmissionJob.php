<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\BackgroundJob;

use OCA\Vereinsaufnahme\Service\AdmissionRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * One background run of the automatic admission for one application.
 * Queued after the board decision (or after a stop was released) and
 * removed from the queue before it runs.
 */
class ProcessAdmissionJob extends QueuedJob {

    public function __construct(
        ITimeFactory $time,
        private AdmissionRunner $runner
    ) {
        parent::__construct($time);

        // Admissions run one after another.
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {

        $applicationId = is_array($argument)
            ? ($argument['applicationId'] ?? null)
            : null;

        if (!is_int($applicationId) || $applicationId <= 0) {
            return;
        }

        $this->runner->run($applicationId);
    }
}
