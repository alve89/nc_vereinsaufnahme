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
use OCA\Vereinsaufnahme\Service\AdmissionDecisionValidator;
use OCA\Vereinsaufnahme\Service\AdmissionMemberValidator;
use OCA\Vereinsaufnahme\Service\AdmissionStateValidator;
use OCA\Vereinsbuchhaltung\Db\Member;
use OCA\Vereinsbuchhaltung\Service\MemberService;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use OCP\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FakeUserBackend implements UserInterface {

    public function __construct(
        private ?string $name,
        private bool $canCreate
    ) {
    }

    public function implementsActions($actions) {
        return $this->canCreate && (($actions & 1) === 1);
    }

    public function deleteUser($uid) {
        return false;
    }

    public function getUsers($search = '', $limit = null, $offset = null) {
        return [];
    }

    public function userExists($uid) {
        return false;
    }

    public function getDisplayName($uid) {
        return $uid;
    }

    public function getDisplayNames($search = '', $limit = null, $offset = null) {
        return [];
    }

    public function hasUserListings() {
        return false;
    }

    public function getBackendName() {
        return $this->name;
    }
}

final class AccountProvisioningServiceTest extends TestCase {

    private const PASSWORD_PARTS = [
        ISecureRandom::CHAR_UPPER => 'U',
        ISecureRandom::CHAR_LOWER => 'l',
        ISecureRandom::CHAR_DIGITS => '7',
        ISecureRandom::CHAR_SYMBOLS => '#',
    ];

    private static function account(
        string $uid,
        array $values = []
    ): object {
        return (object)array_replace([
            'uid' => $uid,
            'enabled' => true,
            'email' => '',
            'lastLogin' => 0,
            'backend' => 'Database',
            'displayName' => $uid,
            'marker' => null,
        ], $values);
    }

    private function createWorld(array $options): object {

        $world = (object)[
            'accounts' => [],
            'users' => [],
            'log' => [],
            'updates' => [],
            'passwords' => [],
            'createFails' => $options['createFails'] ?? null,
            'createReturnsFalse' => $options['createReturnsFalse'] ?? false,
            'newBackend' => $options['newBackend'] ?? 'Database',
            'updateFailsAt' => $options['updateFailsAt'] ?? null,
            'onDisplayName' => null,
            'backends' => $options['backends'] ?? [
                new FakeUserBackend('Database', true),
            ],
        ];

        foreach ($options['accounts'] ?? [] as $account) {
            $world->accounts[$account->uid] = $account;
        }

        return $world;
    }

    private function userFor(object $world, object $account): IUser {

        if (isset($world->users[$account->uid])) {
            return $world->users[$account->uid];
        }

        $user = $this->createStub(IUser::class);

        $user->method('getUID')->willReturn($account->uid);

        $user->method('isEnabled')->willReturnCallback(
            static fn () => $account->enabled
        );

        $user->method('setEnabled')->willReturnCallback(
            static function (bool $enabled = true) use ($account, $world) {
                $account->enabled = $enabled;
                $world->log[] = 'setEnabled:' . ($enabled ? '1' : '0');
            }
        );

        $user->method('getSystemEMailAddress')->willReturnCallback(
            static fn () => $account->email === '' ? null : $account->email
        );

        $user->method('setSystemEMailAddress')->willReturnCallback(
            static function (string $mail) use ($account, $world): void {
                $account->email = mb_strtolower(trim($mail));
                $world->log[] = 'setEmail';
            }
        );

        $user->method('getLastLogin')->willReturnCallback(
            static fn () => $account->lastLogin
        );

        $user->method('getBackendClassName')->willReturnCallback(
            static fn () => $account->backend
        );

        $user->method('getDisplayName')->willReturnCallback(
            static fn () => $account->displayName
        );

        $user->method('setDisplayName')->willReturnCallback(
            static function ($name) use ($account, $world) {
                $account->displayName = $name;
                $world->log[] = 'setDisplayName';

                // Hook to simulate concurrent changes right before
                // the final transaction.
                if ($world->onDisplayName !== null) {
                    ($world->onDisplayName)($account);
                }

                return true;
            }
        );

        $world->users[$account->uid] = $user;

        return $user;
    }

