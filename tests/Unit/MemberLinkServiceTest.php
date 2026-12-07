<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Vote;
use OCA\Vereinsaufnahme\Db\VoteMapper;
use OCA\Vereinsaufnahme\Service\AccountProvisioningService;
use OCA\Vereinsaufnahme\Service\AdmissionConfigurationValidator;
use OCA\Vereinsaufnahme\Service\AdmissionCheckpointGuard;
use OCA\Vereinsaufnahme\Service\AdmissionDecisionValidator;
use OCA\Vereinsaufnahme\Service\AdmissionMemberValidator;
use OCA\Vereinsaufnahme\Service\AdmissionStateValidator;
use OCA\Vereinsaufnahme\Service\MemberLinkService;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MemberLinkServiceTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'updates' => [],
            'linkCalls' => [],
            'freshFlags' => [],
            'stored' => null,
        ];

        $f = [
            'db' => $this->createStub(IDBConnection::class),
            'config' => $this->createStub(IConfig::class),
            'applications' => $this->createStub(ApplicationMapper::class),
            'votes' => $this->createStub(VoteMapper::class),
            'members' => $this->createStub(MemberService::class),
            'accounts' => $this->createStub(AccountProvisioningService::class),
            'configuration' => $this->createStub(
                AdmissionConfigurationValidator::class
            ),
            'result' => $this->createStub(IResult::class),
            'world' => $world,
        ];

        $now = time();

        $joinedAt = (
            new \DateTimeImmutable('@' . ($now - 60))
        )->setTimezone(
            new \DateTimeZone('Europe/Berlin')
        )->format('Y-m-d');

        $number = substr($joinedAt, 0, 4) . '-0001';
        $action = $options['accountAction'] ?? 'create_new';

        $a = new Application();
        $a->setId(7);
        $a->setStatus(Application::STATUS_PROCESSING);
        $a->setFirstName('Peter');
        $a->setLastName('Meier');
        $a->setEmail('peter@example.org');
        $a->setMembershipType('active');
        $a->setCreatedAt($now - 300);
        $a->setVerifiedAt($now - 240);
        $a->setVotingStartedAt($now - 180);
        $a->setDecidedAt($now - 60);
        $a->setProcessingStartedAt($now - 30);
        $a->setProcessingAttempts(1);
        $a->setIntegrationStep('account_ready');
        $a->setMemberId(42);
        $a->setAssignmentId(81);
        $a->setNcUserId('peter.meier');
        $a->setJoinedAt($joinedAt);
        $a->setMemberNumber($number);
        $a->setAccountAction($action);
        $a->setPlannedNcUserId('peter.meier');
        $a->setEligibleVoters(
            json_encode(['board1', 'board2', 'board3'])
        );

        $a->setAdmissionPlan(json_encode(array_replace([
            'planVersion' => 1,
            'applicationId' => 7,
            'status' => 'approved',
            'automaticAdmissionEnabled' => true,
            'joinedAt' => $joinedAt,
            'plannedAt' => $now - 30,
            'membershipType' => 'active',
            'accountAction' => $action,
            'plannedNcUserId' => 'peter.meier',
            'existingNcUserId' =>
                $action === 'link_existing' ? 'peter.meier' : null,
            'approvals' => ['board1', 'board2'],
            'rejections' => [],
        ], $options['planChanges'] ?? []), JSON_THROW_ON_ERROR));

        if (isset($options['modifyApplication'])) {
            $options['modifyApplication']($a);
        }

        $world->stored = $a;

        $votes = [];

        foreach (['board1', 'board2'] as $i => $uid) {
            $v = new Vote();
            $v->setId($i + 1);
            $v->setApplicationId(7);
            $v->setVoterUid($uid);
            $v->setDecision('approve');
            $v->setVotedAt($now - 60);
            $votes[] = $v;
        }

        $member = new Member();
        $member->setId(42);
        $member->setMemberType('person');
        $member->setFirstName('Peter');
        $member->setLastName('Meier');
        $member->setEmail('peter@example.org');
        $member->setMemberNumber($number);
        $member->setJoinedAt($joinedAt);

        if (isset($options['modifyMember'])) {
            $options['modifyMember']($member);
        }

        $f['config']->method('getAppValue')
            ->willReturn($options['enabled'] ?? 'yes');

        $f['db']->method('inTransaction')
            ->willReturn($options['inTransaction'] ?? false);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $f['db']->method($method)->willReturnCallback(
                static function () use ($world, $method): void {
                    $world->log[] = $method;
                }
            );
        }

        $f['db']->method('executeQuery')->willReturn($f['result']);

        $f['result']->method('fetchOne')->willReturn(
            array_key_exists('lockedId', $options)
                ? $options['lockedId']
                : 7
        );

        $f['applications']->method('find')->willReturnCallback(
            static fn () => clone $world->stored
        );

        $f['applications']->method('update')->willReturnCallback(
            static function (Application $app) use ($world, $options) {
                if ($options['updateFails'] ?? false) {
                    throw new RuntimeException('Update failed');
                }

                $world->updates[] = [
                    $app->getIntegrationStep(),
                    $app->getNcUserId(),
                ];
                $world->log[] = 'update:' . $app->getIntegrationStep();
                $world->stored = clone $app;

                return $app;
            }
        );

        if ($options['votesFail'] ?? false) {
            $f['votes']->method('findByApplication')
                ->willThrowException(new RuntimeException('Votes failed'));
        } else {
            $f['votes']->method('findByApplication')->willReturn($votes);
        }

        $f['members']->method('find')->willReturnCallback(
            static fn () => clone $member
        );

        $f['members']->method('findAll')->willReturnCallback(
            static fn () => array_merge(
                [clone $member],
                $options['otherMembers'] ?? []
            )
        );

        $f['members']->method('link')->willReturnCallback(
            static function (int $id, string $uid, bool $fresh = false) use (
                $world,
                $member,
                $options
            ) {
                $world->linkCalls[] = [$id, $uid];
                $world->freshFlags[] = $fresh;
                $world->log[] = 'link';

                if (isset($options['linkFails'])) {
                    throw $options['linkFails'];
                }

                $member->setNcUserId(
                    $options['linkResultUid'] ?? $uid
                );

                // Like vereinsbuchhaltung: a fresh account counts as confirmed.
                if ($fresh) {
                    $member->setNcLinkConfirmedAt('2026-12-06 12:00:00');
                }

                return clone $member;
            }
        );

        $f['accounts']->method('validateAccountIdentity')
            ->willReturnCallback(
                function () use ($world, $options) {
                    $world->log[] = 'identity';

                    if (isset($options['identityFails'])) {
                        throw $options['identityFails'];
                    }

                    return $this->createStub(IUser::class);
                }
            );

        if (isset($options['configurationFails'])) {
            $f['configuration']->method('validatePlan')
                ->willThrowException($options['configurationFails']);
        }

        $f['member'] = $member;

        $f['service'] = new MemberLinkService(
            $f['db'],
            $f['config'],
            $f['applications'],
            new AdmissionCheckpointGuard(
                $f['db'],
                $f['applications'],
                new AdmissionStateValidator(),
                new AdmissionDecisionValidator($f['votes']),
                $f['configuration'],
                $f['accounts'],
                $f['members'],
                new AdmissionMemberValidator()
            ),
            $f['members'],
            new AdmissionMemberValidator()
        );

        return $f;
    }

    private function expectFailure(
        array $f,
        string $exception,
        ?string $message = null
    ): void {
        try {
            $f['service']->link(7);
            self::fail('Expected ' . $exception);
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);

            if ($message !== null) {
                self::assertStringContainsString(
                    $message,
                    $e->getMessage()
                );
            }
        }
    }

    private function assertRolledBack(array $f, bool $linked = false): void {
        $world = $f['world'];

        self::assertSame([], $world->updates);
        self::assertCount($linked ? 1 : 0, $world->linkCalls);
        self::assertNotContains('commit', $world->log);
        self::assertSame(
            1,
            count(array_keys($world->log, 'rollBack', true))
        );
    }

    #[DataProvider('accountActions')]
    public function testLinkMember(string $action): void {

        $f = $this->createFixture(['accountAction' => $action]);

        self::assertSame(42, $f['service']->link(7));

        self::assertSame([[42, 'peter.meier']], $f['world']->linkCalls);
        self::assertSame('peter.meier', $f['member']->getNcUserId());

        // Only an account the admission created is confirmed directly
        // (no confirmation mail); an existing one keeps the confirmation.
        self::assertSame([$action === 'create_new'], $f['world']->freshFlags);
        self::assertSame($action === 'create_new', $f['member']->isNcLinkConfirmed());
        self::assertSame(
            [['member_linked', 'peter.meier']],
            $f['world']->updates
        );
        self::assertSame(
            ['beginTransaction', 'identity', 'link',
                'update:member_linked', 'commit'],
            $f['world']->log
        );

        $stored = $f['world']->stored;
        self::assertSame(Application::STATUS_PROCESSING, $stored->getStatus());
        self::assertSame(42, $stored->getMemberId());
        self::assertSame(81, $stored->getAssignmentId());
        self::assertNull($stored->getCompletedAt());
    }

    public static function accountActions(): array {
        return [['create_new'], ['link_existing']];
    }

    /** Linked by an older version: the retry confirms a fresh account once. */
    #[DataProvider('accountActions')]
    public function testRetryConfirmsUnconfirmedFreshAccount(string $action): void {

        $f = $this->createFixture([
            'accountAction' => $action,
            'modifyApplication' => static function ($a) {
                $a->setIntegrationStep('member_linked');
            },
            'modifyMember' => static function ($m) {
                $m->setNcUserId('peter.meier');
            },
        ]);

        self::assertSame(42, $f['service']->link(7));
        self::assertSame(42, $f['service']->link(7));

        $fresh = $action === 'create_new';
        self::assertSame($fresh ? [true] : [], $f['world']->freshFlags);
        self::assertSame($fresh, $f['member']->isNcLinkConfirmed());
        self::assertSame([], $f['world']->updates);
        self::assertNotContains('rollBack', $f['world']->log);
    }

    public function testRepeatedLinkIsIdempotent(): void {

        $f = $this->createFixture();

        self::assertSame(42, $f['service']->link(7));
        self::assertSame(42, $f['service']->link(7));

        self::assertCount(1, $f['world']->linkCalls);
        self::assertCount(1, $f['world']->updates);
        self::assertSame(2, count(array_keys($f['world']->log, 'commit', true)));
        self::assertNotContains('rollBack', $f['world']->log);
    }

    #[DataProvider('invalidRepeatedStates')]
    public function testInvalidRepeatedLink(array $options): void {

        $f = $this->createFixture(array_replace([
            'modifyApplication' => static function ($a) {
                $a->setIntegrationStep('member_linked');
            },
        ], $options));

        $this->expectFailure($f, DomainException::class);
        $this->assertRolledBack($f);
    }

    public static function invalidRepeatedStates(): array {

        $other = new Member();
        $other->setId(99);
        $other->setNcUserId('peter.meier');

        return [
            'member not linked' => [[]],
            'member linked elsewhere' => [[
                'modifyMember' => static function ($m) {
                    $m->setNcUserId('peter');
                },
            ]],
            'second member linked' => [[
                'modifyMember' => static function ($m) {
                    $m->setNcUserId('peter.meier');
                },
                'otherMembers' => [$other],
            ]],
            'member left' => [[
                'modifyMember' => static function ($m) {
                    $m->setNcUserId('peter.meier');
                    $m->setLeftAt('2026-12-31');
                },
            ]],
        ];
    }

    public function testRepeatedLinkValidatesIdentity(): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setIntegrationStep('member_linked');
            },
            'modifyMember' => static function ($m) {
                $m->setNcUserId('peter.meier');
            },
            'identityFails' => new DomainException('Konto ungültig'),
        ]);

        $this->expectFailure($f, DomainException::class, 'Konto ungültig');
        $this->assertRolledBack($f);
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequest(
        array $options,
        int $id,
        string $exception
    ): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->link($id);
            self::fail('Expected exception');
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertSame([], $f['world']->log);
    }

    public static function invalidRequests(): array {
        return [
            [['enabled' => 'no'], 7, DomainException::class],
            [[], 0, DomainException::class],
            [[], -3, DomainException::class],
            [['inTransaction' => true], 7, LogicException::class],
        ];
    }

    #[DataProvider('invalidLockedIds')]
    public function testInvalidLockedId(mixed $id): void {

        $f = $this->createFixture(['lockedId' => $id]);

        $this->expectFailure($f, DomainException::class);
        $this->assertRolledBack($f);
    }

    public static function invalidLockedIds(): array {
        return [[false], [null], [8], ['x'], [7.0]];
    }

    public function testStringLockedId(): void {

        $f = $this->createFixture(['lockedId' => '7']);

        self::assertSame(42, $f['service']->link(7));
    }

    #[DataProvider('invalidApplicationStates')]
    public function testInvalidApplicationState(callable $modify): void {

        $f = $this->createFixture(['modifyApplication' => $modify]);

        $this->expectFailure($f, DomainException::class);
        $this->assertRolledBack($f);
        self::assertNotContains('identity', $f['world']->log);
    }

    public static function invalidApplicationStates(): array {

        $set = static fn (string $field, mixed $value) =>
            static function ($a) use ($field, $value) {
                $a->{'set' . $field}($value);
            };

        return [
            'step assignment' => [$set('IntegrationStep', 'assignment_created')],
            'step pending' => [$set('IntegrationStep', 'account_pending')],
            'step null' => [$set('IntegrationStep', null)],
            'step unknown' => [$set('IntegrationStep', 'completed')],
            'no nc user id' => [$set('NcUserId', null)],
            'other nc user id' => [$set('NcUserId', 'peter')],
            'member missing' => [$set('MemberId', null)],
            'member invalid' => [$set('MemberId', 0)],
            'assignment missing' => [$set('AssignmentId', null)],
            'status failed' => [$set('Status', 'failed')],
            'processing error' => [$set('ProcessingError', 'x')],
            'completed' => [$set('CompletedAt', 1)],
            'planned uid changed' => [$set('PlannedNcUserId', 'peter')],
        ];
    }

    #[DataProvider('invalidPlans')]
    public function testInvalidPlan(array $changes): void {

        $f = $this->createFixture(['planChanges' => $changes]);

        $this->expectFailure($f, DomainException::class);
        $this->assertRolledBack($f);
    }

    public static function invalidPlans(): array {
        return [
            [['approvals' => ['board1']]],
            [['rejections' => ['board3']]],
            [['planVersion' => 2]],
            [['automaticAdmissionEnabled' => false]],
        ];
    }

    public function testIdentityFailureStopsBeforeLink(): void {

        $f = $this->createFixture([
            'identityFails' => new DomainException('Konto ungültig'),
        ]);

        $this->expectFailure($f, DomainException::class, 'Konto ungültig');
        $this->assertRolledBack($f);
    }

    #[DataProvider('invalidMembers')]
    public function testInvalidMemberBeforeLink(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture([
            'modifyMember' => static function ($m) use ($field, $value) {
                $m->{'set' . $field}($value);
            },
        ]);

        $this->expectFailure($f, DomainException::class, 'manuelle Prüfung');
        $this->assertRolledBack($f);
    }

    public static function invalidMembers(): array {
        return [
            ['Id', 43],
            ['MemberType', 'organisation'],
            ['MemberNumber', '1900-0001'],
            ['JoinedAt', '1900-01-01'],
            ['Email', 'other@example.org'],
            ['NcUserId', 'peter.meier'],
            ['NcUserId', 'someone'],
            ['LeftAt', '2026-12-31'],
            ['RedactedAt', '2026-12-31 12:00:00'],
        ];
    }

    public function testAccountLinkedToOtherMember(): void {

        $other = new Member();
        $other->setId(99);
        $other->setNcUserId('peter.meier');

        $f = $this->createFixture(['otherMembers' => [$other]]);

        $this->expectFailure($f, DomainException::class, 'anderen Mitglied');
        $this->assertRolledBack($f);
    }

    public function testNativeLinkFailure(): void {

        $f = $this->createFixture([
            'linkFails' => new InvalidArgumentException('already linked'),
        ]);

        $this->expectFailure($f, InvalidArgumentException::class);
        $this->assertRolledBack($f, true);
    }

    public function testNativeLinkWithUnexpectedResult(): void {

        $f = $this->createFixture(['linkResultUid' => 'someone']);

        $this->expectFailure($f, DomainException::class);
        $this->assertRolledBack($f, true);
    }

    public function testUpdateFailureRollsBackLink(): void {

        $f = $this->createFixture(['updateFails' => true]);

        $this->expectFailure($f, RuntimeException::class);
        $this->assertRolledBack($f, true);
        self::assertSame('account_ready', $f['world']->stored->getIntegrationStep());
    }

    public function testVoteLookupFailure(): void {

        $f = $this->createFixture(['votesFail' => true]);

        $this->expectFailure($f, RuntimeException::class);
        $this->assertRolledBack($f);
    }

    public function testConfigurationPlanFailure(): void {

        $f = $this->createFixture([
            'configurationFails' => new DomainException('Ungültiger Beitragsplan.'),
        ]);

        $this->expectFailure($f, DomainException::class, 'Beitragsplan');
        $this->assertRolledBack($f);
    }

    public function testMalformedPlan(): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setAdmissionPlan('{invalid');
            },
        ]);

        $this->expectFailure($f, \JsonException::class);
        $this->assertRolledBack($f);
    }
}
