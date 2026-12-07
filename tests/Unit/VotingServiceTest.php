<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Vote;
use OCA\Vereinsaufnahme\Db\VoteMapper;
use OCA\Vereinsaufnahme\Service\AdmissionStarter;
use OCA\Vereinsaufnahme\Service\VotingService;
use OCA\Vereinsaufnahme\Service\NotificationService;
use OCP\IDBConnection;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VotingServiceTest extends TestCase {

    private function createVote(
        string $uid,
        string $decision
    ): Vote {
        $vote = new Vote();

        $vote->setId(match ($uid) {
            'board1' => 1,
            'board2' => 2,
            'board3' => 3,
            default => 99,
        });

        $vote->setApplicationId(7);
        $vote->setVoterUid($uid);
        $vote->setDecision($decision);
        $vote->setVotedAt(time() - 10);

        return $vote;
    }

    private function createFixture(
        array $options = [],
        array $mocks = []
    ): array {

        $types = [
            'db' => IDBConnection::class,
            'config' => IConfig::class,
            'groups' => IGroupManager::class,
            'session' => IUserSession::class,
            'user' => IUser::class,
            'applications' => ApplicationMapper::class,
            'votes' => VoteMapper::class,
            'notifications' => NotificationService::class,
            'logger' => LoggerInterface::class,
            'scheduler' => AdmissionStarter::class,
            'result' => IResult::class,
        ];

        $f = [];

        foreach ($types as $name => $type) {
            $f[$name] = in_array($name, $mocks, true)
                ? $this->createMock($type)
                : $this->createStub($type);
        }

        $application = new Application();
        $application->setId(7);

        $application->setStatus(
            $options['status'] ??
            Application::STATUS_PENDING_VOTE
        );

        $application->setEligibleVoters(
            $options['eligibleVoters'] ??
            '["board1","board2","board3"]'
        );

        $application->setCreatedAt(time() - 120);
        $application->setVerifiedAt(time() - 60);
        $application->setVotingStartedAt(time() - 60);

        $f['user']->method('getUID')
            ->willReturn($options['uid'] ?? 'board1');

        $f['user']->method('isEnabled')
            ->willReturn($options['enabled'] ?? true);

        $f['session']->method('getUser')
            ->willReturn(
                ($options['authenticated'] ?? true)
                    ? $f['user']
                    : null
            );

        $f['session']->method('getImpersonatingUserID')
            ->willReturn(
                $options['impersonator'] ?? null
            );

        $f['groups']->method('isInGroup')
            ->willReturn($options['boardMember'] ?? true);

        $f['config']->method('getAppValue')
            ->willReturn($options['testMode'] ?? 'no');

        if (($options['failure'] ?? null) !== 'fetchOne') {
            $f['result']->method('fetchOne')
                ->willReturn(
                    array_key_exists('lockedId', $options)
                        ? $options['lockedId']
                        : 7
                );
        }

        if (($options['failure'] ?? null) !== 'executeQuery') {
            $f['db']->method('executeQuery')
                ->willReturn($f['result']);
        }

        if (($options['failure'] ?? null) !== 'find') {
            $f['applications']->method('find')
                ->willReturn($application);
        }

        if (($options['failure'] ?? null) !== 'findByApplication') {
            $f['votes']->method('findByApplication')
                ->willReturn($options['votes'] ?? []);
        }

        if (isset($options['modifyApplication'])) {
            $options['modifyApplication']($application);
        }

        $f['application'] = $application;

        $f['service'] = new VotingService(
            $f['db'],
            $f['config'],
            $f['groups'],
            $f['session'],
            $f['applications'],
            $f['votes'],
            $f['notifications'],
            $f['logger'],
            $f['scheduler']
        );

        return $f;
    }

    #[DataProvider('unauthorizedCases')]
    public function testUnauthorizedVoting(
        array $options,
        string $decision
    ): void {

        $f = $this->createFixture(
            $options,
            ['db', 'votes', 'notifications']
        );

        $f['db']->expects(self::never())
            ->method('beginTransaction');

        $f['votes']->expects(self::never())
            ->method('insert');

        $f['notifications']->expects(self::never())
            ->method('clearPending');

        $this->expectException(DomainException::class);

        $f['service']->castVote(7, $decision);
    }

    public static function unauthorizedCases(): array {
        return [
            'Anonymous user' => [
                ['authenticated' => false],
                'approve',
            ],
            'Disabled user' => [
                ['enabled' => false],
                'approve',
            ],
            'Not a board member' => [
                ['boardMember' => false],
                'approve',
            ],
            'Production impersonation' => [
                ['impersonator' => 'admin'],
                'approve',
            ],
            'Invalid decision' => [
                [],
                'invalid',
            ],
            'Empty decision' => [
                [],
                '',
            ],
            'Uppercase decision' => [
                [],
                'APPROVE',
            ],
        ];
    }

    #[DataProvider('votingCases')]
    public function testVotingResult(
        array $previousVotes,
        string $decision,
        string $expectedStatus
    ): void {

        $votes = [];

        foreach ($previousVotes as [$uid, $value]) {
            $votes[] = $this->createVote($uid, $value);
        }

        $f = $this->createFixture(
            ['votes' => $votes],
            [
                'db',
                'votes',
                'applications',
                'notifications',
                'result',
            ]
        );

        $committed = false;
        $insertedVote = null;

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

        $f['db']->expects(self::never())
            ->method('rollBack');

        $f['votes']->expects(self::once())
            ->method('insert')
            ->willReturnCallback(
                function (Vote $vote) use (
                    &$insertedVote,
                    &$committed,
                    $decision
                ): Vote {

                    self::assertFalse($committed);
                    self::assertSame(
                        7,
                        $vote->getApplicationId()
                    );
                    self::assertSame(
                        'board1',
                        $vote->getVoterUid()
                    );
                    self::assertSame(
                        $decision,
                        $vote->getDecision()
                    );

                    $insertedVote = $vote;

                    return $vote;
                }
            );

        $f['applications']->expects(self::once())
            ->method('update')
            ->willReturnCallback(
                function (Application $application) use (
                    &$committed,
                    &$insertedVote,
                    $expectedStatus
                ): Application {

                    self::assertFalse($committed);
                    self::assertNotNull($insertedVote);
                    self::assertSame(
                        $expectedStatus,
                        $application->getStatus()
                    );

                    return $application;
                }
            );

        $f['db']->expects(self::once())
            ->method('commit')
            ->willReturnCallback(
                function () use (&$committed): void {
                    $committed = true;
                }
            );

        $pending = $expectedStatus ===
            Application::STATUS_PENDING_VOTE;

        $f['notifications']->expects(self::once())
            ->method('clearPending')
            ->with(7, $pending ? 'board1' : null)
            ->willReturnCallback(
                function () use (&$committed): void {
                    self::assertTrue($committed);
                }
            );

        if ($pending) {
            $f['notifications']->expects(self::never())
                ->method('notifyBoard');
        } else {
            $event = $expectedStatus ===
                Application::STATUS_APPROVED
                    ? NotificationService::EVENT_APPROVED
                    : NotificationService::EVENT_REJECTED;

            $f['notifications']->expects(self::once())
                ->method('notifyBoard')
                ->with($f['application'], $event)
                ->willReturnCallback(
                    function () use (&$committed): void {
                        self::assertTrue($committed);
                    }
                );
        }

        $result = $f['service']->castVote(7, $decision);

        self::assertSame($expectedStatus, $result->getStatus());
        self::assertTrue($committed);

        self::assertSame(
            $insertedVote->getVotedAt(),
            $result->getUpdatedAt()
        );

        if ($pending) {
            self::assertNull($result->getDecidedAt());
        } else {
            self::assertSame(
                $insertedVote->getVotedAt(),
                $result->getDecidedAt()
            );
        }
    }

    public static function votingCases(): array {
        return [
            'First approval' => [
                [], 'approve', 'pending_vote',
            ],
            'First rejection' => [
                [], 'reject', 'pending_vote',
            ],
            'Second approval' => [
                [['board2', 'approve']],
                'approve', 'approved',
            ],
            'Second rejection' => [
                [['board2', 'reject']],
                'reject', 'rejected',
            ],
            'Approval after rejection' => [
                [['board2', 'reject']],
                'approve', 'pending_vote',
            ],
            'Rejection after approval' => [
                [['board2', 'approve']],
                'reject', 'pending_vote',
            ],
            'Decisive third approval' => [
                [
                    ['board2', 'approve'],
                    ['board3', 'reject'],
                ],
                'approve', 'approved',
            ],
            'Decisive third rejection' => [
                [
                    ['board2', 'approve'],
                    ['board3', 'reject'],
                ],
                'reject', 'rejected',
            ],
        ];
    }

    #[DataProvider('votingCases')]
    public function testAdmissionIsScheduledOnlyOnApproval(
        array $previousVotes,
        string $decision,
        string $expectedStatus
    ): void {

        $votes = [];

        foreach ($previousVotes as [$uid, $value]) {
            $votes[] = $this->createVote($uid, $value);
        }

        $log = [];

        $f = $this->createFixture(['votes' => $votes], ['scheduler']);

        $f['db']->method('commit')->willReturnCallback(
            static function () use (&$log): void {
                $log[] = 'commit';
            }
        );

        $f['scheduler']
            ->expects(
                $expectedStatus === 'approved' ? self::once() : self::never()
            )
            ->method('start')
            ->with(7)
            ->willReturnCallback(
                static function () use (&$log): bool {
                    $log[] = 'start';

                    return true;
                }
            );

        $f['service']->castVote(7, $decision);

        if ($expectedStatus === 'approved') {
            // Only after the committed decision.
            self::assertSame(['commit', 'start'], $log);
        }
    }

    public function testFailedVoteSchedulesNothing(): void {

        $f = $this->createFixture(
            ['votes' => [$this->createVote('board2', 'approve')]],
            ['scheduler']
        );

        $f['applications']->method('update')
            ->willThrowException(new RuntimeException('Update failed'));

        $f['scheduler']->expects(self::never())->method('start');

        $this->expectException(RuntimeException::class);

        $f['service']->castVote(7, 'approve');
    }

    #[DataProvider('invalidApplicationCases')]
    public function testInvalidApplication(
        array $options
    ): void {

        $f = $this->createFixture(
            $options,
            [
                'db',
                'applications',
                'votes',
                'notifications',
            ]
        );

        $this->expectRollback($f);

        $this->expectException(DomainException::class);

        $f['service']->castVote(7, 'approve');
    }

    public static function invalidApplicationCases(): array {
        return [
            'Missing application' => [
                ['lockedId' => false],
            ],
            'Null application lock' => [
                ['lockedId' => null],
            ],
            'Pending verification' => [
                ['status' => 'pending_verification'],
            ],
            'Already approved' => [
                ['status' => 'approved'],
            ],
            'Already rejected' => [
                ['status' => 'rejected'],
            ],
            'Processing' => [
                ['status' => 'processing'],
            ],
            'Completed' => [
                ['status' => 'completed'],
            ],
            'Failed' => [
                ['status' => 'failed'],
            ],
            'Empty voter list' => [
                ['eligibleVoters' => '[]'],
            ],
            'Duplicate voters' => [
                [
                    'eligibleVoters' =>
                        '["board1","board1","board2"]',
                ],
            ],
            'Too few voters' => [
                [
                    'eligibleVoters' =>
                        '["board1","board2"]',
                ],
            ],
            'Too many voters' => [
                [
                    'eligibleVoters' =>
                        '["board1","board2","board3","board4"]',
                ],
            ],
            'User not in original voter list' => [
                ['uid' => 'board4'],
            ],
        ];
    }

    private function expectRollback(array $f): void {

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::once())
            ->method('rollBack');

        $f['votes']->expects(self::never())
            ->method('insert');

        $f['applications']->expects(self::never())
            ->method('update');

        $f['notifications']->expects(self::never())
            ->method('clearPending');

        $f['notifications']->expects(self::never())
            ->method('notifyBoard');
    }

    #[DataProvider('invalidVoteCases')]
    public function testInvalidExistingVotes(
        array $previousVotes
    ): void {

        $votes = [];

        foreach ($previousVotes as [$uid, $decision]) {
            $votes[] = $this->createVote($uid, $decision);
        }

        $f = $this->createFixture(
            ['votes' => $votes],
            [
                'db',
                'applications',
                'votes',
                'notifications',
            ]
        );

        $this->expectRollback($f);

        $this->expectException(DomainException::class);

        $f['service']->castVote(7, 'approve');
    }

    public static function invalidVoteCases(): array {
        return [
            'Already approved by current user' => [
                [['board1', 'approve']],
            ],
            'Already rejected by current user' => [
                [['board1', 'reject']],
            ],
            'Unauthorized stored voter' => [
                [['board4', 'approve']],
            ],
            'Invalid stored decision' => [
                [['board2', 'invalid']],
            ],
            'Duplicate stored voter' => [
                [
                    ['board2', 'approve'],
                    ['board2', 'reject'],
                ],
            ],
            'Approval majority already reached' => [
                [
                    ['board2', 'approve'],
                    ['board3', 'approve'],
                ],
            ],
            'Rejection majority already reached' => [
                [
                    ['board2', 'reject'],
                    ['board3', 'reject'],
                ],
            ],
        ];
    }

    public function testImpersonationInTestMode(): void {

        $f = $this->createFixture(
            [
                'impersonator' => 'admin',
                'testMode' => 'yes',
            ],
            ['votes']
        );

        $f['votes']->expects(self::once())
            ->method('insert')
            ->willReturnCallback(
                static fn (Vote $vote): Vote => $vote
            );

        $result = $f['service']->castVote(7, 'approve');

        self::assertSame(
            Application::STATUS_PENDING_VOTE,
            $result->getStatus()
        );
    }

    public function testMalformedVoterJson(): void {

        $f = $this->createFixture(
            ['eligibleVoters' => '{invalid'],
            [
                'db',
                'applications',
                'votes',
                'notifications',
            ]
        );

        $this->expectRollback($f);

        $this->expectException(\JsonException::class);

        $f['service']->castVote(7, 'approve');
    }

    #[DataProvider('invalidVoterLists')]
    public function testInvalidVoterList(string $json): void {

        $f = $this->createFixture(
            ['eligibleVoters' => $json],
            ['db', 'applications', 'votes', 'notifications']
        );

        $this->expectRollback($f);
        $this->expectException(DomainException::class);

        $f['service']->castVote(7, 'approve');
    }

    public static function invalidVoterLists(): array {
        return [
            ['["board1","board2",123]'],
            ['["board1","board2",true]'],
            ['["board1","board2",null]'],
            ['["board1","board2",[]]'],
            ['["board1","board2",{}]'],
            ['["board1","board2",""]'],
            ['["board1","board2"," "]'],
            ['["board1","board2"," board3"]'],
            ['["board1","board2","board3 "]'],
            ['{"a":"board1","b":"board2","c":"board3"}'],
            ['{"0":"board1","1":"board2","2":"board3"}'],
            ['null'],
            ['true'],
            ['123'],
            ['"board1"'],
        ];
    }

    #[DataProvider('invalidApplicationTimestamps')]
    public function testInvalidApplicationTimestamp(
        string $field,
        ?int $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyApplication' =>
                    static function (Application $a) use (
                        $field,
                        $value
                    ): void {
                        $a->{'set' . $field}($value);
                    },
            ],
            ['db', 'applications', 'votes', 'notifications']
        );

        $this->expectRollback($f);
        $this->expectException(DomainException::class);

        $f['service']->castVote(7, 'approve');
    }

    public static function invalidApplicationTimestamps(): array {
        return [
            ['CreatedAt', null],
            ['CreatedAt', 0],
            ['CreatedAt', -1],
            ['VerifiedAt', null],
            ['VerifiedAt', time() - 300],
            ['VotingStartedAt', null],
            ['VotingStartedAt', time() - 90],
            ['VotingStartedAt', time() + 3600],
            ['DecidedAt', time() - 10],
        ];
    }

    #[DataProvider('invalidStoredVoteFields')]
    public function testInvalidStoredVoteField(
        string $field,
        ?int $value
    ): void {

        $vote = $this->createVote('board2', 'approve');

        $vote->{'set' . $field}($value);

        $f = $this->createFixture(
            ['votes' => [$vote]],
            ['db', 'applications', 'votes', 'notifications']
        );

        $this->expectRollback($f);
        $this->expectException(DomainException::class);

        $f['service']->castVote(7, 'approve');
    }

    public static function invalidStoredVoteFields(): array {
        return [
            ['Id', null],
            ['Id', 0],
            ['Id', -1],
            ['ApplicationId', 8],
            ['ApplicationId', null],
            ['VotedAt', null],
            ['VotedAt', time() - 300],
            ['VotedAt', time() + 3600],
        ];
    }

    public function testDuplicateVoteIds(): void {

        $first = $this->createVote('board2', 'approve');
        $second = $this->createVote('board3', 'reject');

        $second->setId($first->getId());

        $f = $this->createFixture(
            ['votes' => [$first, $second]],
            ['db', 'applications', 'votes', 'notifications']
        );

        $this->expectRollback($f);
        $this->expectException(DomainException::class);

        $f['service']->castVote(7, 'approve');
    }

    public function testReversedVoteTimestamps(): void {

        $first = $this->createVote('board2', 'approve');
        $second = $this->createVote('board3', 'reject');

        $first->setVotedAt(time() - 5);
        $second->setVotedAt(time() - 20);

        $f = $this->createFixture(
            ['votes' => [$first, $second]],
            ['db', 'applications', 'votes', 'notifications']
        );

        $this->expectRollback($f);
        $this->expectException(DomainException::class);

        $f['service']->castVote(7, 'approve');
    }

    public function testUnsortedValidVotes(): void {

        $first = $this->createVote('board2', 'approve');
        $second = $this->createVote('board3', 'reject');

        $first->setVotedAt(time() - 20);
        $second->setVotedAt(time() - 5);

        $f = $this->createFixture(
            ['votes' => [$second, $first]]
        );

        $result = $f['service']->castVote(7, 'approve');

        self::assertSame(
            Application::STATUS_APPROVED,
            $result->getStatus()
        );
    }

    public function testApplicationIdMismatch(): void {

        $f = $this->createFixture(
            [
                'modifyApplication' =>
                    static function (Application $a): void {
                        $a->setId(8);
                    },
            ],
            ['db', 'applications', 'votes', 'notifications']
        );

        $this->expectRollback($f);
        $this->expectException(DomainException::class);

        $f['service']->castVote(7, 'approve');
    }

    #[DataProvider('databaseFailureCases')]
    public function testDatabaseFailure(
        string $target,
        string $method,
        int $insertCount,
        int $updateCount
    ): void {

        $f = $this->createFixture(
            ['failure' => $method],
            [
                'db',
                'result',
                'applications',
                'votes',
                'notifications',
            ]
        );

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('commit');

        $f['db']->expects(self::once())
            ->method('rollBack');

        $f['notifications']->expects(self::never())
            ->method('clearPending');

        $f['notifications']->expects(self::never())
            ->method('notifyBoard');

        $f['result']->expects(
            $method === 'executeQuery'
                ? self::never()
                : self::once()
        )->method('closeCursor');

        if ($method !== 'insert') {
            $f['votes']->expects(
                self::exactly($insertCount)
            )->method('insert')
                ->willReturnCallback(
                    static fn (Vote $vote): Vote => $vote
                );
        }

        if ($method !== 'update') {
            $f['applications']->expects(
                self::exactly($updateCount)
            )->method('update')
                ->willReturnCallback(
                    static fn (Application $a): Application => $a
                );
        }

        $f[$target]->expects(self::once())
            ->method($method)
            ->willThrowException(
                new RuntimeException('Simulated database failure')
            );

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'Simulated database failure'
        );

        $f['service']->castVote(7, 'approve');
    }

    public static function databaseFailureCases(): array {
        return [
            'Lock query failed' => [
                'db', 'executeQuery', 0, 0,
            ],
            'Lock result failed' => [
                'result', 'fetchOne', 0, 0,
            ],
            'Application lookup failed' => [
                'applications', 'find', 0, 0,
            ],
            'Vote lookup failed' => [
                'votes', 'findByApplication', 0, 0,
            ],
            'Vote insert failed' => [
                'votes', 'insert', 1, 0,
            ],
            'Application update failed' => [
                'applications', 'update', 1, 1,
            ],
        ];
    }

    #[DataProvider('notificationFailureCases')]
    public function testNotificationFailure(
        bool $finalDecision,
        bool $clearFails,
        bool $notifyFails
    ): void {

        $votes = $finalDecision
            ? [$this->createVote('board2', 'approve')]
            : [];

        $f = $this->createFixture(
            ['votes' => $votes],
            ['db', 'notifications', 'logger']
        );

        $committed = false;

        $f['db']->expects(self::once())
            ->method('beginTransaction');

        $f['db']->expects(self::never())
            ->method('rollBack');

        $f['db']->expects(self::once())
            ->method('commit')
            ->willReturnCallback(
                function () use (&$committed): void {
                    $committed = true;
                }
            );

        $f['notifications']->expects(self::once())
            ->method('clearPending')
            ->with(
                7,
                $finalDecision ? null : 'board1'
            )
            ->willReturnCallback(
                function () use (
                    &$committed,
                    $clearFails
                ): void {

                    self::assertTrue($committed);

                    if ($clearFails) {
                        throw new RuntimeException(
                            'Clear failed'
                        );
                    }
                }
            );

        if ($finalDecision) {
            $f['notifications']->expects(self::once())
                ->method('notifyBoard')
                ->with(
                    $f['application'],
                    NotificationService::EVENT_APPROVED
                )
                ->willReturnCallback(
                    function () use (
                        &$committed,
                        $notifyFails
                    ): void {

                        self::assertTrue($committed);

                        if ($notifyFails) {
                            throw new RuntimeException(
                                'Notification failed'
                            );
                        }
                    }
                );
        } else {
            $f['notifications']->expects(self::never())
                ->method('notifyBoard');
        }

        $f['logger']->expects(
            self::exactly(
                (int)$clearFails + (int)$notifyFails
            )
        )->method('error');

        $result = $f['service']->castVote(7, 'approve');

        self::assertTrue($committed);

        self::assertSame(
            $finalDecision
                ? Application::STATUS_APPROVED
                : Application::STATUS_PENDING_VOTE,
            $result->getStatus()
        );

        if ($finalDecision) {
            self::assertNotNull($result->getDecidedAt());
        } else {
            self::assertNull($result->getDecidedAt());
        }
    }

    public static function notificationFailureCases(): array {
        return [
            'Pending notification removal failed' => [
                false, true, false,
            ],
            'Final notification removal failed' => [
                true, true, false,
            ],
            'Final notification delivery failed' => [
                true, false, true,
            ],
            'Both notification operations failed' => [
                true, true, true,
            ],
        ];
    }

    /**
     * @param list<string> $previous decisions of board1, board2, ... in order
     * @return list<Vote>
     */
    private static function votesOf(array $uids, array $previous): array {

        $votes = [];

        foreach ($previous as $i => $value) {
            $vote = new Vote();
            $vote->setId($i + 1);
            $vote->setApplicationId(7);
            $vote->setVoterUid($uids[$i]);
            $vote->setDecision($value);
            $vote->setVotedAt(time() - 10);
            $votes[] = $vote;
        }

        return $votes;
    }

    private function boardFixture(int $voters, int $required, array $previous, string $uid): array {

        $uids = array_map(static fn (int $i) => 'board' . $i, range(1, $voters));

        return $this->createFixture([
            'eligibleVoters' => json_encode($uids),
            'uid' => $uid === '' ? $uids[min(count($previous), $voters - 1)] : $uid,
            'votes' => self::votesOf($uids, $previous),
            'modifyApplication' => static function (Application $a) use ($required): void {
                $a->setRequiredVotes($required);
            },
        ]);
    }

    #[DataProvider('largerBoards')]
    public function testLargerBoard(int $voters, int $required, array $previous, string $decision, string $expected): void {

        $f = $this->boardFixture($voters, $required, $previous, '');

        $application = $f['service']->castVote(7, $decision);

        self::assertSame($expected, $application->getStatus());
        self::assertSame($expected !== Application::STATUS_PENDING_VOTE, $application->getDecidedAt() !== null);
    }

    public static function largerBoards(): array {
        $a = Vote::DECISION_APPROVE;
        $r = Vote::DECISION_REJECT;
        $open = Application::STATUS_PENDING_VOTE;
        $yes = Application::STATUS_APPROVED;
        $no = Application::STATUS_REJECTED;

        return [
            '3 of 5: third yes decides' => [5, 3, [$a, $a], $a, $yes],
            '3 of 5: still open' => [5, 3, [$a, $r], $a, $open],
            '3 of 5: three no' => [5, 3, [$r, $r], $r, $no],
            '3 of 5: 2 yes 2 no, one left' => [5, 3, [$a, $r, $a], $r, $open],
            '3 of 4: tie rejects' => [4, 3, [$a, $a, $r], $r, $no],
            '3 of 4: two no reject early' => [4, 3, [$a, $r], $r, $no],
            '5 of 5: one no rejects' => [5, 5, [], $r, $no],
            '3 of 3: unanimous' => [3, 3, [$a, $a], $a, $yes],
            '2 of 3: as before' => [3, 2, [$a], $r, $open],
            '7 of 7: last yes' => [7, 7, [$a, $a, $a, $a, $a, $a], $a, $yes],
        ];
    }

    #[DataProvider('decidedBoards')]
    public function testNoVoteAfterDecision(int $voters, int $required, array $previous): void {

        $f = $this->boardFixture($voters, $required, $previous, 'board' . $voters);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Die Abstimmung ist bereits entschieden.');

        $f['service']->castVote(7, Vote::DECISION_APPROVE);
    }

    public static function decidedBoards(): array {
        $a = Vote::DECISION_APPROVE;
        $r = Vote::DECISION_REJECT;

        return [
            'approved' => [5, 3, [$a, $a, $a]],
            'no longer reachable' => [4, 3, [$r, $r]],
        ];
    }

    #[DataProvider('unfitNumbers')]
    public function testNumberThatDoesNotFitTheVotersIsInvalid(int $voters, int $required): void {

        $f = $this->boardFixture($voters, $required, [], 'board1');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Die Liste der Stimmberechtigten ist ungültig.');

        $f['service']->castVote(7, Vote::DECISION_APPROVE);
    }

    public static function unfitNumbers(): array {
        return [
            'minority' => [5, 2],
            'half' => [4, 2],
            'more than voters' => [3, 4],
            'zero' => [3, 0],
            'two voters' => [2, 2],
        ];
    }
}
