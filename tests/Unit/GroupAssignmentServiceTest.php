<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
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
use OCA\Vereinsaufnahme\Service\GroupAssignmentService;
use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GroupAssignmentServiceTest extends TestCase {

    private function createFixture(array $options = []): array {

        $world = (object)[
            'log' => [],
            'updates' => [],
            'addCalls' => [],
            'inGroup' => $options['alreadyInGroup'] ?? false,
            'stored' => null,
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
        $a->setIntegrationStep($options['step'] ?? 'member_linked');
        $a->setMemberId(42);
        $a->setAssignmentId(81);
        $a->setNcUserId('peter.meier');
        $a->setJoinedAt($joinedAt);
        $a->setMemberNumber($number);
        $a->setAccountAction($action);
        $a->setPlannedNcUserId('peter.meier');
        $a->setEligibleVoters(json_encode(['board1', 'board2', 'board3']));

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
            'nextcloudGroup' => 'Gesangstalente',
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
        $member->setNcUserId(
            array_key_exists('memberUid', $options)
                ? $options['memberUid']
                : 'peter.meier'
        );

        $db = $this->createStub(IDBConnection::class);
        $result = $this->createStub(IResult::class);
        $config = $this->createStub(IConfig::class);
        $applications = $this->createStub(ApplicationMapper::class);
        $voteMapper = $this->createStub(VoteMapper::class);
        $members = $this->createStub(MemberService::class);
        $accounts = $this->createStub(AccountProvisioningService::class);
        $configuration = $this->createStub(
            AdmissionConfigurationValidator::class
        );
        $mapping = $this->createStub(GroupMappingService::class);
        $groupManager = $this->createStub(IGroupManager::class);
        $group = $this->createStub(IGroup::class);
        $user = $this->createStub(IUser::class);

        $user->method('getUID')->willReturn('peter.meier');

        $config->method('getAppValue')
            ->willReturn($options['enabled'] ?? 'yes');

        $db->method('inTransaction')
            ->willReturn($options['inTransaction'] ?? false);

        foreach (['beginTransaction', 'commit', 'rollBack'] as $method) {
            $db->method($method)->willReturnCallback(
                static function () use ($world, $method): void {
                    $world->log[] = $method;
                }
            );
        }

        $db->method('executeQuery')->willReturn($result);

        $result->method('fetchOne')->willReturn(
            array_key_exists('lockedId', $options)
                ? $options['lockedId']
                : 7
        );

        $applications->method('find')->willReturnCallback(
            static fn () => clone $world->stored
        );

        $applications->method('update')->willReturnCallback(
            static function (Application $app) use ($world, $options) {
                if ($options['updateFails'] ?? false) {
                    throw new RuntimeException('Update failed');
                }

                $world->updates[] = $app->getIntegrationStep();
                $world->log[] = 'update:' . $app->getIntegrationStep();
                $world->stored = clone $app;

                return $app;
            }
        );

        $voteMapper->method('findByApplication')->willReturn($votes);

        $members->method('find')->willReturnCallback(
            static fn () => clone $member
        );

        $accounts->method('validateAccountIdentity')->willReturnCallback(
            static function () use ($world, $options, $user) {
                $world->log[] = 'identity';

                if (isset($options['identityFails'])) {
                    throw $options['identityFails'];
                }

                return $user;
            }
        );

        if (isset($options['configurationFails'])) {
            $configuration->method('validatePlan')
                ->willThrowException($options['configurationFails']);
        }

        $mapping->method('assertUsableGroup')->willReturnCallback(
            static function (string $gid) use ($world, $options): void {
                $world->log[] = 'usable:' . $gid;

                if ($options['groupNotUsable'] ?? false) {
                    throw new RuntimeException('not usable');
                }
            }
        );

        $groupManager->method('get')->willReturnCallback(
            static function (string $gid) use ($group, $options) {
                if ($options['groupMissing'] ?? false) {
                    return null;
                }

                return $group;
            }
        );

        $group->method('getGID')
            ->willReturn($options['groupGid'] ?? 'Gesangstalente');

        $group->method('canAddUser')
            ->willReturn($options['canAddUser'] ?? true);

        $group->method('inGroup')->willReturnCallback(
            static fn (IUser $u) =>
                $u->getUID() === 'peter.meier' && $world->inGroup
        );

        $group->method('addUser')->willReturnCallback(
            static function (IUser $u) use ($world, $options): void {
                $world->addCalls[] = $u->getUID();
                $world->log[] = 'addUser';

                if (isset($options['addFails'])) {
                    throw $options['addFails'];
                }

                if (!($options['addSilentlyIgnored'] ?? false)) {
                    $world->inGroup = true;
                }
            }
        );

        return [
            'service' => new GroupAssignmentService(
                $db,
                $config,
                $applications,
                new AdmissionCheckpointGuard(
                    $db,
                    $applications,
                    new AdmissionStateValidator(),
                    new AdmissionDecisionValidator($voteMapper),
                    $configuration,
                    $accounts,
                    $members,
                    new AdmissionMemberValidator()
                ),
                $mapping,
                $groupManager
            ),
            'world' => $world,
        ];
    }

    private function expectFailure(
        array $f,
        string $exception,
        ?string $message = null
    ): void {
        try {
            $f['service']->assign(7);
            self::fail('Expected ' . $exception);
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);

            if ($message !== null) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        self::assertSame([], $f['world']->updates);
        self::assertNotContains('commit', $f['world']->log);
    }

    #[DataProvider('accountActions')]
    public function testAssignGroup(string $action): void {

        $f = $this->createFixture(['accountAction' => $action]);

        self::assertSame('Gesangstalente', $f['service']->assign(7));

        self::assertSame(['peter.meier'], $f['world']->addCalls);
        self::assertTrue($f['world']->inGroup);
        self::assertSame(
            ['beginTransaction', 'identity', 'usable:Gesangstalente',
                'addUser', 'update:group_assigned', 'commit'],
            $f['world']->log
        );

        $stored = $f['world']->stored;
        self::assertSame(Application::STATUS_PROCESSING, $stored->getStatus());
        self::assertNull($stored->getCompletedAt());
    }

    public static function accountActions(): array {
        return [['create_new'], ['link_existing']];
    }

    public function testAlreadyInGroupOnlyPersistsCheckpoint(): void {

        $f = $this->createFixture(['alreadyInGroup' => true]);

        self::assertSame('Gesangstalente', $f['service']->assign(7));

        self::assertSame([], $f['world']->addCalls);
        self::assertSame(['group_assigned'], $f['world']->updates);
    }

    public function testRepeatedAssignmentIsIdempotent(): void {

        $f = $this->createFixture();

        $f['service']->assign(7);
        self::assertSame('Gesangstalente', $f['service']->assign(7));

        self::assertCount(1, $f['world']->addCalls);
        self::assertCount(1, $f['world']->updates);
        self::assertNotContains('rollBack', $f['world']->log);
    }

    public function testRetryAfterFailedCheckpointDoesNotAddTwice(): void {

        $f = $this->createFixture(['updateFails' => true]);

        $this->expectFailure($f, RuntimeException::class);

        // The simulated group keeps the membership (the real database
        // backend would roll it back; both ways a retry is safe).
        self::assertCount(1, $f['world']->addCalls);
        self::assertContains('rollBack', $f['world']->log);
    }

    public function testAssignedStepDoesNotReAdd(): void {

        // Removed manually after admission: not undone automatically.
        $f = $this->createFixture([
            'step' => 'group_assigned',
            'groupNotUsable' => true,
        ]);

        self::assertSame('Gesangstalente', $f['service']->assign(7));

        self::assertSame([], $f['world']->addCalls);
        self::assertSame([], $f['world']->updates);
        self::assertNotContains('usable:Gesangstalente', $f['world']->log);
    }

    public function testGroupNoLongerSelectedStops(): void {

        $f = $this->createFixture(['groupNotUsable' => true]);

        $this->expectFailure($f, DomainException::class, 'nicht mehr ausgewählt');

        self::assertSame([], $f['world']->addCalls);
    }

    public function testMissingGroupStops(): void {

        $f = $this->createFixture(['groupMissing' => true]);

        $this->expectFailure($f, DomainException::class, 'nicht gefunden');
        self::assertSame([], $f['world']->addCalls);
    }

    public function testOtherGroupReturnedStops(): void {

        $f = $this->createFixture(['groupGid' => 'gesangstalente']);

        $this->expectFailure($f, DomainException::class, 'nicht gefunden');
        self::assertSame([], $f['world']->addCalls);
    }

    public function testReadOnlyGroupBackendStops(): void {

        $f = $this->createFixture(['canAddUser' => false]);

        $this->expectFailure($f, DomainException::class, 'keine Konten');
        self::assertSame([], $f['world']->addCalls);
    }

    public function testSilentlyIgnoredAddStops(): void {

        $f = $this->createFixture(['addSilentlyIgnored' => true]);

        $this->expectFailure($f, DomainException::class, 'nicht hinzugefügt');
        self::assertCount(1, $f['world']->addCalls);
    }

    public function testAddFailureRollsBack(): void {

        $f = $this->createFixture([
            'addFails' => new RuntimeException('backend down'),
        ]);

        $this->expectFailure($f, RuntimeException::class);
        self::assertContains('rollBack', $f['world']->log);
    }

    #[DataProvider('invalidPlanGroups')]
    public function testInvalidPlannedGroup(mixed $group): void {

        $f = $this->createFixture([
            'planChanges' => ['nextcloudGroup' => $group],
        ]);

        $this->expectFailure($f, DomainException::class, 'Integrationszustand');
        self::assertSame([], $f['world']->addCalls);
    }

    public static function invalidPlanGroups(): array {
        return [[null], [''], ['  '], [5], [['Gesangstalente']]];
    }

    #[DataProvider('invalidStates')]
    public function testInvalidState(callable $modify): void {

        $f = $this->createFixture(['modifyApplication' => $modify]);

        $this->expectFailure($f, DomainException::class);
        self::assertSame([], $f['world']->addCalls);
    }

    public static function invalidStates(): array {
        return [
            'account ready' => [static fn (Application $a) =>
                $a->setIntegrationStep('account_ready')],
            'unknown step' => [static fn (Application $a) =>
                $a->setIntegrationStep('x')],
            'no member' => [static fn (Application $a) => $a->setMemberId(null)],
            'no assignment' => [static fn (Application $a) =>
                $a->setAssignmentId(null)],
            'no account' => [static fn (Application $a) => $a->setNcUserId(null)],
            'other account' => [static fn (Application $a) =>
                $a->setNcUserId('someone')],
            'stopped' => [static fn (Application $a) =>
                $a->setProcessingError('x')],
            'completed' => [static fn (Application $a) =>
                $a->setStatus(Application::STATUS_COMPLETED)],
        ];
    }

    public function testMemberNotLinkedStops(): void {

        $f = $this->createFixture(['memberUid' => null]);

        $this->expectFailure($f, DomainException::class, 'manuelle Prüfung');
        self::assertSame([], $f['world']->addCalls);
    }

    public function testAccountIdentityFailureStops(): void {

        $f = $this->createFixture([
            'identityFails' => new DomainException('Konto passt nicht.'),
        ]);

        $this->expectFailure($f, DomainException::class, 'Konto passt nicht.');
        self::assertSame([], $f['world']->addCalls);
    }

    public function testConfigurationFailureStops(): void {

        $f = $this->createFixture([
            'configurationFails' => new DomainException('Ungültiger Beitragsplan.'),
        ]);

        $this->expectFailure($f, DomainException::class, 'Beitragsplan');
        self::assertSame([], $f['world']->addCalls);
    }

    public function testDecisionMismatchStops(): void {

        $f = $this->createFixture([
            'planChanges' => ['approvals' => ['board1', 'board3']],
        ]);

        $this->expectFailure($f, DomainException::class);
        self::assertSame([], $f['world']->addCalls);
    }

    #[DataProvider('rejectedCalls')]
    public function testRejectedCall(array $options, string $exception): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->assign(7);
            self::fail('Expected exception');
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertSame([], $f['world']->addCalls);
        self::assertNotContains('beginTransaction', $f['world']->log);
    }

    public static function rejectedCalls(): array {
        return [
            'disabled' => [['enabled' => 'no'], DomainException::class],
            'in transaction' => [['inTransaction' => true], LogicException::class],
        ];
    }

    public function testInvalidId(): void {

        $f = $this->createFixture();

        $this->expectException(DomainException::class);

        $f['service']->assign(0);
    }

    public function testApplicationNotFound(): void {

        $f = $this->createFixture(['lockedId' => false]);

        $this->expectFailure($f, DomainException::class, 'nicht gefunden');
        self::assertContains('rollBack', $f['world']->log);
    }
}
