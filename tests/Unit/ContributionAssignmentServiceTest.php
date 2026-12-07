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
use OCA\Vereinsaufnahme\Service\AdmissionConfigurationValidator;
use OCA\Vereinsaufnahme\Service\AdmissionStateValidator;
use OCA\Vereinsaufnahme\Service\AdmissionDecisionValidator;
use OCA\Vereinsaufnahme\Service\AdmissionMemberValidator;
use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsbuchhaltung\Db\Assignment;
use OCA\Vereinsbuchhaltung\Db\ContributionGroup;
use OCA\Vereinsbuchhaltung\Service\AssignmentService;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;
use OCA\Vereinsaufnahme\Service\ContributionAssignmentService;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\DB\IResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContributionAssignmentServiceTest extends TestCase {

    private function createFixture(
        array $options = [],
        array $mocks = []
    ): array {

        $types = [
            'db' => IDBConnection::class,
            'config' => IConfig::class,
            'applications' => ApplicationMapper::class,
            'votes' => VoteMapper::class,
            'members' => MemberService::class,
            'assignments' => AssignmentService::class,
            'groups' => ContributionGroupService::class,
            'mapping' => GroupMappingService::class,
            'time' => ITimeFactory::class,
            'result' => IResult::class,
        ];

        $f = [];

        foreach ($types as $key => $type) {
            $f[$key] = in_array($key, $mocks, true)
                ? $this->createMock($type)
                : $this->createStub($type);
        }

        $now = time();
        $membershipType = $options['membershipType'] ?? 'active';
        $groupId = $membershipType === 'passive' ? 2 : 1;
        $amount = $membershipType === 'passive' ? 500 : 2000;
        $interval = $membershipType === 'passive' ? 12 : 1;

        $joinedAt = (
            new \DateTimeImmutable('@' . ($now - 60))
        )->setTimezone(
            new \DateTimeZone('Europe/Berlin')
        )->format('Y-m-d');

        $number = substr($joinedAt, 0, 4) . '-0001';

        $action = $options['accountAction'] ?? 'create_new';

        $existingUid = $action === 'link_existing'
            ? 'peter.meier'
            : null;

        $a = new Application();

        $a->setId(7);
        $a->setStatus(Application::STATUS_PROCESSING);
        $a->setFirstName('Peter');
        $a->setLastName('Meier');
        $a->setEmail('peter@example.org');
        $a->setPhone('0123456789');
        $a->setStreet('Musterstrasse 12');
        $a->setPostalCode('69469');
        $a->setCity('Weinheim');
        $a->setCountry('DE');
        $a->setMembershipType($membershipType);
        $a->setCreatedAt($now - 300);
        $a->setVerifiedAt($now - 240);
        $a->setVotingStartedAt($now - 180);
        $a->setDecidedAt($now - 60);
        $a->setProcessingStartedAt($now - 30);
        $a->setProcessingAttempts(1);
        $a->setIntegrationStep('member_created');
        $a->setMemberId(42);
        $a->setJoinedAt($joinedAt);
        $a->setMemberNumber($number);
        $a->setAccountAction($action);
        $a->setPlannedNcUserId('peter.meier');

        $a->setEligibleVoters(
            json_encode(['board1', 'board2', 'board3'])
        );

        $contributionStart = (
            new \DateTimeImmutable($joinedAt)
        )->modify('first day of next month')->format('Y-m-d');

        $plan = array_replace([
            'planVersion' => 1,
            'applicationId' => 7,
            'status' => 'approved',
            'automaticAdmissionEnabled' => true,
            'joinedAt' => $joinedAt,
            'plannedAt' => $now - 30,
            'membershipType' => $membershipType,
            'accountAction' => $action,
            'plannedNcUserId' => 'peter.meier',
            'existingNcUserId' => $existingUid,
            'approvals' => ['board1', 'board2'],
            'rejections' => [],
            'country' => 'DE',
            'contributionGroupId' => $groupId,
            'monthlyAmountCents' => $amount,
            'intervalMonths' => $interval,
            'contributionStart' => $contributionStart,
            'nextcloudGroup' => 'Gesangstalente',
        ], $options['planChanges'] ?? []);

        $a->setAdmissionPlan(
            json_encode($plan, JSON_THROW_ON_ERROR)
        );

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

        if (isset($options['modifyApplication'])) {
            $options['modifyApplication']($a);
        }

        if (isset($options['modifyMember'])) {
            $options['modifyMember']($member);
        }

        $f['config']->method('getAppValue')
            ->willReturnCallback(
                static function ($app, $key, $default = '')
                    use ($options) {
                    return match ($key) {
                        'automatic_admission_enabled' =>
                            $options['enabled'] ?? 'yes',
                        'contribution_group_active' =>
                            $options['activeGroup'] ?? '1',
                        'contribution_group_passive' =>
                            $options['passiveGroup'] ?? '2',
                        default => $default,
                    };
                }
            );

        $f['db']->method('inTransaction')
            ->willReturn($options['inTransaction'] ?? false);

        $f['db']->method('executeQuery')
            ->willReturn($f['result']);

        $f['result']->method('fetchOne')
            ->willReturn(
                array_key_exists('lockedId', $options)
                    ? $options['lockedId']
                    : 7
            );

        $f['applications']->method('find')
            ->willReturn($a);

        $f['votes']->method('findByApplication')
            ->willReturn($options['votes'] ?? $votes);

        $f['members']->method('find')
            ->willReturn($member);

        $f['application'] = $a;
        $f['member'] = $member;
        $f['number'] = $number;
        $f['joinedAt'] = $joinedAt;


        $group = new ContributionGroup();
        $group->setId($groupId);
        $group->setName('Aktives Mitglied');
        $group->setIsActive(true);
        $group->setMinMonthlyAmountCents($amount);
        $group->setAllowedIntervalsArray([1, 12]);

        $assignment = new Assignment();
        $assignment->setId(81);
        $assignment->setMemberId(42);
        $assignment->setGroupId($groupId);
        $assignment->setIntervalMonths($interval);
        $assignment->setMonthlyAmountCents($amount);
        $assignment->setPaymentMethod('direct_debit');
        $assignment->setValidFrom($contributionStart);

        if (isset($options['modifyGroup'])) {
            $options['modifyGroup']($group);
        }

        if (isset($options['modifyAssignment'])) {
            $options['modifyAssignment']($assignment);
        }

        $f['groups']->method('find')
            ->willReturn($group);

        $f['assignments']->method('find')
            ->willReturn($assignment);

        $f['assignments']->method('findByMember')
            ->willReturn($options['existingAssignments'] ?? []);

        if (!($options['assignmentFails'] ?? false)) {
            $f['assignments']->method('create')
                ->willReturn($assignment);
        }

        $f['assignment'] = $assignment;
        $f['group'] = $group;
        $f['contributionStart'] = $contributionStart;

        $clockNow = isset($options['nowFromStart'])
            ? (new \DateTimeImmutable($contributionStart))
                ->modify($options['nowFromStart'])
                ->format('Y-m-d H:i:s')
            : null;

        $f['time']->method('getDateTime')
            ->willReturnCallback(
                static fn (
                    string $time = 'now',
                    ?\DateTimeZone $timezone = null
                ) => new \DateTime($clockNow ?? $time, $timezone)
            );

        $f['service'] = new ContributionAssignmentService(
            $f['db'],
            $f['config'],
            $f['applications'],
            new AdmissionStateValidator(),
            new AdmissionDecisionValidator($f['votes']),
            $f['members'],
            new AdmissionConfigurationValidator(
                $f['config'],
                $f['groups'],
                $f['mapping'],
                $f['time']
            ),
            $f['assignments'],
            new AdmissionMemberValidator()
        );

        return $f;
    }

    private function expectRollback(array $f): void {

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::once())
            ->method('rollBack');
    }

    private function expectNoCreation(array $f): void {

        $f['assignments']->expects(self::never())
            ->method('create');

        $f['applications']->expects(self::never())
            ->method('update');
    }

    public function testSuccessfulCreation(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'assignments', 'groups']
        );

        $f['groups']->expects(self::once())
            ->method('find')
            ->with(1);

        $f['assignments']->expects(self::once())
            ->method('findByMember')
            ->with(42);

        $f['assignments']->expects(self::once())
            ->method('create')
            ->with(
                42,
                1,
                1,
                2000,
                'direct_debit',
                $f['contributionStart'],
                null,
                null,
                null,
                'system',
                null,
                'Automatische Vereinsaufnahme, Antrag #7'
            );

        $f['applications']->expects(self::once())
            ->method('update')
            ->willReturnCallback(
                function (Application $a) {

                    self::assertSame(81, $a->getAssignmentId());
                    self::assertSame(42, $a->getMemberId());

                    self::assertSame(
                        'assignment_created',
                        $a->getIntegrationStep()
                    );

                    self::assertSame(
                        Application::STATUS_PROCESSING,
                        $a->getStatus()
                    );

                    self::assertNull($a->getNcUserId());
                    self::assertNotNull($a->getUpdatedAt());

                    return $a;
                }
            );

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(81, $f['service']->create(7));
    }

    public function testRepeatedCreation(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setAssignmentId(81);
                    $a->setIntegrationStep('assignment_created');
                },
            ],
            ['db', 'applications', 'assignments', 'groups']
        );

        $this->expectNoCreation($f);

        $f['assignments']->expects(self::once())
            ->method('find')
            ->with(81);

        $f['groups']->expects(self::never())
            ->method('find');

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(81, $f['service']->create(7));
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequest(
        array $options,
        int $id,
        string $exception
    ): void {

        $f = $this->createFixture(
            $options,
            ['db', 'applications', 'assignments']
        );

        $this->expectNoCreation($f);

        $f['db']->expects(self::never())
            ->method('beginTransaction');

        $this->expectException($exception);

        $f['service']->create($id);
    }

    public static function invalidRequests(): array {
        return [
            [['enabled' => 'no'], 7, DomainException::class],
            [[], 0, DomainException::class],
            [[], -1, DomainException::class],
            [
                ['inTransaction' => true],
                7,
                LogicException::class,
            ],
        ];
    }

    #[DataProvider('invalidApplicationFields')]
    public function testInvalidApplicationField(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyApplication' =>
                    static function ($a) use ($field, $value) {
                        $a->{'set' . $field}($value);
                    },
            ],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function invalidApplicationFields(): array {
        return [
            ['Id', 8],
            ['Status', 'approved'],
            ['Status', 'failed'],
            ['Status', 'completed'],
            ['MemberId', null],
            ['MemberId', 0],
            ['MemberId', -1],
            ['MemberNumber', null],
            ['MemberNumber', 'invalid'],
            ['AssignmentId', 81],
            ['IntegrationStep', 'validated'],
            ['IntegrationStep', 'number_reserved'],
            ['IntegrationStep', 'assignment_created'],
            ['IntegrationStep', 'unknown'],
            ['NcUserId', 'peter.meier'],
            ['ProcessingError', 'error'],
            ['ProcessingAttempts', 0],
            ['CompletedAt', 123],
        ];
    }

    #[DataProvider('invalidPlanFields')]
    public function testInvalidPlanField(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            ['planChanges' => [$field => $value]],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function invalidPlanFields(): array {
        return [
            ['planVersion', 2],
            ['applicationId', 8],
            ['approvals', []],
            ['approvals', ['board1', 'outsider']],
            ['rejections', ['board3']],
            ['contributionGroupId', null],
            ['contributionGroupId', 0],
            ['contributionGroupId', -1],
            ['contributionGroupId', '1'],
            ['monthlyAmountCents', null],
            ['monthlyAmountCents', -1],
            ['monthlyAmountCents', '2000'],
            ['monthlyAmountCents', 2000.5],
            ['intervalMonths', null],
            ['intervalMonths', 0],
            ['intervalMonths', 5],
            ['intervalMonths', '1'],
            ['contributionStart', null],
            ['contributionStart', '1900-01-01'],
            ['contributionStart', '9999-12-01'],
        ];
    }

    #[DataProvider('invalidMemberFields')]
    public function testInvalidMember(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyMember' =>
                    static function ($m) use ($field, $value) {
                        $m->{'set' . $field}($value);
                    },
            ],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function invalidMemberFields(): array {
        return [
            ['Id', 43],
            ['MemberType', 'organisation'],
            ['MemberNumber', null],
            ['MemberNumber', '1900-0001'],
            ['JoinedAt', '1900-01-01'],
            ['Email', 'other@example.org'],
            ['NcUserId', 'another.user'],
            ['LeftAt', '2026-12-03'],
            ['RedactedAt', '2026-12-03 12:00:00'],
        ];
    }

    #[DataProvider('invalidGroupFields')]
    public function testInvalidGroup(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyGroup' =>
                    static function ($g) use ($field, $value) {
                        $g->{'set' . $field}($value);
                    },
            ],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function invalidGroupFields(): array {
        return [
            ['Id', 2],
            ['IsActive', false],
            ['MinMonthlyAmountCents', 2001],
            ['AllowedIntervalsArray', [12]],
        ];
    }

    public function testExistingAssignments(): void {

        $f = $this->createFixture(
            ['existingAssignments' => [new Assignment()]],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    #[DataProvider('invalidAssignmentFields')]
    public function testInvalidCreatedAssignment(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyAssignment' =>
                    static function ($a) use ($field, $value) {
                        $a->{'set' . $field}($value);
                    },
            ],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);

        $f['assignments']->expects(self::once())
            ->method('create');

        $f['applications']->expects(self::never())
            ->method('update');

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function invalidAssignmentFields(): array {
        return [
            ['Id', null],
            ['Id', 0],
            ['Id', -1],
            ['MemberId', 43],
            ['GroupId', 2],
            ['IntervalMonths', 12],
            ['MonthlyAmountCents', 2001],
            ['PaymentMethod', 'ueberweisung'],
            ['ValidFrom', '1900-01-01'],
            ['ValidTo', '2099-12-31'],
            ['MinMonthlyAmountOverrideCents', 1000],
            ['OverrideReason', 'Test'],
        ];
    }

    #[DataProvider('invalidAssignmentFields')]
    public function testInvalidExistingAssignment(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setAssignmentId(81);
                    $a->setIntegrationStep('assignment_created');
                },
                'modifyAssignment' =>
                    static function ($a) use ($field, $value) {
                        $a->{'set' . $field}($value);
                    },
            ],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public function testAssignmentCreationFailure(): void {

        $f = $this->createFixture(
            ['assignmentFails' => true],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);

        $f['assignments']->expects(self::once())
            ->method('create')
            ->willThrowException(
                new RuntimeException('Assignment failed')
            );

        $f['applications']->expects(self::never())
            ->method('update');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Assignment failed');

        $f['service']->create(7);
    }

    public function testApplicationUpdateFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);

        $f['assignments']->expects(self::once())
            ->method('create');

        $f['applications']->expects(self::once())
            ->method('update')
            ->willThrowException(
                new RuntimeException('Update failed')
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Update failed');

        $f['service']->create(7);
    }

    public function testPassiveMembership(): void {

        $f = $this->createFixture(
            ['membershipType' => 'passive'],
            ['db', 'applications', 'assignments', 'groups']
        );

        $f['groups']->expects(self::once())
            ->method('find')
            ->with(2);

        $f['assignments']->expects(self::once())
            ->method('create')
            ->with(
                42,
                2,
                12,
                500,
                'direct_debit',
                $f['contributionStart'],
                null,
                null,
                null,
                'system',
                null,
                'Automatische Vereinsaufnahme, Antrag #7'
            );

        $f['applications']->expects(self::once())
            ->method('update');

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(81, $f['service']->create(7));
    }

    #[DataProvider('changedGroupConfigurations')]
    public function testChangedGroupConfiguration(
        array $options
    ): void {

        $f = $this->createFixture(
            $options,
            ['db', 'applications', 'assignments', 'groups']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['groups']->expects(self::never())
            ->method('find');

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function changedGroupConfigurations(): array {
        return [
            [['activeGroup' => '2']],
            [['activeGroup' => '']],
            [['activeGroup' => '0']],
            [['activeGroup' => 'invalid']],
            [['activeGroup' => '01']],
            [
                [
                    'membershipType' => 'passive',
                    'passiveGroup' => '1',
                ],
            ],
            [
                [
                    'membershipType' => 'passive',
                    'passiveGroup' => '',
                ],
            ],
        ];
    }

    public function testChangedGroupAfterCreation(): void {

        $f = $this->createFixture(
            [
                'activeGroup' => '2',
                'modifyApplication' => static function ($a) {
                    $a->setAssignmentId(81);
                    $a->setIntegrationStep('assignment_created');
                },
            ],
            ['db', 'applications', 'assignments', 'groups']
        );

        $this->expectNoCreation($f);

        $f['groups']->expects(self::never())
            ->method('find');

        $f['db']->expects(self::once())
            ->method('commit');

        self::assertSame(81, $f['service']->create(7));
    }

    public function testContributionStartRejectedByAccounting(): void {

        $f = $this->createFixture(
            ['assignmentFails' => true],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);

        $f['assignments']->expects(self::once())
            ->method('create')
            ->with(
                42,
                1,
                1,
                2000,
                'direct_debit',
                $f['contributionStart'],
                null,
                null,
                null,
                'system',
                null,
                'Automatische Vereinsaufnahme, Antrag #7'
            )
            ->willThrowException(
                new \InvalidArgumentException(
                    'Der Beginn einer Zuweisung darf nicht '
                    . 'in der Vergangenheit liegen.'
                )
            );

        $f['applications']->expects(self::never())
            ->method('update');

        $this->expectException(\InvalidArgumentException::class);

        $f['service']->create(7);
    }

    public function testApplicationLockFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->willThrowException(
                new RuntimeException('Lock failed')
            );

        $this->expectException(RuntimeException::class);

        $f['service']->create(7);
    }

    public function testGroupLookupFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'assignments', 'groups']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['groups']->expects(self::once())
            ->method('find')
            ->willThrowException(
                new RuntimeException('Group lookup failed')
            );

        $this->expectException(RuntimeException::class);

        $f['service']->create(7);
    }

    public function testMemberLookupFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'assignments', 'members']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['members']->expects(self::once())
            ->method('find')
            ->willThrowException(
                new RuntimeException('Member lookup failed')
            );

        $this->expectException(RuntimeException::class);

        $f['service']->create(7);
    }

    public function testAssignmentLookupFailure(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setAssignmentId(81);
                    $a->setIntegrationStep('assignment_created');
                },
            ],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['assignments']->expects(self::once())
            ->method('find')
            ->willThrowException(
                new RuntimeException('Assignment lookup failed')
            );

        $this->expectException(RuntimeException::class);

        $f['service']->create(7);
    }

    public function testContributionStartInPastBlocksCreation(): void {

        $f = $this->createFixture(
            ['nowFromStart' => '+1 day 12:00'],
            ['db', 'applications', 'assignments', 'groups']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['groups']->expects(self::never())
            ->method('find');

        $f['assignments']->expects(self::never())
            ->method('findByMember');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Vergangenheit');

        $f['service']->create(7);
    }

    public function testContributionStartOnSameDayIsAccepted(): void {

        $f = $this->createFixture(
            ['nowFromStart' => '00:30'],
            ['db', 'applications', 'assignments']
        );

        $f['assignments']->expects(self::once())
            ->method('create');

        $f['applications']->expects(self::once())
            ->method('update');

        $f['db']->expects(self::once())
            ->method('commit');

        self::assertSame(81, $f['service']->create(7));
    }

    public function testRepeatedCreationAfterContributionStart(): void {

        $f = $this->createFixture(
            [
                'nowFromStart' => '+2 months 12:00',
                'modifyApplication' => static function ($a) {
                    $a->setAssignmentId(81);
                    $a->setIntegrationStep('assignment_created');
                },
            ],
            ['db', 'applications', 'assignments', 'time']
        );

        $this->expectNoCreation($f);

        $f['time']->expects(self::never())
            ->method('getDateTime');

        $f['db']->expects(self::once())
            ->method('commit');

        self::assertSame(81, $f['service']->create(7));
    }

    public function testUnusableNextcloudGroupBlocksCreation(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'assignments', 'mapping']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['mapping']->expects(self::once())
            ->method('assertUsableGroup')
            ->with('Gesangstalente')
            ->willThrowException(
                new RuntimeException('Group missing')
            );

        $this->expectException(RuntimeException::class);

        $f['service']->create(7);
    }

    public function testMissingNextcloudGroupInPlan(): void {

        $f = $this->createFixture(
            ['planChanges' => ['nextcloudGroup' => null]],
            ['db', 'applications', 'assignments']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public function testChangedGroupDefaultsUseFrozenPlan(): void {

        $f = $this->createFixture(
            [
                'modifyGroup' => static function ($g) {
                    $g->setDefaultMonthlyAmountCents(2500);
                    $g->setDefaultInterval(12);
                },
            ],
            ['db', 'assignments']
        );

        $f['assignments']->expects(self::once())
            ->method('create')
            ->with(
                42,
                1,
                1,
                2000,
                'direct_debit',
                $f['contributionStart'],
                null,
                null,
                null,
                'system',
                null,
                'Automatische Vereinsaufnahme, Antrag #7'
            );

        $f['db']->expects(self::once())
            ->method('commit');

        self::assertSame(81, $f['service']->create(7));
    }
}
