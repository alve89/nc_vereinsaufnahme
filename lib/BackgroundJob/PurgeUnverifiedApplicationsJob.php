<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\BackgroundJob;

use OCA\Vereinsaufnahme\Service\UnverifiedApplicationPurger;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Once a day: delete applications whose e-mail address was never
 * confirmed, after the retention period set by an administrator. Does
 * nothing while no period is set.
 */
class PurgeUnverifiedApplicationsJob extends TimedJob {

    public const INTERVAL = 86400;

    public function __construct(
        ITimeFactory $time,
        private UnverifiedApplicationPurger $purger
    ) {
        parent::__construct($time);

        $this->setInterval(self::INTERVAL);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->purger->purge();
    }
}
