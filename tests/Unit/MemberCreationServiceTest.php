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
use OCA\Vereinsaufnahme\Service\CountryService;
use OCA\Vereinsaufnahme\Service\DuplicateCheckService;
use OCA\Vereinsaufnahme\Service\MemberCreationService;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\DB\IResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MemberCreationServiceTest extends TestCase {

    private function createFixture(
        array $options = [],
        array $mocks = []
    ): array {

        $types = [
            'db' => IDBConnection::class,
            'config' => IConfig::class,
            'applications' => ApplicationMapper::class,
            'votes' => VoteMapper::class,
            'duplicates' => DuplicateCheckService::class,
            'members' => MemberService::class,
            'configuration' => AdmissionConfigurationValidator::class,
            'result' => IResult::class,
        ];

        $f = [];

        foreach ($types as $key => $type) {
            $f[$key] = in_array($key, $mocks, true)
                ? $this->createMock($type)
                : $this->createStub($type);
        }

        $now = time();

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
        $a->setMembershipType('active');
        $a->setCreatedAt($now - 300);
        $a->setVerifiedAt($now - 240);
        $a->setVotingStartedAt($now - 180);
        $a->setDecidedAt($now - 60);
        $a->setProcessingStartedAt($now - 30);
        $a->setProcessingAttempts(1);
        $a->setIntegrationStep('number_reserved');
        $a->setJoinedAt($joinedAt);
        $a->setMemberNumber($number);
        $a->setAccountAction($action);
        $a->setPlannedNcUserId('peter.meier');

        $a->setEligibleVoters(
            json_encode(['board1', 'board2', 'board3'])
        );

        $plan = array_replace([
            'planVersion' => 1,
            'applicationId' => 7,
            'status' => 'approved',
            'automaticAdmissionEnabled' => true,
            'joinedAt' => $joinedAt,
            'plannedAt' => $now - 30,
            'membershipType' => 'active',
            'accountAction' => $action,
            'plannedNcUserId' => 'peter.meier',
            'existingNcUserId' => $existingUid,
            'approvals' => ['board1', 'board2'],
            'rejections' => [],
            'country' => 'DE',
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
            ->willReturn($options['enabled'] ?? 'yes');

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

        $f['duplicates']->method('check')
            ->willReturn(array_replace([
                'hasDuplicates' => false,
                'accountAction' => $action,
                'existingNcUserId' => $existingUid,
            ], $options['duplicateChanges'] ?? []));

        if (!($options['creationFails'] ?? false)) {
            $f['members']->method('create')
                ->willReturn($member);
        }

        $f['members']->method('find')
            ->willReturn($member);

        $f['application'] = $a;
        $f['member'] = $member;
        $f['number'] = $number;
        $f['joinedAt'] = $joinedAt;

        $f['service'] = new MemberCreationService(
            $f['db'],
            $f['config'],
            $f['applications'],
            new AdmissionStateValidator(),
            new AdmissionDecisionValidator($f['votes']),
            $f['duplicates'],
            $f['members'],
            new CountryService(),
            $f['configuration'],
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

        $f['members']->expects(self::never())
            ->method('create');

        $f['applications']->expects(self::never())
            ->method('update');
    }

    #[DataProvider('accountActions')]
    public function testSuccessfulCreation(
        string $action
    ): void {

        $f = $this->createFixture(
            ['accountAction' => $action],
            [
                'db', 'applications', 'members',
                'duplicates', 'result', 'votes',
            ]
        );

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->with(
                self::stringContains('FOR UPDATE'),
                [7]
            );

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['votes']->expects(self::once())
            ->method('findByApplication')
            ->with(7);

        $f['duplicates']->expects(self::once())
            ->method('check')
            ->with($f['application']);

        $f['members']->expects(self::once())
            ->method('create')
            ->with([
                'memberType' => 'person',
                'firstName' => 'Peter',
                'lastName' => 'Meier',
                'email' => 'peter@example.org',
                'phone' => '0123456789',
                'street' => 'Musterstrasse 12',
                'postalCode' => '69469',
                'city' => 'Weinheim',
                'country' => 'DE',
                'memberNumber' => $f['number'],
                'joinedAt' => $f['joinedAt'],
            ]);

        $f['members']->expects(self::never())
            ->method('find');

        $updated = false;

        $f['applications']->expects(self::once())
            ->method('update')
            ->willReturnCallback(
                function (Application $a) use (&$updated) {

                    self::assertSame(42, $a->getMemberId());

                    self::assertSame(
                        'member_created',
                        $a->getIntegrationStep()
                    );

                    self::assertSame(
                        Application::STATUS_PROCESSING,
                        $a->getStatus()
                    );

                    self::assertNull($a->getAssignmentId());
                    self::assertNull($a->getNcUserId());
                    self::assertNotNull($a->getUpdatedAt());

                    $updated = true;

                    return $a;
                }
            );

        $f['db']->expects(self::once())
            ->method('commit')
            ->willReturnCallback(
                function () use (&$updated): void {
                    self::assertTrue($updated);
                }
            );

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(42, $f['service']->create(7));
    }

    public static function accountActions(): array {
        return [
            ['create_new'],
            ['link_existing'],
        ];
    }

    public function testRepeatedCreation(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setMemberId(42);
                    $a->setIntegrationStep('member_created');
                },
            ],
            ['db', 'applications', 'members', 'duplicates']
        );

        $this->expectNoCreation($f);

        $f['duplicates']->expects(self::never())
            ->method('check');

        $f['members']->expects(self::once())
            ->method('find')
            ->with(42);

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(42, $f['service']->create(7));
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequest(
        array $options,
        int $id,
        string $exception
    ): void {

        $f = $this->createFixture(
            $options,
            ['db', 'applications', 'members']
        );

        $f['db']->expects(self::never())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('executeQuery');

        $this->expectNoCreation($f);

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

    #[DataProvider('invalidLockedIds')]
    public function testInvalidLockedId(mixed $id): void {

        $f = $this->createFixture(
            ['lockedId' => $id],
            ['db', 'applications', 'members', 'result']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['applications']->expects(self::never())
            ->method('find');

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function invalidLockedIds(): array {
        return [
            [false],
            [null],
            [8],
            ['8'],
            [true],
            [7.0],
            ['07'],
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
            ['db', 'applications', 'members', 'duplicates']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['duplicates']->expects(self::never())
            ->method('check');

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function invalidApplicationFields(): array {
        return [
            ['Id', 8],
            ['Status', 'approved'],
            ['Status', 'rejected'],
            ['Status', 'failed'],
            ['Status', 'completed'],
            ['MemberNumber', null],
            ['MemberNumber', 'invalid'],
            ['MemberId', 42],
            ['AssignmentId', 12],
            ['NcUserId', 'peter.meier'],
            ['IntegrationStep', 'validated'],
            ['IntegrationStep', 'member_created'],
            ['IntegrationStep', 'unknown'],
            ['ProcessingError', 'error'],
            ['ProcessingAttempts', 0],
            ['ProcessingStartedAt', null],
            ['CompletedAt', 123],
            ['VerifiedAt', null],
            ['DecidedAt', null],
            ['Country', 'FR'],
        ];
    }

    #[DataProvider('invalidPlanFields')]
    public function testInvalidPlanField(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            ['planChanges' => [$field => $value]],
            ['db', 'applications', 'members']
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
            ['automaticAdmissionEnabled', false],
            ['status', 'rejected'],
            ['approvals', []],
            ['approvals', ['board1']],
            ['approvals', ['board1', 'outsider']],
            ['approvals', ['board2', 'board1']],
            ['rejections', ['board3']],
            ['country', 'FR'],
            ['existingNcUserId', 'another.user'],
            ['accountAction', 'link_existing'],
            ['plannedNcUserId', 'another.user'],
        ];
    }

    public function testMissingVotes(): void {

        $f = $this->createFixture(
            ['votes' => []],
            ['db', 'applications', 'members', 'duplicates']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['duplicates']->expects(self::never())
            ->method('check');

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    #[DataProvider('changedDuplicateResults')]
    public function testChangedDuplicateResult(
        string $action,
        array $changes
    ): void {

        $f = $this->createFixture(
            [
                'accountAction' => $action,
                'duplicateChanges' => $changes,
            ],
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function changedDuplicateResults(): array {
        return [
            ['create_new', ['hasDuplicates' => true]],
            ['create_new', ['hasDuplicates' => null]],
            ['create_new', ['accountAction' => 'blocked']],
            ['create_new', ['accountAction' => 'link_existing']],
            ['create_new', ['existingNcUserId' => 'other']],
            ['link_existing', ['hasDuplicates' => true]],
            ['link_existing', ['accountAction' => 'create_new']],
            ['link_existing', ['existingNcUserId' => 'other']],
            ['link_existing', ['existingNcUserId' => null]],
        ];
    }

    #[DataProvider('invalidMemberFields')]
    public function testInvalidCreatedMember(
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
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);

        $f['members']->expects(self::once())
            ->method('create');

        $f['applications']->expects(self::never())
            ->method('update');

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public static function invalidMemberFields(): array {
        return [
            ['Id', null],
            ['Id', 0],
            ['Id', -1],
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

    public function testRepeatedCreationWithWrongMember(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setMemberId(42);
                    $a->setIntegrationStep('member_created');
                },
                'modifyMember' => static function ($m) {
                    $m->setId(43);
                },
            ],
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public function testMemberCreationFailure(): void {

        $f = $this->createFixture(
            ['creationFails' => true],
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);

        $f['members']->expects(self::once())
            ->method('create')
            ->willThrowException(
                new RuntimeException('Creation failed')
            );

        $f['applications']->expects(self::never())
            ->method('update');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Creation failed');

        $f['service']->create(7);
    }

    public function testApplicationUpdateFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);

        $f['members']->expects(self::once())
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

    public function testApplicationLockFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['db']->expects(self::once())
            ->method('executeQuery')
            ->willThrowException(
                new RuntimeException('Lock failed')
            );

        $f['applications']->expects(self::never())
            ->method('find');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Lock failed');

        $f['service']->create(7);
    }

    public function testApplicationFetchFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'members', 'result']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['result']->expects(self::once())
            ->method('fetchOne')
            ->willThrowException(
                new RuntimeException('Fetch failed')
            );

        $f['result']->expects(self::once())
            ->method('closeCursor');

        $f['applications']->expects(self::never())
            ->method('find');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Fetch failed');

        $f['service']->create(7);
    }

    public function testApplicationLookupFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['applications']->expects(self::once())
            ->method('find')
            ->willThrowException(
                new RuntimeException('Lookup failed')
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Lookup failed');

        $f['service']->create(7);
    }

    public function testVoteLookupFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'members', 'votes']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['votes']->expects(self::once())
            ->method('findByApplication')
            ->willThrowException(
                new RuntimeException('Vote lookup failed')
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Vote lookup failed');

        $f['service']->create(7);
    }

    public function testDuplicateCheckFailure(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'members', 'duplicates']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['duplicates']->expects(self::once())
            ->method('check')
            ->willThrowException(
                new RuntimeException('Duplicate check failed')
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Duplicate check failed');

        $f['service']->create(7);
    }

    public function testExistingMemberLookupFailure(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setMemberId(42);
                    $a->setIntegrationStep('member_created');
                },
            ],
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['members']->expects(self::once())
            ->method('find')
            ->with(42)
            ->willThrowException(
                new RuntimeException('Member lookup failed')
            );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Member lookup failed');

        $f['service']->create(7);
    }

    #[DataProvider('invalidMemberFields')]
    public function testInvalidExistingMember(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setMemberId(42);
                    $a->setIntegrationStep('member_created');
                },
                'modifyMember' =>
                    static function ($m) use ($field, $value) {
                        $m->{'set' . $field}($value);
                    },
            ],
            ['db', 'applications', 'members', 'duplicates']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['members']->expects(self::once())
            ->method('find')
            ->with(42);

        $f['duplicates']->expects(self::never())
            ->method('check');

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public function testStringLockedId(): void {

        $f = $this->createFixture(
            ['lockedId' => '7'],
            ['db', 'members']
        );

        $f['members']->expects(self::once())
            ->method('create');

        $f['db']->expects(self::once())
            ->method('commit');

        $f['db']->expects(self::never())
            ->method('rollBack');

        self::assertSame(42, $f['service']->create(7));
    }

    public function testNormalizedMemberEmail(): void {

        $f = $this->createFixture([
            'modifyMember' => static function ($m) {
                $m->setEmail(' PETER@EXAMPLE.ORG ');
            },
        ]);

        self::assertSame(42, $f['service']->create(7));
    }

    public function testMalformedAdmissionPlan(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setAdmissionPlan('{invalid');
                },
            ],
            ['db', 'applications', 'members']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $this->expectException(\JsonException::class);

        $f['service']->create(7);
    }

    public function testConfigurationValidatedBeforeCreation(): void {

        $f = $this->createFixture(
            [],
            ['members', 'configuration']
        );

        $validated = false;

        $f['configuration']->expects(self::once())
            ->method('validateBeforeCreation')
            ->with(
                $f['application'],
                self::callback(
                    static fn (array $plan) =>
                        ($plan['applicationId'] ?? null) === 7
                )
            )
            ->willReturnCallback(
                static function () use (&$validated): void {
                    $validated = true;
                }
            );

        $f['members']->expects(self::once())
            ->method('create')
            ->willReturnCallback(
                function () use (&$validated, $f) {
                    self::assertTrue($validated);

                    return $f['member'];
                }
            );

        self::assertSame(42, $f['service']->create(7));
    }

    public function testConfigurationFailureBlocksCreation(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'members', 'configuration']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['configuration']->expects(self::once())
            ->method('validateBeforeCreation')
            ->willThrowException(
                new DomainException(
                    'Der Beitragsbeginn liegt in der Vergangenheit.'
                )
            );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Vergangenheit');

        $f['service']->create(7);
    }

    public function testConfigurationLookupFailureBlocksCreation(): void {

        $f = $this->createFixture(
            [],
            ['db', 'applications', 'members', 'configuration']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['configuration']->expects(self::once())
            ->method('validateBeforeCreation')
            ->willThrowException(
                new RuntimeException('Group lookup failed')
            );

        $this->expectException(RuntimeException::class);

        $f['service']->create(7);
    }

    public function testDuplicateFailureSkipsConfiguration(): void {

        $f = $this->createFixture(
            ['duplicateChanges' => ['hasDuplicates' => true]],
            ['db', 'applications', 'members', 'configuration']
        );

        $this->expectRollback($f);
        $this->expectNoCreation($f);

        $f['configuration']->expects(self::never())
            ->method('validateBeforeCreation');

        $this->expectException(DomainException::class);

        $f['service']->create(7);
    }

    public function testRepeatedCreationSkipsConfiguration(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' => static function ($a) {
                    $a->setMemberId(42);
                    $a->setIntegrationStep('member_created');
                },
            ],
            ['db', 'members', 'configuration']
        );

        $f['configuration']->expects(self::never())
            ->method('validateBeforeCreation');

        $f['members']->expects(self::never())
            ->method('create');

        $f['db']->expects(self::once())
            ->method('commit');

        self::assertSame(42, $f['service']->create(7));
    }
}
