<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Settings;

use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class Section implements IIconSection {

    public function __construct(
        private IURLGenerator $url,
    ) {
    }

    public function getID(): string {
        return 'vereinsaufnahme';
    }

    public function getName(): string {
        return 'Vereinsaufnahme';
    }

    public function getPriority(): int {
        return 76;
    }

    public function getIcon(): string {
        return $this->url->imagePath(
            'vereinsaufnahme',
            'notification.svg'
        );
    }
}
