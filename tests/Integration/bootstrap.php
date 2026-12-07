<?php

declare(strict_types=1);

/**
 * Integration tests boot a real Nextcloud and change its data. They run
 * only on the staging instance test.cloud.dlhg.org and only when started
 * explicitly with VA_INTEGRATION=1, never on the live instance.
 */

use OCA\Vereinsaufnahme\Tests\Integration\RecordingMailer;
use OCP\Mail\IMailer;

$refuse = static function (string $reason): never {
    fwrite(STDERR, "Integrationstests verweigert: $reason\n");
    exit(1);
};

if (getenv('VA_INTEGRATION') !== '1') {
    $refuse('VA_INTEGRATION=1 ist nicht gesetzt.');
}

$serverRoot = realpath(dirname(__DIR__, 4));

if ($serverRoot === false || !str_ends_with($serverRoot, '/test.cloud.dlhg.org/live')) {
    $refuse('nur auf der Staging-Instanz test.cloud.dlhg.org erlaubt.');
}

require_once $serverRoot . '/lib/base.php';
require_once __DIR__ . '/RecordingMailer.php';

$config = \OC::$server->get(\OCP\IConfig::class);

if (
    $config->getSystemValueString('overwrite.cli.url') !== 'https://test.cloud.dlhg.org' ||
    $config->getSystemValueString('mail_smtpmode') !== 'null'
) {
    $refuse('die Instanz ist nicht als Staging mit abgeschaltetem Mailversand konfiguriert.');
}

// Record every mail instead of handing it to the (null) transport.
$innerMailer = \OC::$server->get(IMailer::class);
\OC::$server->registerService(
    IMailer::class,
    static fn () => new RecordingMailer($innerMailer)
);

\OC_App::loadApps();

require_once __DIR__ . '/IntegrationTestCase.php';
