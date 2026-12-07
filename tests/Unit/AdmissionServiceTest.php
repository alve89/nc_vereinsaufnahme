<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Vote;
use OCA\Vereinsaufnahme\Db\VoteMapper;
use OCA\Vereinsaufnahme\Service\AdmissionService;
use OCA\Vereinsaufnahme\Service\AdmissionDecisionValidator;
use OCA\Vereinsaufnahme\Service\CountryService;
use OCA\Vereinsaufnahme\Service\DuplicateCheckService;
use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsbuchhaltung\Db\ContributionGroup;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdmissionServiceTest extends TestCase {

    private function createApplication(): Application {

        $application = new Application();

        $application->setId(7);
        $application->setFirstName('Peter');
        $application->setLastName('Meier');
        $application->setEmail('peter@example.org');
        $application->setCountry('DE');
        $application->setMembershipType('active');
        $application->setStatus('approved');
        $application->setProcessingAttempts(0);
        $application->setCreatedAt(1796199900);
        $application->setVerifiedAt(1796200000);
        $application->setVotingStartedAt(1796200000);
        $application->setUpdatedAt(1796200100);
        $application->setDecidedAt(1796200100);

        $application->setEligibleVoters(
            json_encode(['board1', 'board2', 'board3'])
        );

        return $application;
    }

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
        $vote->setVotedAt(1796200100);

        return $vote;
    }

    private function createService(
        ?Application $application = null,
        ?array $votes = null,
        array $options = []
    ): AdmissionService {

        $application ??= $this->createApplication();

        $votes ??= [
            $this->createVote('board1', 'approve'),
            $this->createVote('board2', 'approve'),
        ];

        $applicationMapper = $this->createStub(
            ApplicationMapper::class
        );

        $applicationMapper->method('find')
            ->willReturn($application);

        $voteMapper = $this->createStub(
            VoteMapper::class
        );

        $voteMapper->method('findByApplication')
            ->willReturn($votes);

        $passive =
            $application->getMembershipType() === 'passive';

        $group = new ContributionGroup();

        $group->setId($passive ? 2 : 1);

        $group->setName(
            $passive
                ? 'Passives Mitglied'
                : 'Aktives Mitglied'
        );

        $group->setIsActive(
            $options['groupActive'] ?? true
        );

        $group->setDefaultMonthlyAmountCents(
            $options['amount'] ?? ($passive ? 500 : 2000)
        );

        $group->setMinMonthlyAmountCents(
            $options['minimum'] ?? ($passive ? 500 : 2000)
        );

        $group->setDefaultInterval(
            $options['interval'] ?? ($passive ? 12 : 1)
        );

        $group->setAllowedIntervalsArray(
            $options['allowedIntervals']
                ?? ($passive ? [1, 12] : [1])
        );

        $contributionGroups = $this->createStub(
            ContributionGroupService::class
        );

        $contributionGroups->method('find')
            ->willReturn($group);

        $groupMapping = $this->createStub(
            GroupMappingService::class
        );

        $groupMapping->method('resolveGroup')
            ->willReturn('Gesangstalente');

        $config = $this->createStub(IConfig::class);

        $config->method('getAppValue')
            ->willReturnCallback(
                static fn ($app, $key, $default = '') =>
                    match ($key) {
                        'contribution_group_active' =>
                            $options['activeGroup'] ?? '1',

                        'contribution_group_passive' =>
                            $options['passiveGroup'] ?? '2',

                        'automatic_admission_enabled' =>
                            $options['automatic'] ?? 'no',

                        default => $default,
                    }
            );

        $duplicates = $this->createStub(
            DuplicateCheckService::class
        );

        $duplicates->method('check')
            ->willReturn([
                'hasDuplicates' =>
                    $options['hasDuplicates'] ?? false,

                'accountAction' =>
                    $options['accountAction'] ?? 'create_new',

                'existingNcUserId' =>
                    $options['existingNcUserId'] ?? null,
            ]);

        return new AdmissionService(
            $applicationMapper,
            new AdmissionDecisionValidator($voteMapper),
            $contributionGroups,
            $groupMapping,
            new CountryService(),
            $config,
            $duplicates
        );
    }

    public function testApprovedActiveApplication(): void {

        $plan = $this->createService()->preflight(7);

        self::assertSame(7, $plan['applicationId']);
        self::assertSame('approved', $plan['status']);

        self::assertSame(
            ['board1', 'board2'],
            $plan['approvals']
        );

        self::assertSame([], $plan['rejections']);
        self::assertSame('active', $plan['membershipType']);
        self::assertSame('DE', $plan['country']);
        self::assertSame(1, $plan['contributionGroupId']);
        self::assertSame(2000, $plan['monthlyAmountCents']);
        self::assertSame(1, $plan['intervalMonths']);
        self::assertSame('Gesangstalente', $plan['nextcloudGroup']);
        self::assertSame('create_new', $plan['accountAction']);
        self::assertNull($plan['existingNcUserId']);
        self::assertFalse($plan['automaticAdmissionEnabled']);
    }

    public function testApprovedPassiveApplication(): void {

        $application = $this->createApplication();
        $application->setMembershipType('passive');

        $plan = $this->createService($application)
            ->preflight(7);

        self::assertSame('passive', $plan['membershipType']);
        self::assertSame(2, $plan['contributionGroupId']);
        self::assertSame(500, $plan['monthlyAmountCents']);
        self::assertSame(12, $plan['intervalMonths']);
    }

    public function testExistingAccount(): void {

        $plan = $this->createService(
            options: [
                'accountAction' => 'link_existing',
                'existingNcUserId' => 'existing.user',
            ]
        )->preflight(7);

        self::assertSame(
            'link_existing',
            $plan['accountAction']
        );

        self::assertSame(
            'existing.user',
            $plan['existingNcUserId']
        );
    }

    public function testAutomaticAdmissionEnabled(): void {

        $plan = $this->createService(
            options: ['automatic' => 'yes']
        )->preflight(7);

        self::assertTrue(
            $plan['automaticAdmissionEnabled']
        );
    }

    #[DataProvider('invalidApplicationStates')]
    public function testInvalidApplication(
        string $setter,
        mixed $value,
        string $message
    ): void {

        $application = $this->createApplication();
        $application->$setter($value);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($message);

        $this->createService($application)->preflight(7);
    }

    public static function invalidApplicationStates(): array {

        return [
            'Rejected' => [
                'setStatus', 'rejected',
                'Der Antrag wurde nicht genehmigt.',
            ],
            'Pending vote' => [
                'setStatus', 'pending_vote',
                'Der Antrag wurde nicht genehmigt.',
            ],
            'Processing' => [
                'setStatus', 'processing',
                'Der Antrag wurde nicht genehmigt.',
            ],
            'Completed' => [
                'setStatus', 'completed',
                'Der Antrag wurde nicht genehmigt.',
            ],
            'Failed' => [
                'setStatus', 'failed',
                'Der Antrag wurde nicht genehmigt.',
            ],
            'Existing member' => [
                'setMemberId', 123,
                'Der Antrag wurde bereits verarbeitet.',
            ],
            'Existing account reference' => [
                'setNcUserId', 'peter.meier',
                'Der Antrag wurde bereits verarbeitet.',
            ],
            'Existing integration step' => [
                'setIntegrationStep', 'validated',
                'Der Antrag wurde bereits verarbeitet.',
            ],
            'Processing already started' => [
                'setProcessingStartedAt', 1796200200,
                'Der Antrag wurde bereits verarbeitet.',
            ],
            'Previous processing attempt' => [
                'setProcessingAttempts', 1,
                'Der Antrag wurde bereits verarbeitet.',
            ],
            'Missing decision date' => [
                'setDecidedAt', null,
                'Das Entscheidungsdatum fehlt.',
            ],
            'Unverified email' => [
                'setVerifiedAt', null,
                'Die E-Mail-Adresse wurde nicht bestätigt.',
            ],
            'Invalid membership type' => [
                'setMembershipType', 'unknown',
                'Unbekannte Mitgliedschaftsart.',
            ],
            'Missing voters' => [
                'setEligibleVoters', null,
                'Ungültige Liste der Stimmberechtigten.',
            ],
            'Too few voters' => [
                'setEligibleVoters', '["board1","board2"]',
                'Ungültige Liste der Stimmberechtigten.',
            ],
            'Duplicate eligible voters' => [
                'setEligibleVoters',
                '["board1","board1","board2"]',
                'Ungültige Liste der Stimmberechtigten.',
            ],
            'Too many voters' => [
                'setEligibleVoters',
                '["board1","board2","board3","board4"]',
                'Ungültige Liste der Stimmberechtigten.',
            ],
        ];
    }

    #[DataProvider('invalidVotes')]
    public function testInvalidVotingResult(
        array $voteData,
        string $message
    ): void {

        $votes = [];

        foreach ($voteData as $index => [$uid, $decision]) {
            $vote = $this->createVote($uid, $decision);
            $vote->setId($index + 1);
            $votes[] = $vote;
        }

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($message);

        $this->createService(votes: $votes)->preflight(7);
    }

    public static function invalidVotes(): array {

        return [
            'No votes' => [
                [],
                'Keine gültige Aufnahmeentscheidung.',
            ],
            'One approval' => [
                [['board1', 'approve']],
                'Keine gültige Aufnahmeentscheidung.',
            ],
            'One approval and one rejection' => [
                [
                    ['board1', 'approve'],
                    ['board2', 'reject'],
                ],
                'Keine gültige Aufnahmeentscheidung.',
            ],
            'Two rejections' => [
                [
                    ['board1', 'reject'],
                    ['board2', 'reject'],
                ],
                'Keine gültige Aufnahmeentscheidung.',
            ],
            'Unauthorized voter' => [
                [
                    ['board1', 'approve'],
                    ['outsider', 'approve'],
                ],
                'Ungültige oder doppelte Stimme.',
            ],
            'Duplicate vote' => [
                [
                    ['board1', 'approve'],
                    ['board1', 'approve'],
                ],
                'Ungültige oder doppelte Stimme.',
            ],
            'Invalid decision' => [
                [
                    ['board1', 'approve'],
                    ['board2', 'unknown'],
                ],
                'Unbekannte Abstimmungsentscheidung.',
            ],
        ];
    }

    public function testApprovalWithOneRejection(): void {

        $votes = [
            $this->createVote('board1', 'reject'),
            $this->createVote('board2', 'approve'),
            $this->createVote('board3', 'approve'),
        ];

        $plan = $this->createService(votes: $votes)
            ->preflight(7);

        self::assertSame(
            ['board2', 'board3'],
            $plan['approvals']
        );

        self::assertSame(
            ['board1'],
            $plan['rejections']
        );
    }

    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfiguration(
        array $options,
        string $message
    ): void {

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($message);

        $this->createService(options: $options)
            ->preflight(7);
    }

    public static function invalidConfigurations(): array {

        return [
            'Missing contribution group' => [
                ['activeGroup' => '0'],
                'Keine Beitragsgruppe konfiguriert.',
            ],
            'Inactive contribution group' => [
                ['groupActive' => false],
                'Die Beitragsgruppe ist nicht aktiv.',
            ],
            'Amount below minimum' => [
                ['amount' => 1000],
                'Ungültige Beitragskonfiguration.',
            ],
            'Negative amount' => [
                ['amount' => -100, 'minimum' => -200],
                'Ungültige Beitragskonfiguration.',
            ],
            'Invalid interval' => [
                ['interval' => 12, 'allowedIntervals' => [1]],
                'Ungültige Beitragskonfiguration.',
            ],
            'Duplicate member or account conflict' => [
                ['hasDuplicates' => true],
                'Die E-Mail-Adresse oder Kontozuordnung ist nicht eindeutig.',
            ],
        ];
    }

    public function testInvalidCountry(): void {

        $application = $this->createApplication();
        $application->setCountry('XX');

        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->createService($application)->preflight(7);
    }

    public function testInvalidVoterJson(): void {

        $application = $this->createApplication();
        $application->setEligibleVoters('{invalid');

        $this->expectException(\JsonException::class);

        $this->createService($application)->preflight(7);
    }

    #[DataProvider('existingIntegrationData')]
    public function testExistingIntegrationData(
        string $setter,
        mixed $value
    ): void {

        $application = $this->createApplication();
        $application->$setter($value);

        $this->expectException(\DomainException::class);

        $this->createService($application)->preflight(7);
    }

    public static function existingIntegrationData(): array {
        return [
            ['setAdmissionPlan', '{}'],
            ['setMemberNumber', '2026-0001'],
            ['setAssignmentId', 123],
            ['setJoinedAt', '2026-12-03'],
            ['setAccountAction', 'create_new'],
            ['setPlannedNcUserId', 'peter.meier'],
            ['setCompletedAt', 1796200200],
            ['setProcessingError', 'Previous error'],
        ];
    }

    #[DataProvider('malformedEligibleVoters')]
    public function testMalformedEligibleVoters(
        string $json
    ): void {

        $application = $this->createApplication();
        $application->setEligibleVoters($json);

        $this->expectException(\DomainException::class);

        $this->createService($application)->preflight(7);
    }

    public static function malformedEligibleVoters(): array {
        return [
            ['["board1","board2",""]'],
            ['["board1","board2","   "]'],
            ['["board1","board2",null]'],
            ['["board1","board2",123]'],
            ['["board1","board2",true]'],
            ['["board1","board2",[]]'],
            ['["board1","board2"," board3 "]'],
            ['{"a":"board1","b":"board2","c":"board3"}'],
            ['{"0":"board1","1":"board2","2":"board3"}'],
        ];
    }

    #[DataProvider('invalidApplicationTimestamps')]
    public function testInvalidApplicationTimestamps(
        string $setter,
        mixed $value
    ): void {

        $application = $this->createApplication();
        $application->$setter($value);

        $this->expectException(\DomainException::class);

        $this->createService($application)->preflight(7);
    }

    public static function invalidApplicationTimestamps(): array {
        return [
            ['setCreatedAt', null],
            ['setCreatedAt', 0],
            ['setVerifiedAt', 1796199800],
            ['setVotingStartedAt', null],
            ['setVotingStartedAt', 1796199900],
            ['setVotingStartedAt', 1796200200],
            ['setDecidedAt', 1796199900],
            ['setDecidedAt', 0],
        ];
    }

    #[DataProvider('invalidVoteTimestamps')]
    public function testInvalidVoteTimestamps(
        ?int $timestamp
    ): void {

        $vote = $this->createVote('board1', 'approve');
        $vote->setVotedAt($timestamp);

        $votes = [
            $vote,
            $this->createVote('board2', 'approve'),
        ];

        $this->expectException(\DomainException::class);

        $this->createService(votes: $votes)->preflight(7);
    }

    public static function invalidVoteTimestamps(): array {
        return [
            [null],
            [0],
            [1796199900],
            [1796200200],
        ];
    }

    public function testThreeApprovalsAreInvalid(): void {

        $votes = [
            $this->createVote('board1', 'approve'),
            $this->createVote('board2', 'approve'),
            $this->createVote('board3', 'approve'),
        ];

        $this->expectException(\DomainException::class);

        $this->createService(votes: $votes)->preflight(7);
    }

    public function testVoteAfterMajority(): void {

        $first = $this->createVote('board1', 'approve');
        $first->setVotedAt(1796200010);

        $second = $this->createVote('board2', 'approve');
        $second->setVotedAt(1796200020);

        $third = $this->createVote('board3', 'reject');
        $third->setVotedAt(1796200100);

        $this->expectException(\DomainException::class);

        $this->createService(
            votes: [$first, $second, $third]
        )->preflight(7);
    }

    public function testVoteForDifferentApplication(): void {

        $vote = $this->createVote('board1', 'approve');
        $vote->setApplicationId(99);

        $votes = [
            $vote,
            $this->createVote('board2', 'approve'),
        ];

        $this->expectException(\DomainException::class);

        $this->createService(votes: $votes)->preflight(7);
    }

    public function testRejectionAfterMajorityInSameSecond(): void {

        $votes = [
            $this->createVote('board1', 'approve'),
            $this->createVote('board2', 'approve'),
            $this->createVote('board3', 'reject'),
        ];

        $this->expectException(\DomainException::class);

        $this->createService(votes: $votes)->preflight(7);
    }

    public function testDecisionTimestampMismatch(): void {

        $application = $this->createApplication();
        $application->setDecidedAt(1796200200);

        $this->expectException(\DomainException::class);

        $this->createService($application)->preflight(7);
    }

    public function testMissingVoteId(): void {

        $first = $this->createVote('board1', 'approve');
        $first->setId(null);

        $votes = [
            $first,
            $this->createVote('board2', 'approve'),
        ];

        $this->expectException(\DomainException::class);

        $this->createService(votes: $votes)->preflight(7);
    }

    public function testDuplicateVoteId(): void {

        $first = $this->createVote('board1', 'approve');
        $second = $this->createVote('board2', 'approve');

        $second->setId($first->getId());

        $this->expectException(\DomainException::class);

        $this->createService(
            votes: [$first, $second]
        )->preflight(7);
    }

    public function testUnsortedVotes(): void {

        $votes = [
            $this->createVote('board3', 'approve'),
            $this->createVote('board1', 'reject'),
            $this->createVote('board2', 'approve'),
        ];

        $plan = $this->createService(votes: $votes)
            ->preflight(7);

        self::assertSame(
            ['board2', 'board3'],
            $plan['approvals']
        );

        self::assertSame(
            ['board1'],
            $plan['rejections']
        );
    }

    public function testReversedVoteTimestamps(): void {

        $first = $this->createVote('board1', 'approve');
        $first->setVotedAt(1796200100);

        $second = $this->createVote('board2', 'approve');
        $second->setVotedAt(1796200050);

        $this->expectException(\DomainException::class);

        $this->createService(
            votes: [$first, $second]
        )->preflight(7);
    }

    #[DataProvider('invalidNumericVoteIds')]
    public function testInvalidNumericVoteId(
        int $id
    ): void {

        $first = $this->createVote('board1', 'approve');
        $first->setId($id);

        $second = $this->createVote('board2', 'approve');

        $this->expectException(\DomainException::class);

        $this->createService(
            votes: [$first, $second]
        )->preflight(7);
    }

    public static function invalidNumericVoteIds(): array {
        return [
            [0],
            [-1],
        ];
    }
}