    private function createFixture(array $options = []): array {

        $world = $this->createWorld($options);

        $f = [
            'db' => $this->createStub(IDBConnection::class),
            'config' => $this->createStub(IConfig::class),
            'applications' => $this->createStub(ApplicationMapper::class),
            'votes' => $this->createStub(VoteMapper::class),
            'members' => $this->createStub(MemberService::class),
            'users' => $this->createStub(IUserManager::class),
            'random' => $this->createStub(ISecureRandom::class),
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
        $a->setIntegrationStep('assignment_created');
        $a->setMemberId(42);
        $a->setAssignmentId(81);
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
            'existingNcUserId' =>
                $action === 'link_existing' ? 'peter.meier' : null,
            'approvals' => ['board1', 'board2'],
            'rejections' => [],
        ], $options['planChanges'] ?? []);

        $a->setAdmissionPlan(json_encode($plan, JSON_THROW_ON_ERROR));

        if (isset($options['modifyApplication'])) {
            $options['modifyApplication']($a);
        }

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

        $f['config']->method('getUserValue')->willReturnCallback(
            static function ($uid, $app, $key, $default = '') use ($world) {
                if (
                    $app !== 'vereinsaufnahme' ||
                    $key !== 'application_id' ||
                    !isset($world->accounts[$uid]) ||
                    $world->accounts[$uid]->marker === null
                ) {
                    return $default;
                }

                return $world->accounts[$uid]->marker;
            }
        );

        $f['config']->method('setUserValue')->willReturnCallback(
            static function ($uid, $app, $key, $value) use ($world): void {
                self::assertSame('vereinsaufnahme', $app);
                self::assertSame('application_id', $key);
                $world->accounts[$uid]->marker = $value;
                $world->log[] = 'setMarker:' . $value;
            }
        );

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

        // Simulated database row: every find() returns a fresh copy,
        // only a successful update() changes the stored state.
        $world->stored = $a;

        $f['applications']->method('find')->willReturnCallback(
            static fn () => clone $world->stored
        );

