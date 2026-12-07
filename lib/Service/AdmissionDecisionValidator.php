<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\Vote;
use OCA\Vereinsaufnahme\Db\VoteMapper;

class AdmissionDecisionValidator {

    public function __construct(
        private VoteMapper $voteMapper
    ) {
    }

    /**
     * Validate the persisted admission decision.
     *
     * The caller is responsible for locking the application
     * when validation precedes a database mutation.
     */
    public function validate(
        Application $application,
        int $applicationId
    ): array {

        if (
            $applicationId <= 0 ||
            $application->getId() !== $applicationId
        ) {
            throw new \DomainException(
                'Ungültige Antrags-ID.'
            );
        }

        if (!in_array(
            $application->getStatus(),
            [
                Application::STATUS_APPROVED,
                Application::STATUS_PROCESSING,
            ],
            true
        )) {
            throw new \DomainException(
                'Der Antrag wurde nicht genehmigt.'
            );
        }

        if ($application->getDecidedAt() === null) {
            throw new \DomainException(
                'Das Entscheidungsdatum fehlt.'
            );
        }

        $eligibleVoters = json_decode(
            $application->getEligibleVoters() ?? '[]',
            false,
            512,
            JSON_THROW_ON_ERROR
        );

        $eligibleVoters = VotingRule::voters($eligibleVoters);
        $requiredVotes = (int)$application->getRequiredVotes();

        if (
            $eligibleVoters === null ||
            !VotingRule::isValid($requiredVotes, count($eligibleVoters))
        ) {
            throw new \DomainException(
                'Ungültige Liste der Stimmberechtigten.'
            );
        }

        if ($application->getVerifiedAt() === null) {
            throw new \DomainException(
                'Die E-Mail-Adresse wurde nicht bestätigt.'
            );
        }

        $createdAt = $application->getCreatedAt();
        $verifiedAt = $application->getVerifiedAt();
        $votingStartedAt = $application->getVotingStartedAt();
        $decidedAt = $application->getDecidedAt();

        if (
            $createdAt === null ||
            $createdAt <= 0 ||
            $verifiedAt < $createdAt ||
            $votingStartedAt === null ||
            $votingStartedAt < $verifiedAt ||
            $decidedAt < $votingStartedAt
        ) {
            throw new \DomainException(
                'Ungültige Zeitstempel des Antrags.'
            );
        }

        $approvalTimes = [];
        $rejectionTimes = [];

        $approvals = [];
        $rejections = [];
        $seen = [];

        $votes = $this->voteMapper->findByApplication(
            $applicationId
        );

        $seenVoteIds = [];

        foreach ($votes as $vote) {
            $voteId = $vote->getId();

            if (
                $voteId === null ||
                $voteId <= 0 ||
                isset($seenVoteIds[$voteId])
            ) {
                throw new \DomainException(
                    'Ungültige oder doppelte Stimm-ID.'
                );
            }

            $seenVoteIds[$voteId] = true;
        }

        usort(
            $votes,
            static fn (Vote $a, Vote $b): int =>
                $a->getId() <=> $b->getId()
        );

        $previousVotedAt = null;

        foreach ($votes as $vote) {

            if (VotingRule::outcome(
                count($approvals),
                count($rejections),
                $requiredVotes,
                count($eligibleVoters)
            ) !== null) {
                throw new \DomainException(
                    'Stimmabgabe nach Abschluss der Abstimmung.'
                );
            }
            if ($vote->getApplicationId() !== $applicationId) {
                throw new \DomainException(
                    'Die Stimme gehört zu einem anderen Antrag.'
                );
            }

            $votedAt = $vote->getVotedAt();

            if (
                $votedAt === null ||
                $votedAt < $votingStartedAt ||
                $votedAt > $decidedAt
            ) {
                throw new \DomainException(
                    'Ungültiger Zeitpunkt der Stimmabgabe.'
                );
            }

            if (
                $previousVotedAt !== null &&
                $votedAt < $previousVotedAt
            ) {
                throw new \DomainException(
                    'Die zeitliche Reihenfolge der Stimmen ist ungültig.'
                );
            }

            $previousVotedAt = $votedAt;

            $uid = $vote->getVoterUid();

            if (
                !in_array($uid, $eligibleVoters, true) ||
                isset($seen[$uid])
            ) {
                throw new \DomainException(
                    'Ungültige oder doppelte Stimme.'
                );
            }

            $seen[$uid] = true;

            switch ($vote->getDecision()) {

                case Vote::DECISION_APPROVE:
                    $approvals[] = $uid;
                    $approvalTimes[] = $votedAt;
                    break;

                case Vote::DECISION_REJECT:
                    $rejections[] = $uid;
                    $rejectionTimes[] = $votedAt;
                    break;

                default:
                    throw new \DomainException(
                        'Unbekannte Abstimmungsentscheidung.'
                    );
            }
        }

        if (
            count($approvals) !== $requiredVotes ||
            VotingRule::outcome(count($approvals), count($rejections), $requiredVotes, count($eligibleVoters)) !== VotingRule::APPROVED
        ) {
            throw new \DomainException(
                'Keine gültige Aufnahmeentscheidung.'
            );
        }

        $majorityReachedAt = max($approvalTimes);

        if ($majorityReachedAt !== $decidedAt) {
            throw new \DomainException(
                'Der Entscheidungszeitpunkt stimmt nicht mit der Mehrheitsentscheidung überein.'
            );
        }

        foreach ($rejectionTimes as $rejectedAt) {
            if ($rejectedAt > $majorityReachedAt) {
                throw new \DomainException(
                    'Stimmabgabe nach Abschluss der Abstimmung.'
                );
            }
        }

        return [
            'approvals' => $approvals,
            'rejections' => $rejections,
        ];
    }
}
