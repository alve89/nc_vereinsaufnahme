<?php

declare(strict_types=1);

/**
 * Parallel worker for the integration tests (staging only, same guard as
 * the test bootstrap). Waits until the shared start time, then runs one
 * command and prints its result as JSON.
 *
 *   worker.php <startAt> run <applicationId>
 *   worker.php <startAt> reserve <applicationId>
 *   worker.php <startAt> submit <email>
 */

use OCA\Vereinsaufnahme\Service\AdmissionRunner;
use OCA\Vereinsaufnahme\Service\MemberNumberReservationService;
use OCA\Vereinsaufnahme\Service\SubmissionService;
use OCA\Vereinsaufnahme\Tests\Integration\IntegrationTestCase;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/bootstrap.php';

[, $startAt, $command, $argument] = $argv + [null, null, null, null];

while (microtime(true) < (float)$startAt) {
    usleep(1000);
}

try {
    $result = match ($command) {
        'run' => \OC::$server->get(AdmissionRunner::class)->run((int)$argument),
        'reserve' => \OC::$server->get(MemberNumberReservationService::class)->reserve((int)$argument),
        'submit' => \OC::$server->get(SubmissionService::class)->submit(
            IntegrationTestCase::applicationData((string)$argument)
        ),
        default => throw new InvalidArgumentException('unknown command'),
    };

    echo json_encode(['ok' => true, 'result' => $result]), "\n";
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()]), "\n";
    exit(2);
}