        $f['applications']->method('update')->willReturnCallback(
            static function (Application $app) use ($world) {
                $index = count($world->updates) + 1;

                if ($world->updateFailsAt === $index) {
                    $world->updateFailsAt = null;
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

        $f['members']->method('find')->willReturn($member);
        $f['members']->method('findAll')->willReturn(
            array_merge([$member], $options['otherMembers'] ?? [])
        );

        $f['users']->method('getBackends')->willReturnCallback(
            static fn () => $world->backends
        );

        $f['users']->method('userExists')->willReturnCallback(
            static fn ($uid) => isset($world->accounts[$uid])
        );

        $f['users']->method('get')->willReturnCallback(
            fn ($uid) => isset($world->accounts[$uid])
                ? $this->userFor($world, $world->accounts[$uid])
                : null
        );

        $f['users']->method('getByEmail')->willReturnCallback(
            function ($email) use ($world) {
                $result = [];

                foreach ($world->accounts as $account) {
                    if (
                        $account->email !== '' &&
                        $account->email === mb_strtolower(trim($email))
                    ) {
                        $result[] = $this->userFor($world, $account);
                    }
                }

                return $result;
            }
        );

        $f['users']->method('createUser')->willReturnCallback(
            function ($uid, $password) use ($world) {
                $world->passwords[] = $password;
                $world->log[] = 'createUser';

                if ($world->createFails !== null) {
                    $exception = $world->createFails;
                    $world->createFails = null;
                    throw $exception;
                }

                if ($world->createReturnsFalse) {
                    return false;
                }

                $account = self::account(
                    $uid,
                    ['backend' => $world->newBackend]
                );

                $world->accounts[$uid] = $account;

                return $this->userFor($world, $account);
            }
        );

        $f['random']->method('generate')->willReturnCallback(
            static function (int $length, string $characters) {
                self::assertArrayHasKey(
                    $characters,
                    self::PASSWORD_PARTS
                );

                return str_repeat(
                    self::PASSWORD_PARTS[$characters],
                    $length
                );
            }
        );

        if (isset($options['configurationFails'])) {
            $f['configuration']->method('validatePlan')
                ->willThrowException($options['configurationFails']);
        }

        $f['application'] = $a;
        $f['member'] = $member;

        $f['service'] = new AccountProvisioningService(
            $f['db'],
            $f['config'],
            $f['applications'],
            new AdmissionStateValidator(),
            new AdmissionDecisionValidator($f['votes']),
            $f['configuration'],
            $f['members'],
            $f['users'],
            $f['random'],
            new AdmissionMemberValidator()
        );

        return $f;
    }

    private static function logCount(object $world, string $entry): int {
        return count(array_filter(
            $world->log,
            static fn ($e) => $e === $entry
        ));
    }

    private function assertNothingChanged(array $f, int $accounts = 0): void {
        $world = $f['world'];

        self::assertSame([], $world->updates);
        self::assertSame(0, self::logCount($world, 'createUser'));
        self::assertSame(0, self::logCount($world, 'commit'));
        self::assertSame(1, self::logCount($world, 'rollBack'));
        self::assertCount($accounts, $world->accounts);
    }

    private function expectFailure(
        array $f,
        string $exception,
        ?string $message = null
    ): void {
        try {
            $f['service']->provision(7);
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

    // ----- create_new -----

    public function testCreateNewAccount(): void {

        $f = $this->createFixture();
        $world = $f['world'];

        self::assertSame('peter.meier', $f['service']->provision(7));

        $account = $world->accounts['peter.meier'];

        self::assertFalse($account->enabled);
        self::assertSame('peter@example.org', $account->email);
        self::assertSame('Peter Meier', $account->displayName);
        self::assertSame('7', $account->marker);
        self::assertSame('Database', $account->backend);

        self::assertSame(
            [
                ['account_pending', null],
                ['account_ready', 'peter.meier'],
            ],
            $world->updates
        );

        self::assertSame('account_ready', $f['world']->stored->getIntegrationStep());
        self::assertSame('peter.meier', $f['world']->stored->getNcUserId());
        self::assertSame(Application::STATUS_PROCESSING, $f['world']->stored->getStatus());

        self::assertSame(
            [
                'beginTransaction', 'update:account_pending', 'commit',
                'createUser', 'setMarker:7', 'setEnabled:0',
                'setEmail', 'setDisplayName',
                'beginTransaction', 'update:account_ready', 'commit',
            ],
            $world->log
        );
    }

    public function testMarkerIsWrittenBeforeAnyOtherChange(): void {

        $f = $this->createFixture();
        $f['service']->provision(7);

        $log = $f['world']->log;

        self::assertSame(
            array_search('createUser', $log, true) + 1,
            array_search('setMarker:7', $log, true)
        );
    }

    public function testRandomPasswordIsStrongAndNotPersisted(): void {

        $f = $this->createFixture();
        $f['service']->provision(7);

        self::assertCount(1, $f['world']->passwords);

        $password = $f['world']->passwords[0];

        self::assertSame(48, strlen($password));
        self::assertMatchesRegularExpression('/[A-Z]/', $password);
        self::assertMatchesRegularExpression('/[a-z]/', $password);
        self::assertMatchesRegularExpression('/[0-9]/', $password);
        self::assertMatchesRegularExpression('/[^A-Za-z0-9]/', $password);

        $a = $f['world']->stored;

        foreach ([
            $a->getAdmissionPlan(),
            $a->getProcessingError(),
            $a->getNcUserId(),
            $a->getIntegrationStep(),
        ] as $value) {
            self::assertStringNotContainsString(
                $password,
                (string)$value
            );
        }
    }

    public function testNormalizedEmailAndTrimmedDisplayName(): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setEmail(' Peter@Example.ORG ');
                $a->setFirstName(' Peter ');
                $a->setLastName(' Meier ');
            },
            'modifyMember' => static function ($m) {
                $m->setEmail('PETER@example.org');
            },
        ]);

        $f['service']->provision(7);

        $account = $f['world']->accounts['peter.meier'];

        self::assertSame('peter@example.org', $account->email);
        self::assertSame('Peter Meier', $account->displayName);
    }

    public function testRepeatedProvisioningIsIdempotent(): void {

        $f = $this->createFixture();

        self::assertSame('peter.meier', $f['service']->provision(7));
        self::assertSame('peter.meier', $f['service']->provision(7));

        self::assertSame(1, self::logCount($f['world'], 'createUser'));
        self::assertCount(2, $f['world']->updates);
        self::assertSame(0, self::logCount($f['world'], 'rollBack'));
    }

    public function testReadyAccountRemainsValidAfterOwnPassword(): void {

        $f = $this->createFixture();
        $f['service']->provision(7);

        $account = $f['world']->accounts['peter.meier'];
        $account->enabled = true;
        $account->lastLogin = time();

        self::assertSame('peter.meier', $f['service']->provision(7));
        self::assertCount(2, $f['world']->updates);
    }

    // ----- retries after interruption -----

