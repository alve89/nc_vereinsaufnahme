<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\Vote;
use OCA\Vereinsaufnahme\Db\VoteMapper;
use OCA\Vereinsaufnahme\Service\AdmissionDecisionValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdmissionDecisionValidatorTest extends TestCase {

    private function createApplication(
        string $status = Application::STATUS_PROCESSING
    ): Application {

        $a = new Application();

        $a->setId(7);
        $a->setStatus($status);
        $a->setCreatedAt(1796199900);
        $a->setVerifiedAt(1796200000);
        $a->setVotingStartedAt(1796200000);
        $a->setDecidedAt(1796200100);

        $a->setEligibleVoters(
            json_encode(['board1', 'board2', 'board3'])
        );

        return $a;
    }

    private function createVote(
        int $id,
        string $uid,
        string $decision = Vote::DECISION_APPROVE
    ): Vote {

        $vote = new Vote();

        $vote->setId($id);
        $vote->setApplicationId(7);
        $vote->setVoterUid($uid);
        $vote->setDecision($decision);
        $vote->setVotedAt(1796200100);

        return $vote;
    }

    private function createValidator(
        ?array $votes = null
    ): AdmissionDecisionValidator {

        $votes ??= [
            $this->createVote(1, 'board1'),
            $this->createVote(2, 'board2'),
        ];

        $mapper = $this->createStub(VoteMapper::class);

        $mapper->method('findByApplication')
            ->willReturn($votes);

        return new AdmissionDecisionValidator($mapper);
    }

    #[DataProvider('allowedStatuses')]
    public function testValidDecision(string $status): void {

        $a = $this->createApplication($status);

        $result = $this->createValidator()->validate($a, 7);

        self::assertSame(
            ['board1', 'board2'],
            $result['approvals']
        );

        self::assertSame([], $result['rejections']);
        self::assertSame($status, $a->getStatus());
    }

    public static function allowedStatuses(): array {
        return [
            [Application::STATUS_APPROVED],
            [Application::STATUS_PROCESSING],
        ];
    }

    #[DataProvider('forbiddenStatuses')]
    public function testForbiddenStatus(string $status): void {

        $mapper = $this->createMock(VoteMapper::class);

        $mapper->expects(self::never())
            ->method('findByApplication');

        $validator = new AdmissionDecisionValidator($mapper);

        $this->expectException(DomainException::class);

        $validator->validate(
            $this->createApplication($status),
            7
        );
    }

    public static function forbiddenStatuses(): array {
        return [
            [Application::STATUS_PENDING_VERIFICATION],
            [Application::STATUS_PENDING_VOTE],
            [Application::STATUS_REJECTED],
            ['failed'],
            [Application::STATUS_COMPLETED],
            ['unknown'],
        ];
    }

    #[DataProvider('invalidApplicationIds')]
    public function testInvalidApplicationId(
        ?int $entityId,
        int $requestedId
    ): void {

        $a = $this->createApplication();
        $a->setId($entityId);

        $mapper = $this->createMock(VoteMapper::class);

        $mapper->expects(self::never())
            ->method('findByApplication');

        $validator = new AdmissionDecisionValidator($mapper);

        $this->expectException(DomainException::class);

        $validator->validate($a, $requestedId);
    }

    public static function invalidApplicationIds(): array {
        return [
            [7, 8],
            [7, 0],
            [7, -1],
            [null, 7],
            [0, 0],
            [-1, -1],
        ];
    }

    public function testProcessingWithoutVotes(): void {

        $this->expectException(DomainException::class);

        $this->createValidator([])->validate(
            $this->createApplication(),
            7
        );
    }

    public function testProcessingWithOneApproval(): void {

        $this->expectException(DomainException::class);

        $this->createValidator([
            $this->createVote(1, 'board1'),
        ])->validate(
            $this->createApplication(),
            7
        );
    }

    public function testProcessingWithTwoRejections(): void {

        $this->expectException(DomainException::class);

        $this->createValidator([
            $this->createVote(1, 'board1', 'reject'),
            $this->createVote(2, 'board2', 'reject'),
        ])->validate(
            $this->createApplication(),
            7
        );
    }

    public function testProcessingWithUnauthorizedVoter(): void {

        $this->expectException(DomainException::class);

        $this->createValidator([
            $this->createVote(1, 'board1'),
            $this->createVote(2, 'outsider'),
        ])->validate(
            $this->createApplication(),
            7
        );
    }

    public function testProcessingWithOneRejection(): void {

        $result = $this->createValidator([
            $this->createVote(1, 'board1', 'reject'),
            $this->createVote(2, 'board2'),
            $this->createVote(3, 'board3'),
        ])->validate(
            $this->createApplication(),
            7
        );

        self::assertSame(
            ['board2', 'board3'],
            $result['approvals']
        );

        self::assertSame(
            ['board1'],
            $result['rejections']
        );
    }

    public function testProcessingWithMissingDecisionDate(): void {

        $a = $this->createApplication();
        $a->setDecidedAt(null);

        $this->expectException(DomainException::class);

        $this->createValidator()->validate($a, 7);
    }

    public function testProcessingWithUnverifiedEmail(): void {

        $a = $this->createApplication();
        $a->setVerifiedAt(null);

        $this->expectException(DomainException::class);

        $this->createValidator()->validate($a, 7);
    }

    public function testVoteLookupUsesCorrectApplication(): void {

        $mapper = $this->createMock(VoteMapper::class);

        $mapper->expects(self::once())
            ->method('findByApplication')
            ->with(7)
            ->willReturn([
                $this->createVote(1, 'board1'),
                $this->createVote(2, 'board2'),
            ]);

        $validator = new AdmissionDecisionValidator($mapper);

        self::assertSame(
            ['board1', 'board2'],
            $validator->validate(
                $this->createApplication(),
                7
            )['approvals']
        );
    }

    /**
     * @param list<array{0: string, 1: string}> $votes [uid, decision] in order
     */
    private function largerBoard(int $voters, int $required, array $votes): array {

        $a = $this->createApplication();
        $a->setEligibleVoters(json_encode(array_map(static fn (int $i) => 'board' . $i, range(1, $voters))));
        $a->setRequiredVotes($required);

        $list = [];
        foreach ($votes as $i => [$uid, $decision]) {
            $list[] = $this->createVote($i + 1, $uid, $decision);
        }

        return [$a, $this->createValidator($list)];
    }

    public function testThreeOfFiveIsAValidDecision(): void {

        [$a, $validator] = $this->largerBoard(5, 3, [
            ['board1', Vote::DECISION_APPROVE],
            ['board4', Vote::DECISION_REJECT],
            ['board2', Vote::DECISION_APPROVE],
            ['board5', Vote::DECISION_APPROVE],
        ]);

        $result = $validator->validate($a, 7);

        self::assertSame(['board1', 'board2', 'board5'], $result['approvals']);
        self::assertSame(['board4'], $result['rejections']);
    }

    #[DataProvider('invalidLargerBoards')]
    public function testInvalidLargerBoardDecision(int $voters, int $required, array $votes): void {

        [$a, $validator] = $this->largerBoard($voters, $required, $votes);

        $this->expectException(DomainException::class);

        $validator->validate($a, 7);
    }

    public static function invalidLargerBoards(): array {
        $a = Vote::DECISION_APPROVE;
        $r = Vote::DECISION_REJECT;

        return [
            'two of five are no decision' => [5, 3, [['board1', $a], ['board2', $a]]],
            'vote after the decision' => [5, 3, [['board1', $a], ['board2', $a], ['board3', $a], ['board4', $r]]],
            'rejected by tie' => [4, 3, [['board1', $a], ['board2', $r], ['board3', $r], ['board4', $a]]],
            'number is no majority' => [4, 2, [['board1', $a], ['board2', $a]]],
            'number above the voters' => [3, 4, [['board1', $a], ['board2', $a], ['board3', $a]]],
        ];
    }
}
