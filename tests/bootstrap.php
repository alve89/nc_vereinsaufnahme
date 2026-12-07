<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

$nextcloudRoot = dirname(__DIR__, 3);

// Load Nextcloud's bundled third-party dependencies.
require_once $nextcloudRoot . '/3rdparty/autoload.php';

spl_autoload_register(
    static function (string $class) use ($nextcloudRoot): void {

        if (!str_starts_with($class, 'OCP\\')) {
            return;
        }

        $file = $nextcloudRoot . '/lib/public/'
            . str_replace('\\', '/', substr($class, 4))
            . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
);

spl_autoload_register(
    static function (string $class) use ($nextcloudRoot): void {

        $prefix = 'OCA\\Vereinsbuchhaltung\\';

        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $file = $nextcloudRoot
            . '/apps/vereinsbuchhaltung/lib/'
            . str_replace(
                '\\',
                '/',
                substr($class, strlen($prefix))
            )
            . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
);
