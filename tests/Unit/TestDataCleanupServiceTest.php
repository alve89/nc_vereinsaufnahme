<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use OCA\Vereinsaufnahme\BackgroundJob\ProcessAdmissionJob;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCA\Vereinsaufnahme\Service\TestDataCleanupService;
use OCA\Vereinsaufnahme\Service\TestMemberDataService;
use OCA\Vereinsbuchhaltung\Service\ReimbursementDraftCleaner;
use OCP\BackgroundJob\IJobList;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Test data cleanup: only test applications, everything of their members
 * (collected and deleted by TestMemberDataService) and the accounts the
 * admission created.
 */
final class TestDataCleanupServiceTest extends TestCase {

    private static function app(int $id, array $values = []): array {
        return $values + [
            'id' => $id,
            'status' => 'completed',
            'member_id' => 100 + $id,
            'member_number' => '2026-000' . $id,
            'nc_user_id' => 'test.' . $id,
            'account_action' => 'create_new',
            'processing_error' => null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $applications rows with test_application = 1
     * @param array<int, array{number?: ?string}> $members existing vbh members
     */
    private function createFixture(array $applications, array $members = [], array $options = []): array {

        $world = (object)[
            'statements' => [],
            'log' => [],
            'deletedUsers' => [],
            'cleared' => [],
            'infos' => [],
            'errors' => [],
            'collected' => [],
            'deletedData' => [],
            'files' => [],
            'drafts' => [],
            'removedJobs' => [],
            'sharedChecks' => [],
        ];

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, $default = '') =>
                [$app, $key] === ['vereinsaufnahme', 'test_mode'] ? ($options['testMode'] ?? 'yes') : $default
        );

        $result = function (array $rows): IResult {
            $r = $this->createStub(IResult::class);
            $r->method('fetchAll')->willReturn($rows);
            $r->method('fetch')->willReturn($rows[0] ?? false);

            return $r;
        };

        $db = $this->createStub(IDBConnection::class);
        $db->method('executeQuery')->willReturnCallback(
            static function (string $sql, array $p = []) use ($applications, $members, $result): IResult {
                $sql = preg_replace('/\s+/', ' ', $sql);

                if (str_contains($sql, 'FROM *PREFIX*va_applications WHERE test_application = 1')) {
                    return $result($applications);
                }
                if (str_contains($sql, 'FROM *PREFIX*vbh_members WHERE id = ?')) {
                    $m = $members[$p[0]] ?? null;

                    return $result($m === null ? [] : [[
                        'id' => $p[0],
                        'member_number' => array_key_exists('number', $m) ? $m['number'] : '2026-000' . ($p[0] - 100),
                    ]]);
                }

                throw new RuntimeException('unexpected query ' . $sql);
            }
        );
        $db->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $p = []) use ($world, $options): int {
                $world->statements[] = [$sql, $p];
                $world->log[] = $sql . ' ' . json_encode($p);

                if (str_starts_with($sql, 'DELETE FROM *PREFIX*va_applications')) {
                    if (($options['applicationGone'] ?? null) === $p[0]) {
                        return 0;
                    }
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

        $users = $this->createStub(IUserManager::class);
        $users->method('userExists')->willReturnCallback(
            static fn (string $uid) => !in_array($uid, $options['missingUsers'] ?? [], true)
        );
        $users->method('get')->willReturnCallback(
            function (string $uid) use ($world, $options): IUser {
                $user = $this->createStub(IUser::class);
                $user->method('delete')->willReturnCallback(
                    static function () use ($world, $uid, $options): bool {
                        if (in_array($uid, $options['undeletable'] ?? [], true)) {
                            return false;
                        }
                        $world->deletedUsers[] = $uid;
                        $world->log[] = 'delete user ' . $uid;

                        return true;
                    }
                );

                return $user;
            }
        );

        $groups = $this->createStub(IGroupManager::class);
        $groups->method('isInGroup')->willReturnCallback(
            static fn (string $uid, string $gid) => in_array([$uid, $gid], $options['memberships'] ?? [], true)
        );

        $notifications = $this->createStub(NotificationService::class);
        $notifications->method('clearAll')->willReturnCallback(
            static function (int $id) use ($world): void {
                $world->cleared[] = $id;
            }
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(
            static function (string $m, array $c = []) use ($world): void {
                $world->infos[] = $c;
            }
        );
        $logger->method('error')->willReturnCallback(
            static function (string $m, array $c = []) use ($world): void {
                $world->errors[] = $c;
            }
        );

        $memberData = $this->createStub(TestMemberDataService::class);
        $memberData->method('collect')->willReturnCallback(
            static function (int $memberId) use ($world, $options, $members): array {
                $world->collected[] = $memberId;
                $world->log[] = 'collect ' . $memberId;
                $exists = isset($members[$memberId]) && !in_array($memberId, $options['vanishedMembers'] ?? [], true);

                return ['vbh_members' => $exists ? [$memberId] : []];
            }
        );
        $memberData->method('sharedBookings')->willReturnCallback(
            static function (array $data) use ($world, $options): int {
                $m = $data['vbh_members'][0] ?? null;
                $world->sharedChecks[] = $m;
                if (in_array($m, $options['shared'] ?? [], true)) {
                    return 1;
                }
                // Shared only from the second check on (inside the transaction).
                if (in_array($m, $options['sharedLate'] ?? [], true)) {
                    return count(array_keys($world->sharedChecks, $m, true)) > 1 ? 1 : 0;
                }

                return 0;
            }
        );
        $memberData->method('delete')->willReturnCallback(
            static function (array $data, ?string $account) use ($world, $options): array {
                if (($options['failOn'] ?? null) === 'member data') {
                    throw new RuntimeException('SQLSTATE secret');
                }
                $world->deletedData[] = [$data['vbh_members'], $account];
                $world->log[] = 'delete member data';

                return ['files' => ['member' => $data['vbh_members']]];
            }
        );
        $memberData->method('deleteFiles')->willReturnCallback(
            static function (array $files) use ($world, $options): int {
                $world->files[] = $files;
                $world->log[] = 'delete files';

                return $options['failedFiles'] ?? 0;
            }
        );

        $drafts = $this->createStub(ReimbursementDraftCleaner::class);
        $drafts->method('deleteAllForMember')->willReturnCallback(
            static function (int $memberId) use ($world): void {
                $world->drafts[] = $memberId;
                $world->log[] = 'drafts ' . $memberId;
            }
        );

        $jobs = $this->createStub(IJobList::class);
        $jobs->method('remove')->willReturnCallback(
            static function ($job, $argument = null) use ($world): void {
                $world->removedJobs[] = [$job, $argument];
            }
        );

        return [
            'service' => new TestDataCleanupService(
                $config, $db, $users, $groups, $notifications, $logger, $memberData, $drafts, $jobs
            ),
            'world' => $world,
        ];
    }

    private static function deletes(object $world, string $table): array {
        return array_values(array_map(
            static fn (array $s) => $s[1],
            array_filter($world->statements, static fn (array $s) => str_starts_with($s[0], 'DELETE FROM *PREFIX*' . $table . ' '))
        ));
    }

    public function testRefusesOutsideTestMode(): void {

        $f = $this->createFixture([self::app(1)], [101 => []], ['testMode' => 'no']);

        try {
            $f['service']->cleanup('admin.user');
            self::fail('Expected DomainException');
        } catch (DomainException $e) {
            self::assertSame('Testdaten können nur im Testmodus gelöscht werden.', $e->getMessage());
        }

        self::assertSame([], $f['world']->statements);
        self::assertSame([], $f['world']->deletedUsers);
        self::assertSame([], $f['world']->collected);
    }

    public function testDeletesApplicationAllMemberDataAndCreatedAccount(): void {

        $f = $this->createFixture([self::app(1)], [101 => []]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(['applications' => 1, 'members' => 1, 'accounts' => 1, 'skipped' => []], $result);
        self::assertSame(['test.1'], $f['world']->deletedUsers);
        self::assertSame([[[101], 'test.1']], $f['world']->deletedData);
        self::assertSame([['member' => [101]]], $f['world']->files);
        self::assertSame([101], $f['world']->drafts);
        self::assertSame([[1]], self::deletes($f['world'], 'va_votes'));
        self::assertSame([[1]], self::deletes($f['world'], 'va_tokens'));
        self::assertSame([[1]], self::deletes($f['world'], 'va_applications'));
        self::assertSame([[ProcessAdmissionJob::class, ['applicationId' => 1]]], $f['world']->removedJobs);
        self::assertSame([1], $f['world']->cleared);

        // Account, drafts, then collect and delete in one transaction,
        // files only after the commit.
        $order = array_values(array_filter(
            $f['world']->log,
            static fn (string $l) => !str_starts_with($l, 'DELETE FROM')
        ));
        self::assertSame(
            ['collect 101', 'delete user test.1', 'drafts 101', 'beginTransaction', 'collect 101', 'delete member data', 'commit', 'delete files'],
            $order
        );

        self::assertSame('admin.user', $f['world']->infos[0]['actor']);
    }

    public function testOnlyTestApplicationIsDeleted(): void {

        $f = $this->createFixture([self::app(1)], [101 => []]);

        $f['service']->cleanup('admin.user');

        $sql = array_values(array_filter(
            $f['world']->statements,
            static fn (array $s) => str_starts_with($s[0], 'DELETE FROM *PREFIX*va_applications')
        ))[0][0];

        self::assertSame('DELETE FROM *PREFIX*va_applications WHERE id = ? AND test_application = 1', $sql);
    }

    public function testExistingAccountIsKeptAndNotTreatedAsTestAccount(): void {

        $f = $this->createFixture([self::app(1, ['account_action' => 'link_existing'])], [101 => []]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(0, $result['accounts']);
        self::assertSame(1, $result['members']);
        self::assertSame([], $f['world']->deletedUsers);
        // Its audit entries are not test data.
        self::assertSame([[[101], null]], $f['world']->deletedData);
    }

    public function testBoardAndAdminAccountsAreNeverDeleted(): void {

        $f = $this->createFixture(
            [self::app(1), self::app(2)],
            [101 => [], 102 => []],
            ['memberships' => [['test.1', 'Vorstand'], ['test.2', 'admin']]]
        );

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(
            [1 => 'Das Konto gehört zur Gruppe „Vorstand“.', 2 => 'Das Konto gehört zur Gruppe „admin“.'],
            $result['skipped']
        );
        self::assertSame([], $f['world']->deletedUsers);
        self::assertSame([], $f['world']->statements);
        self::assertSame([], $f['world']->deletedData);
    }

    public function testOwnAccountIsNeverDeleted(): void {

        $f = $this->createFixture([self::app(1, ['nc_user_id' => 'admin.user'])], [101 => []]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(0, $result['accounts']);
        self::assertSame([], $f['world']->deletedUsers);
        self::assertSame([[[101], null]], $f['world']->deletedData);
    }

    public function testMismatchingMemberNumberIsSkipped(): void {

        $f = $this->createFixture([self::app(1)], [101 => ['number' => '2026-0099']]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame([1 => 'Die Mitgliedsnummer passt nicht zum Antrag.'], $result['skipped']);
        self::assertSame([], $f['world']->statements);
        self::assertSame([], $f['world']->deletedUsers);
        self::assertSame([], $f['world']->collected);
    }

    public function testRunningAdmissionIsSkipped(): void {

        $f = $this->createFixture([
            self::app(1, ['status' => 'processing']),
            self::app(2, ['status' => 'processing', 'processing_error' => 'Stopp']),
        ], [101 => [], 102 => []]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame([1 => 'Die Aufnahme läuft gerade.'], $result['skipped']);
        self::assertSame(1, $result['applications']);
        self::assertSame([[[102], 'test.2']], $f['world']->deletedData);
    }

    public function testApplicationWithoutMemberOrAccount(): void {

        $f = $this->createFixture([self::app(1, [
            'status' => 'pending_vote', 'member_id' => null, 'member_number' => null,
            'nc_user_id' => null, 'account_action' => null,
        ])]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(['applications' => 1, 'members' => 0, 'accounts' => 0, 'skipped' => []], $result);
        self::assertSame([], $f['world']->collected);
        self::assertSame([], $f['world']->drafts);
        self::assertSame([], $f['world']->files);
    }

    public function testAlreadyMissingMemberAndAccount(): void {

        // Rerun after a partly finished cleanup.
        $f = $this->createFixture([self::app(1)], [], ['missingUsers' => ['test.1']]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(['applications' => 1, 'members' => 0, 'accounts' => 0, 'skipped' => []], $result);
        self::assertSame([], $f['world']->collected);
    }

    public function testAccountTracesGoAlsoWithoutMember(): void {

        $f = $this->createFixture([self::app(1)]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(['applications' => 1, 'members' => 0, 'accounts' => 1, 'skipped' => []], $result);
        self::assertSame([0], $f['world']->collected);
        self::assertSame([], $f['world']->drafts);
    }

    public function testMemberDeletedMeanwhileIsNotCounted(): void {

        $f = $this->createFixture([self::app(1)], [101 => []], ['vanishedMembers' => [101]]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(1, $result['applications']);
        self::assertSame(0, $result['members']);
    }

    public function testUndeletableAccountStopsThatApplication(): void {

        $f = $this->createFixture([self::app(1), self::app(2)], [101 => [], 102 => []], ['undeletable' => ['test.1']]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame([1 => 'Das Konto konnte nicht gelöscht werden.'], $result['skipped']);
        self::assertSame([[[102], 'test.2']], $f['world']->deletedData);
        self::assertSame(1, $f['world']->errors[0]['applicationId']);
    }

    public function testDatabaseErrorRollsBackAndContinues(): void {

        $f = $this->createFixture([self::app(1), self::app(2)], [101 => [], 102 => []], ['failOn' => 'member data']);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(
            [1 => 'Antrag und Mitglied konnten nicht gelöscht werden.', 2 => 'Antrag und Mitglied konnten nicht gelöscht werden.'],
            $result['skipped']
        );
        self::assertSame(2, substr_count(implode("\n", $f['world']->log), 'rollBack'));
        self::assertNotContains('commit', $f['world']->log);
        self::assertSame([], $f['world']->files);
        self::assertSame([], $f['world']->cleared);
        self::assertSame([], $f['world']->removedJobs);
        self::assertStringNotContainsString('secret', json_encode($f['world']->errors));
    }

    public function testChangedApplicationRollsBack(): void {

        $f = $this->createFixture([self::app(1)], [101 => []], ['applicationGone' => 1]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame([1 => 'Antrag und Mitglied konnten nicht gelöscht werden.'], $result['skipped']);
        self::assertContains('rollBack', $f['world']->log);
        self::assertNotContains('commit', $f['world']->log);
        self::assertSame([], $f['world']->files);
    }

    public function testUndeletableFilesAreLoggedButCount(): void {

        $f = $this->createFixture([self::app(1)], [101 => []], ['failedFiles' => 2]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame(1, $result['applications']);
        self::assertSame([], $result['skipped']);
        self::assertSame('files', $f['world']->errors[0]['failed']);
    }

    public function testSharedBookingStopsBeforeAnythingIsDeleted(): void {

        $f = $this->createFixture([self::app(1), self::app(2)], [101 => [], 102 => []], ['shared' => [101]]);

        self::assertSame(TestDataCleanupService::SHARED_BOOKING, $f['service']->preview('admin.user')[0]['blocked']);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame([1 => TestDataCleanupService::SHARED_BOOKING], $result['skipped']);
        self::assertSame(['test.2'], $f['world']->deletedUsers);
        self::assertSame([[[102], 'test.2']], $f['world']->deletedData);
    }

    public function testBookingSharedMeanwhileRollsBack(): void {

        $f = $this->createFixture([self::app(1)], [101 => []], ['sharedLate' => [101]]);

        $result = $f['service']->cleanup('admin.user');

        self::assertSame([1 => TestDataCleanupService::SHARED_BOOKING], $result['skipped']);
        self::assertSame([], $f['world']->deletedData);
        self::assertContains('rollBack', $f['world']->log);
        self::assertNotContains('commit', $f['world']->log);
        self::assertSame([], $f['world']->files);
        self::assertSame([], self::deletes($f['world'], 'va_applications'));
    }

    public function testPreviewChangesNothing(): void {

        $f = $this->createFixture(
            [self::app(1), self::app(2, ['account_action' => 'link_existing'])],
            [101 => [], 102 => []],
            ['testMode' => 'no']
        );

        self::assertSame(
            [
                ['id' => 1, 'memberId' => 101, 'account' => 'test.1', 'blocked' => null],
                ['id' => 2, 'memberId' => 102, 'account' => null, 'blocked' => null],
            ],
            $f['service']->preview('admin.user')
        );
        self::assertFalse($f['service']->isTestMode());
        self::assertSame([], $f['world']->statements);
        self::assertSame([], $f['world']->deletedUsers);
        self::assertSame([], $f['world']->deletedData);
        self::assertSame([], $f['world']->drafts);
    }
}
