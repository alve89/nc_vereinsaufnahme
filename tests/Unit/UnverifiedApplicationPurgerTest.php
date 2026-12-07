<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use OCA\Vereinsaufnahme\BackgroundJob\PurgeUnverifiedApplicationsJob;
use OCA\Vereinsaufnahme\Service\UnverifiedApplicationPurger;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Automatic deletion of applications whose e-mail address was never
 * confirmed.
 */
final class UnverifiedApplicationPurgerTest extends TestCase {

    private const NOW = 1_800_000_000;

    /**
     * @param array<int, int|\Throwable> $deleteResults affected rows (or error) per id
     */
    private function createFixture(
        string $days = '7',
        array $candidates = [],
        array $deleteResults = [],
    ): array {

        $world = (object)[
            'stored' => ['unverified_retention_days' => $days],
            'writes' => [],
            'queries' => [],
            'statements' => [],
            'log' => [],
            'infos' => [],
            'errors' => [],
        ];

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, $default = '') =>
                $app === 'vereinsaufnahme' ? ($world->stored[$key] ?? $default) : $default
        );
        $config->method('setAppValue')->willReturnCallback(
            static function (string $app, string $key, $value) use ($world): void {
                $world->writes[] = [$app, $key, $value];
                $world->stored[$key] = $value;
            }
        );

        $db = $this->createStub(IDBConnection::class);
        $db->method('executeQuery')->willReturnCallback(
            function (string $sql, array $params = []) use ($world, $candidates): IResult {
                $world->queries[] = [$sql, $params];
                $result = $this->createStub(IResult::class);
                $result->method('fetchAll')->willReturn($candidates);

                return $result;
            }
        );
        $db->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use ($world, $deleteResults): int {
                $world->statements[] = [$sql, $params];
                $world->log[] = strtok(trim($sql), "\n") . ' #' . ($params[0] ?? '');

                if (str_starts_with(trim($sql), 'DELETE FROM *PREFIX*va_applications')) {
                    $result = $deleteResults[$params[0]] ?? 1;

                    if ($result instanceof \Throwable) {
                        throw $result;
                    }

                    return $result;
                }

                return 1;
            }
        );

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(
                static function () use ($world, $method): void {
                    $world->log[] = $method;
                }
            );
        }

        $time = $this->createStub(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->infos[] = $context;
            }
        );
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->errors[] = $context;
            }
        );

        return [
            'service' => new UnverifiedApplicationPurger($config, $db, $time, $logger),
            'world' => $world,
        ];
    }

    private static function statementsFor(object $world, string $start): array {
        return array_values(array_filter(
            $world->statements,
            static fn (array $s) => str_starts_with(trim($s[0]), $start)
        ));
    }

    // ----- setting -----

    #[DataProvider('storedDays')]
    public function testReadsDays(string $stored, ?int $expected): void {
        self::assertSame($expected, $this->createFixture($stored)['service']->getDays());
    }

    public static function storedDays(): array {
        return [
            'off' => ['', null],
            'seven' => ['7', 7],
            'minimum' => ['3', 3],
            'maximum' => ['365', 365],
            'too short' => ['2', null],
            'zero' => ['0', null],
            'too long' => ['366', null],
            'text' => ['sieben', null],
            'negative' => ['-7', null],
            'decimal' => ['7.5', null],
            'blank around' => [' 7', null],
        ];
    }

    #[DataProvider('validDays')]
    public function testStoresDays(?int $days, string $stored): void {

        $f = $this->createFixture('');

        $f['service']->setDays($days);

        self::assertSame([['vereinsaufnahme', 'unverified_retention_days', $stored]], $f['world']->writes);
    }

    public static function validDays(): array {
        return [
            'off' => [null, ''],
            'minimum' => [3, '3'],
            'thirty' => [30, '30'],
            'maximum' => [365, '365'],
        ];
    }

    #[DataProvider('invalidDays')]
    public function testRejectsDaysOutsideRange(int $days): void {

        $f = $this->createFixture('7');

        try {
            $f['service']->setDays($days);
            self::fail('Expected DomainException');
        } catch (DomainException $e) {
            self::assertSame('Die Frist muss zwischen 3 und 365 Tagen liegen.', $e->getMessage());
        }

        self::assertSame([], $f['world']->writes);
    }

    public static function invalidDays(): array {
        return [[2], [0], [-1], [366], [100000]];
    }

    // ----- purge -----

    public function testDoesNothingWhileOff(): void {

        $f = $this->createFixture('', [['id' => 1, 'email' => 'a@example.org']]);

        self::assertSame(0, $f['service']->purge());
        self::assertSame(0, $f['service']->countDue());
        self::assertSame([], $f['world']->queries);
        self::assertSame([], $f['world']->statements);
        self::assertSame([], $f['world']->infos);
    }

    public function testSelectsOldUnconfirmedApplications(): void {

        $f = $this->createFixture('7');

        $f['service']->purge();

        [$sql, $params] = $f['world']->queries[0];

        self::assertStringContainsString('FROM *PREFIX*va_applications', $sql);
        self::assertStringContainsString('status = ?', $sql);
        self::assertStringContainsString('verified_at IS NULL', $sql);
        self::assertStringContainsString('created_at < ?', $sql);
        self::assertStringEndsWith('LIMIT 100', $sql);
        self::assertSame(['pending_verification', self::NOW - 7 * 86400], $params);
    }

    public function testDeletesEachApplicationUnderLock(): void {

        $f = $this->createFixture('30', [
            ['id' => '11', 'email' => 'a@example.org'],
            ['id' => '12', 'email' => 'b@example.org'],
        ]);

        self::assertSame(2, $f['service']->purge());

        self::assertSame(
            [
                'beginTransaction',
                'INSERT INTO *PREFIX*va_submission_locks #' . hash('sha256', 'a@example.org'),
                'DELETE FROM *PREFIX*va_applications #11',
                'DELETE FROM *PREFIX*va_tokens WHERE application_id = ? #11',
                'DELETE FROM *PREFIX*va_votes WHERE application_id = ? #11',
                'DELETE FROM *PREFIX*va_submission_locks WHERE email_hash = ? #' . hash('sha256', 'a@example.org'),
                'commit',
                'beginTransaction',
                'INSERT INTO *PREFIX*va_submission_locks #' . hash('sha256', 'b@example.org'),
                'DELETE FROM *PREFIX*va_applications #12',
                'DELETE FROM *PREFIX*va_tokens WHERE application_id = ? #12',
                'DELETE FROM *PREFIX*va_votes WHERE application_id = ? #12',
                'DELETE FROM *PREFIX*va_submission_locks WHERE email_hash = ? #' . hash('sha256', 'b@example.org'),
                'commit',
            ],
            $f['world']->log
        );

        self::assertSame(
            [['app' => 'vereinsaufnahme', 'deleted' => 2, 'failed' => 0, 'retentionDays' => 30]],
            $f['world']->infos
        );
    }

    public function testDeleteRechecksAllConditions(): void {

        $f = $this->createFixture('7', [['id' => 11, 'email' => 'a@example.org']]);

        $f['service']->purge();

        [$sql, $params] = self::statementsFor($f['world'], 'DELETE FROM *PREFIX*va_applications')[0];

        foreach ([
            'id = ?',
            'status = ?',
            'verified_at IS NULL',
            'created_at < ?',
            'member_id IS NULL',
            'nc_user_id IS NULL',
            'integration_step IS NULL',
            'processing_started_at IS NULL',
            'processing_attempts = 0',
            'NOT EXISTS',
            'FROM *PREFIX*va_tokens',
            'used_at IS NULL',
            'expires_at > ?',
        ] as $condition) {
            self::assertStringContainsString($condition, $sql);
        }

        self::assertSame([11, 'pending_verification', self::NOW - 7 * 86400, 11, self::NOW], $params);

        // All conditions must hold together (an OR would delete far more).
        self::assertSame(
            'DELETE FROM *PREFIX*va_applications WHERE id = ? AND status = ? '
            . 'AND verified_at IS NULL AND created_at < ? AND member_id IS NULL '
            . 'AND nc_user_id IS NULL AND integration_step IS NULL '
            . 'AND processing_started_at IS NULL AND processing_attempts = 0 '
            . 'AND NOT EXISTS ( SELECT 1 FROM *PREFIX*va_tokens WHERE application_id = ? '
            . 'AND used_at IS NULL AND expires_at > ? )',
            trim(preg_replace('/\s+/', ' ', $sql))
        );
    }

    public function testSelectionIsExact(): void {

        $f = $this->createFixture('7');

        $f['service']->purge();

        self::assertSame(
            'SELECT id, email FROM *PREFIX*va_applications WHERE status = ? '
            . 'AND verified_at IS NULL AND created_at < ? ORDER BY id ASC LIMIT 100',
            trim(preg_replace('/\s+/', ' ', $f['world']->queries[0][0]))
        );
    }

    public function testKeepsApplicationThatNoLongerQualifies(): void {

        // E.g. confirmed or given a new valid link in the meantime.
        $f = $this->createFixture('7', [
            ['id' => 11, 'email' => 'a@example.org'],
            ['id' => 12, 'email' => 'b@example.org'],
        ], [11 => 0]);

        self::assertSame(1, $f['service']->purge());

        self::assertSame([], array_filter(
            $f['world']->statements,
            static fn (array $s) => ($s[1][0] ?? null) === 11 && str_contains($s[0], 'va_tokens WHERE')
        ));
        // The lock is released in any case.
        self::assertCount(2, self::statementsFor($f['world'], 'DELETE FROM *PREFIX*va_submission_locks'));
        self::assertNotContains('rollBack', $f['world']->log);
        self::assertSame(1, $f['world']->infos[0]['deleted']);
    }

    public function testErrorRollsBackAndContinues(): void {

        $f = $this->createFixture('7', [
            ['id' => 11, 'email' => 'geheim@example.org'],
            ['id' => 12, 'email' => 'b@example.org'],
        ], [11 => new RuntimeException('SQLSTATE secret')]);

        self::assertSame(1, $f['service']->purge());

        self::assertSame('rollBack', $f['world']->log[3]);
        self::assertContains('DELETE FROM *PREFIX*va_applications #12', $f['world']->log);
        self::assertSame(11, $f['world']->errors[0]['applicationId']);
        self::assertSame(RuntimeException::class, $f['world']->errors[0]['exceptionClass']);
        self::assertSame(['deleted' => 1, 'failed' => 1], array_intersect_key($f['world']->infos[0], ['deleted' => 0, 'failed' => 0]));

        $logs = json_encode([$f['world']->errors, $f['world']->infos]);
        self::assertStringNotContainsString('secret', $logs);
        self::assertStringNotContainsString('geheim', $logs);
    }

    public function testNothingDueLogsNothing(): void {

        $f = $this->createFixture('7');

        self::assertSame(0, $f['service']->purge());
        self::assertSame([], $f['world']->statements);
        self::assertSame([], $f['world']->infos);
    }

    public function testCountsDueApplicationsWithoutLimit(): void {

        $f = $this->createFixture('14', [
            ['id' => 1, 'email' => 'a@example.org'],
            ['id' => 2, 'email' => 'b@example.org'],
        ]);

        self::assertSame(2, $f['service']->countDue());
        self::assertStringNotContainsString('LIMIT', $f['world']->queries[0][0]);
        self::assertSame(self::NOW - 14 * 86400, $f['world']->queries[0][1][1]);
        self::assertSame([], $f['world']->statements);
    }

    // ----- background job -----

    public function testJobRunsDailyAndPurges(): void {

        $purger = $this->createMock(UnverifiedApplicationPurger::class);
        $purger->expects(self::once())->method('purge')->willReturn(0);

        $job = new PurgeUnverifiedApplicationsJob($this->createStub(ITimeFactory::class), $purger);

        self::assertSame(86400, $job->getInterval());
        self::assertFalse($job->getAllowParallelRuns());

        (new \ReflectionMethod($job, 'run'))->invoke($job, null);
    }
}
