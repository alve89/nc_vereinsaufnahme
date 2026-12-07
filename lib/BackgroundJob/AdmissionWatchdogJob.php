<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\BackgroundJob;

use OCA\Vereinsaufnahme\Service\AdmissionWatchdog;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Every 15 minutes: queue lost starts and stop interrupted runs of the
 * automatic admission. Does nothing while automatic admission is
 * disabled.
 */
class AdmissionWatchdogJob extends TimedJob {

    public const INTERVAL = 900;

    public function __construct(
        ITimeFactory $time,
        private AdmissionWatchdog $watchdog
    ) {
        parent::__construct($time);

        $this->setInterval(self::INTERVAL);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->watchdog->check();
    }
}