    public function testRetryAfterInterruptionBeforeCreation(): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setIntegrationStep('account_pending');
            },
        ]);

        self::assertSame('peter.meier', $f['service']->provision(7));

        self::assertSame(
            [['account_ready', 'peter.meier']],
            $f['world']->updates
        );
        self::assertSame(1, self::logCount($f['world'], 'createUser'));
    }

    #[DataProvider('interruptedAccounts')]
    public function testRetryAdoptsOwnInterruptedAccount(
        array $values
    ): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setIntegrationStep('account_pending');
            },
            'accounts' => [
                self::account('peter.meier', $values),
            ],
        ]);

        self::assertSame('peter.meier', $f['service']->provision(7));

        $account = $f['world']->accounts['peter.meier'];

        self::assertSame(0, self::logCount($f['world'], 'createUser'));
        self::assertFalse($account->enabled);
        self::assertSame('peter@example.org', $account->email);
        self::assertSame('Peter Meier', $account->displayName);
        self::assertSame(
            [['account_ready', 'peter.meier']],
            $f['world']->updates
        );
    }

    public static function interruptedAccounts(): array {
        return [
            'after marker' => [['marker' => '7']],
            'after disable' => [['marker' => '7', 'enabled' => false]],
            'after email' => [[
                'marker' => '7',
                'enabled' => false,
                'email' => 'peter@example.org',
            ]],
            'fully finalized' => [[
                'marker' => '7',
                'enabled' => false,
                'email' => 'peter@example.org',
                'displayName' => 'Peter Meier',
            ]],
        ];
    }

    #[DataProvider('foreignInterruptedAccounts')]
    public function testRetryRejectsUnprovenAccount(array $values): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setIntegrationStep('account_pending');
            },
            'accounts' => [
                self::account('peter.meier', $values),
            ],
        ]);

        $this->expectFailure($f, DomainException::class, 'manuelle Prüfung');

        $this->assertNothingChanged($f, 1);
        self::assertSame(
            [],
            array_values(array_filter(
                $f['world']->log,
                static fn ($e) => str_starts_with($e, 'set')
            ))
        );
    }

    public static function foreignInterruptedAccounts(): array {
        return [
            'no marker' => [[]],
            'other application' => [['marker' => '8']],
            'empty marker' => [['marker' => '']],
            'already logged in' => [['marker' => '7', 'lastLogin' => 1]],
            'other backend' => [['marker' => '7', 'backend' => 'LDAP']],
            'foreign email' => [[
                'marker' => '7',
                'email' => 'other@example.org',
            ]],
        ];
    }

    public function testRetryRejectsWhenAnotherAccountUsesEmail(): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setIntegrationStep('account_pending');
            },
            'accounts' => [
                self::account('peter.meier', ['marker' => '7']),
                self::account('peter', ['email' => 'peter@example.org']),
            ],
        ]);

        $this->expectFailure($f, DomainException::class, 'weiteres Konto');
        $this->assertNothingChanged($f, 2);
    }

    public function testRetryRejectsAccountLinkedToOtherMember(): void {

        $other = new Member();
        $other->setId(99);
        $other->setNcUserId('peter.meier');

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setIntegrationStep('account_pending');
            },
            'accounts' => [
                self::account('peter.meier', ['marker' => '7']),
            ],
            'otherMembers' => [$other],
        ]);

        $this->expectFailure($f, DomainException::class, 'verknüpft');
        $this->assertNothingChanged($f, 1);
    }

    public function testCreationFailureKeepsIntentAndRetrySucceeds(): void {

        $f = $this->createFixture([
            'createFails' => new InvalidArgumentException(
                'Password policy'
            ),
        ]);

        $this->expectFailure($f, InvalidArgumentException::class);

        self::assertSame(
            [['account_pending', null]],
            $f['world']->updates
        );
        self::assertSame([], $f['world']->accounts);
        self::assertSame('account_pending', $f['world']->stored->getIntegrationStep());

        self::assertSame('peter.meier', $f['service']->provision(7));
        self::assertSame(2, self::logCount($f['world'], 'createUser'));
        self::assertSame('7', $f['world']->accounts['peter.meier']->marker);
    }

    public function testCreationReturningFalse(): void {

        $f = $this->createFixture(['createReturnsFalse' => true]);

        $this->expectFailure($f, DomainException::class, 'nicht angelegt');

        self::assertSame(
            [['account_pending', null]],
            $f['world']->updates
        );
    }

    public function testConcurrentAccountCreationIsNotAdopted(): void {

        $f = $this->createFixture();

        // Another process takes the name right before our createUser().
        $f['world']->createFails = new InvalidArgumentException(
            'The Login is already being used'
        );

        $this->expectFailure($f, InvalidArgumentException::class);

        $f['world']->accounts['peter.meier'] = self::account(
            'peter.meier',
            ['email' => 'someone@example.org']
        );

        $this->expectFailure($f, DomainException::class, 'manuelle Prüfung');

        self::assertNull($f['world']->accounts['peter.meier']->marker);
        self::assertSame(
            [['account_pending', null]],
            $f['world']->updates
        );
    }

    public function testFinalUpdateFailureIsRecoverable(): void {

        $f = $this->createFixture(['updateFailsAt' => 2]);

        $this->expectFailure($f, RuntimeException::class);

        self::assertSame(
            [['account_pending', null]],
            $f['world']->updates
        );
        self::assertArrayHasKey('peter.meier', $f['world']->accounts);

        self::assertSame('peter.meier', $f['service']->provision(7));
        self::assertSame(1, self::logCount($f['world'], 'createUser'));
        self::assertSame(
            [
                ['account_pending', null],
                ['account_ready', 'peter.meier'],
            ],
            $f['world']->updates
        );
    }

    public function testIntentUpdateFailurePreventsCreation(): void {

        $f = $this->createFixture(['updateFailsAt' => 1]);

        $this->expectFailure($f, RuntimeException::class);

        $this->assertNothingChanged($f);
    }

    public function testAccountCreatedInOtherBackendStops(): void {

        $f = $this->createFixture(['newBackend' => 'LDAP']);

        $this->expectFailure($f, DomainException::class, 'Datenbank');

        self::assertSame(
            [['account_pending', null]],
            $f['world']->updates
        );

        // Marker is set, but the account is never adopted.
        $account = $f['world']->accounts['peter.meier'];
        self::assertSame('7', $account->marker);

        $this->expectFailure($f, DomainException::class, 'manuelle Prüfung');
        self::assertCount(1, $f['world']->updates);
    }

    #[DataProvider('concurrentChanges')]
    public function testConcurrentChangeBeforeCompletionStops(
        string $change,
        string $message
    ): void {

        $f = $this->createFixture();
        $world = $f['world'];

        $world->onDisplayName = static function ($account) use (
            $change,
            $world
        ): void {
            match ($change) {
                'login' => $account->lastLogin = 5,
                'enabled' => $account->enabled = true,
                'marker' => $account->marker = '8',
                'email' => $account->email = 'x@example.org',
                'step' => $world->stored->setIntegrationStep('account_ready'),
                'planned uid' => $world->stored->setPlannedNcUserId('peter'),
            };
        };

        $this->expectFailure($f, DomainException::class, $message);

        self::assertSame(
            [['account_pending', null]],
            $f['world']->updates
        );
        self::assertSame(1, self::logCount($f['world'], 'rollBack'));
    }

    public static function concurrentChanges(): array {
        return [
            ['login', 'manuelle Prüfung'],
            ['enabled', 'manuelle Prüfung'],
            ['marker', 'manuelle Prüfung'],
            ['email', 'manuelle Prüfung'],
            ['step', 'verändert'],
            ['planned uid', ''],
        ];
    }

    // ----- create_new preconditions -----

    public function testPlannedUsernameTakenMeanwhile(): void {

        $f = $this->createFixture([
            'accounts' => [self::account('peter.meier')],
        ]);

        $this->expectFailure($f, DomainException::class, 'vergeben');
        $this->assertNothingChanged($f, 1);
    }

    public function testEmailAccountAppearedMeanwhile(): void {

        $f = $this->createFixture([
            'accounts' => [
                self::account('pmeier', ['email' => 'peter@example.org']),
            ],
        ]);

        $this->expectFailure($f, DomainException::class, 'E-Mail-Adresse');
        $this->assertNothingChanged($f, 1);
    }

    #[DataProvider('foreignCreatingBackends')]
    public function testForeignCreatingBackendStops(array $backends): void {

        $f = $this->createFixture(['backends' => $backends]);

        $this->expectFailure($f, DomainException::class, 'Backend');
        $this->assertNothingChanged($f);
    }

    public static function foreignCreatingBackends(): array {
        return [
            'ldap first' => [[
                new FakeUserBackend('LDAP', true),
                new FakeUserBackend('Database', true),
            ]],
            'unnamed' => [[
                new FakeUserBackend('Database', true),
                new FakeUserBackend(null, true),
            ]],
        ];
    }

    public function testNonCreatingBackendIsIgnored(): void {

        $f = $this->createFixture([
            'backends' => [
                new FakeUserBackend('LDAP', false),
                new FakeUserBackend('Database', true),
            ],
        ]);

        self::assertSame('peter.meier', $f['service']->provision(7));
    }

    // ----- link_existing -----

    public function testLinkExistingAccount(): void {

        $existing = self::account('peter.meier', [
            'email' => 'peter@example.org',
            'lastLogin' => 12345,
            'displayName' => 'Peter M.',
        ]);

        $f = $this->createFixture([
            'accountAction' => 'link_existing',
            'accounts' => [$existing],
        ]);

        self::assertSame('peter.meier', $f['service']->provision(7));

        self::assertSame(
            [['account_ready', 'peter.meier']],
            $f['world']->updates
        );

        // Existing account stays untouched.
        self::assertTrue($existing->enabled);
        self::assertNull($existing->marker);
        self::assertSame('Peter M.', $existing->displayName);
        self::assertSame(0, self::logCount($f['world'], 'createUser'));
        self::assertSame(
            ['beginTransaction', 'update:account_ready', 'commit'],
            $f['world']->log
        );
    }

    public function testRepeatedLinkExisting(): void {

        $f = $this->createFixture([
            'accountAction' => 'link_existing',
            'accounts' => [
                self::account('peter.meier', ['email' => 'peter@example.org']),
            ],
        ]);

        $f['service']->provision(7);
        self::assertSame('peter.meier', $f['service']->provision(7));

        self::assertCount(1, $f['world']->updates);
    }

    #[DataProvider('invalidExistingAccounts')]
    public function testLinkExistingRejected(
        array $accounts,
        array $options = []
    ): void {

        $f = $this->createFixture(array_replace([
            'accountAction' => 'link_existing',
            'accounts' => $accounts,
        ], $options));

        $this->expectFailure($f, DomainException::class);
        $this->assertNothingChanged($f, count($accounts));
    }

    public static function invalidExistingAccounts(): array {

        $linked = new Member();
        $linked->setId(99);
        $linked->setNcUserId('peter.meier');

        return [
            'missing' => [[]],
            'other uid' => [[
                self::account('peter', ['email' => 'peter@example.org']),
            ]],
            'two accounts' => [[
                self::account('peter.meier', ['email' => 'peter@example.org']),
                self::account('peter', ['email' => 'peter@example.org']),
            ]],
            'disabled' => [[
                self::account('peter.meier', [
                    'email' => 'peter@example.org',
                    'enabled' => false,
                ]),
            ]],
            'linked to other member' => [
                [self::account('peter.meier', ['email' => 'peter@example.org'])],
                ['otherMembers' => [$linked]],
            ],
            'wrong step' => [
                [self::account('peter.meier', ['email' => 'peter@example.org'])],
                [
                    'modifyApplication' => static function ($a) {
                        $a->setIntegrationStep('account_pending');
                    },
                ],
            ],
        ];
    }

    #[DataProvider('invalidReadyStates')]
    public function testInvalidReadyState(
        array $options
    ): void {

        $f = $this->createFixture($options);

        $this->expectFailure($f, DomainException::class);

        self::assertSame([], $f['world']->updates);
        self::assertSame(0, self::logCount($f['world'], 'createUser'));
        self::assertSame(1, self::logCount($f['world'], 'rollBack'));
    }

    public static function invalidReadyStates(): array {

        $ready = static fn (?string $uid) => static function ($a) use ($uid) {
            $a->setIntegrationStep('account_ready');
            $a->setNcUserId($uid);
        };

        $own = ['marker' => '7', 'email' => 'peter@example.org'];

        return [
            'missing nc user id' => [[
                'modifyApplication' => $ready(null),
                'accounts' => [self::account('peter.meier', $own)],
            ]],
            'other nc user id' => [[
                'modifyApplication' => $ready('peter'),
                'accounts' => [self::account('peter.meier', $own)],
            ]],
            'account deleted' => [[
                'modifyApplication' => $ready('peter.meier'),
            ]],
            'marker removed' => [[
                'modifyApplication' => $ready('peter.meier'),
                'accounts' => [self::account(
                    'peter.meier',
                    ['email' => 'peter@example.org']
                )],
            ]],
            'email changed' => [[
                'modifyApplication' => $ready('peter.meier'),
                'accounts' => [self::account(
                    'peter.meier',
                    ['marker' => '7', 'email' => 'x@example.org']
                )],
            ]],
            'link existing disabled' => [[
                'accountAction' => 'link_existing',
                'modifyApplication' => $ready('peter.meier'),
                'accounts' => [self::account('peter.meier', [
                    'email' => 'peter@example.org',
                    'enabled' => false,
                ])],
            ]],
        ];
    }

    // ----- general validation -----

    #[DataProvider('invalidRequests')]
    public function testInvalidRequest(
        array $options,
        int $id,
        string $exception
    ): void {

        $f = $this->createFixture($options);

        try {
            $f['service']->provision($id);
            self::fail('Expected exception');
        } catch (\Throwable $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertSame([], $f['world']->log);
    }

    public static function invalidRequests(): array {
        return [
            [['enabled' => 'no'], 7, DomainException::class],
            [['enabled' => ''], 7, DomainException::class],
            [[], 0, DomainException::class],
            [[], -1, DomainException::class],
            [['inTransaction' => true], 7, LogicException::class],
        ];
    }

    #[DataProvider('invalidLockedIds')]
    public function testInvalidLockedId(mixed $id): void {

        $f = $this->createFixture(['lockedId' => $id]);

        $this->expectFailure($f, DomainException::class);
        $this->assertNothingChanged($f);
    }

    public static function invalidLockedIds(): array {
        return [[false], [null], [8], ['8'], [7.0]];
    }

    public function testStringLockedId(): void {

        $f = $this->createFixture(['lockedId' => '7']);

        self::assertSame('peter.meier', $f['service']->provision(7));
    }

    #[DataProvider('invalidApplicationStates')]
    public function testInvalidApplicationState(callable $modify): void {

        $f = $this->createFixture(['modifyApplication' => $modify]);

        $this->expectFailure($f, DomainException::class);
        $this->assertNothingChanged($f);
    }

    public static function invalidApplicationStates(): array {

        $set = static fn (string $field, mixed $value) =>
            static function ($a) use ($field, $value) {
                $a->{'set' . $field}($value);
            };

        return [
            'step validated' => [$set('IntegrationStep', 'validated')],
            'step number' => [$set('IntegrationStep', 'number_reserved')],
            'step member' => [$set('IntegrationStep', 'member_created')],
            'step unknown' => [$set('IntegrationStep', 'account_created')],
            'step null' => [$set('IntegrationStep', null)],
            'nc user id early' => [$set('NcUserId', 'peter.meier')],
            'member missing' => [$set('MemberId', null)],
            'assignment missing' => [$set('AssignmentId', null)],
            'status approved' => [$set('Status', Application::STATUS_APPROVED)],
            'status completed' => [$set('Status', Application::STATUS_COMPLETED)],
            'processing error' => [$set('ProcessingError', 'x')],
            'completed at' => [$set('CompletedAt', 123)],
            'unknown account action' => [static function ($a) {
                $a->setAccountAction('blocked');
            }],
        ];
    }

    #[DataProvider('invalidPlanChanges')]
    public function testInvalidPlan(array $changes): void {

        $f = $this->createFixture(['planChanges' => $changes]);

        $this->expectFailure($f, DomainException::class);
        $this->assertNothingChanged($f);
    }

    public static function invalidPlanChanges(): array {
        return [
            'existing uid for new account' => [['existingNcUserId' => 'peter.meier']],
            'approvals differ' => [['approvals' => ['board1', 'board3']]],
            'rejections differ' => [['rejections' => ['board3']]],
            'planned uid differs' => [['plannedNcUserId' => 'peter']],
            'plan version' => [['planVersion' => 2]],
        ];
    }

    public function testLinkExistingPlanWithoutExistingUid(): void {

        $f = $this->createFixture([
            'accountAction' => 'link_existing',
            'planChanges' => ['existingNcUserId' => null],
            'accounts' => [
                self::account('peter.meier', ['email' => 'peter@example.org']),
            ],
        ]);

        $this->expectFailure($f, DomainException::class);
        $this->assertNothingChanged($f, 1);
    }

    #[DataProvider('invalidMembers')]
    public function testInvalidMember(string $field, mixed $value): void {

        $f = $this->createFixture([
            'modifyMember' => static function ($m) use ($field, $value) {
                $m->{'set' . $field}($value);
            },
        ]);

        $this->expectFailure($f, DomainException::class);
        $this->assertNothingChanged($f);
    }

    public static function invalidMembers(): array {
        return [
            ['Id', 43],
            ['MemberType', 'organisation'],
            ['MemberNumber', '1900-0001'],
            ['JoinedAt', '1900-01-01'],
            ['Email', 'other@example.org'],
            ['NcUserId', 'peter.meier'],
            ['LeftAt', '2026-12-03'],
            ['RedactedAt', '2026-12-03 12:00:00'],
        ];
    }

    public function testConfigurationPlanFailureStops(): void {

        $f = $this->createFixture([
            'configurationFails' => new DomainException(
                'Ungültiger Beitragsplan.'
            ),
        ]);

        $this->expectFailure($f, DomainException::class, 'Beitragsplan');
        $this->assertNothingChanged($f);
    }

    public function testVoteLookupFailureStops(): void {

        $f = $this->createFixture(['votesFail' => true]);

        $this->expectFailure($f, RuntimeException::class);
        $this->assertNothingChanged($f);
    }

    public function testMalformedPlanStops(): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setAdmissionPlan('{invalid');
            },
        ]);

        $this->expectFailure($f, \JsonException::class);
        $this->assertNothingChanged($f);
    }

    // ----- validateAccountIdentity -----

    #[DataProvider('validIdentities')]
    public function testValidAccountIdentity(
        string $action,
        array $values
    ): void {

        $linked = new Member();
        $linked->setId(42);
        $linked->setNcUserId('peter.meier');

        $f = $this->createFixture([
            'accountAction' => $action,
            'accounts' => [self::account('peter.meier', $values)],
            // A link to the own member does not matter here.
            'otherMembers' => [$linked],
        ]);

        $user = $f['service']->validateAccountIdentity(
            $f['world']->stored,
            7
        );

        self::assertSame('peter.meier', $user->getUID());
        self::assertSame([], $f['world']->log);
    }

    public static function validIdentities(): array {
        return [
            'own disabled' => ['create_new', [
                'marker' => '7',
                'enabled' => false,
                'email' => 'peter@example.org',
            ]],
            'own active after password' => ['create_new', [
                'marker' => '7',
                'email' => 'peter@example.org',
                'lastLogin' => 99,
            ]],
            'existing' => ['link_existing', [
                'email' => 'PETER@example.org',
                'lastLogin' => 99,
            ]],
        ];
    }

    #[DataProvider('invalidIdentities')]
    public function testInvalidAccountIdentity(
        string $action,
        array $accounts,
        ?callable $modify = null
    ): void {

        $f = $this->createFixture([
            'accountAction' => $action,
            'accounts' => $accounts,
        ]);

        $application = $f['world']->stored;

        if ($modify !== null) {
            $modify($application);
        }

        $this->expectException(DomainException::class);

        $f['service']->validateAccountIdentity($application, 7);
    }

    public static function invalidIdentities(): array {

        $own = ['marker' => '7', 'email' => 'peter@example.org'];

        return [
            'missing' => ['create_new', []],
            'no marker' => ['create_new', [
                self::account('peter.meier', ['email' => 'peter@example.org']),
            ]],
            'other marker' => ['create_new', [
                self::account('peter.meier', ['marker' => '8'] + $own),
            ]],
            'other backend' => ['create_new', [
                self::account('peter.meier', ['backend' => 'LDAP'] + $own),
            ]],
            'email changed' => ['create_new', [
                self::account('peter.meier', ['email' => 'x@example.org'] + $own),
            ]],
            'foreign email account' => ['create_new', [
                self::account('peter.meier', $own),
                self::account('peter', ['email' => 'peter@example.org']),
            ]],
            'existing disabled' => ['link_existing', [
                self::account('peter.meier', [
                    'email' => 'peter@example.org',
                    'enabled' => false,
                ]),
            ]],
            'existing email changed' => ['link_existing', [
                self::account('peter.meier', ['email' => 'x@example.org']),
            ]],
            'unknown action' => [
                'create_new',
                [self::account('peter.meier', $own)],
                static function ($a) {
                    $a->setAccountAction('blocked');
                },
            ],
            'empty planned uid' => [
                'create_new',
                [self::account('peter.meier', $own)],
                static function ($a) {
                    $a->setPlannedNcUserId('');
                },
            ],
        ];
    }
}
