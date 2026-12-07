<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCA\Vereinsaufnahme\Notification\Notifier;

class Application extends App implements IBootstrap {

    public const APP_ID = 'vereinsaufnahme';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(
        IRegistrationContext $context
    ): void {

        $context->registerNotifierService(
            Notifier::class
        );
    }

    public function boot(
        IBootContext $context
    ): void {
    }
}
