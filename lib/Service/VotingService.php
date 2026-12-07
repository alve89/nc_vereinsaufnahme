<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Vote;
use OCA\Vereinsaufnahme\Db\VoteMapper;

class VotingService {

    public function __construct(
        private IDBConnection $db,
        private IConfig $config,
        private IGroupManager $groupManager,
        private IUserSession $userSession,
        private ApplicationMapper $applicationMapper,
        private VoteMapper $voteMapper,
        private NotificationService $notificationService,
        private LoggerInterface $logger,
        private AdmissionStarter $admissionStarter
    ) {
    }

    public function castVote(
        int $applicationId,
        string $decision
    ): Application {

        $user = $this->userSession->getUser();

        if (
            $user === null ||
            !$user->isEnabled() ||
            !$this->groupManager->isInGroup(
                $user->getUID(),
                'Vorstand'
            )
        ) {
            throw new DomainException(
                'Du bist nicht stimmberechtigt.'
            );
        }

        $uid = $user->getUID();

        $testMode = $this->config->getAppValue(
            'vereinsaufnahme',
            'test_mode',
            'no'
        ) === 'yes';

        if (
            !$testMode &&
            $this->userSession->getImpersonatingUserID() !== null
        ) {
            throw new DomainException(
                'Eine Stimmabgabe während der Benutzernachahmung ist nicht erlaubt.'
            );
        }

        if (!in_array(
            $decision,
            [
                Vote::DECISION_APPROVE,
                Vote::DECISION_REJECT,
            ],
            true
        )) {
            throw new DomainException(
                'Ungültige Entscheidung.'
            );
        }

        $this->db->beginTransaction();

        try {

            // Antrag exklusiv sperren.

            $result = $this->db->executeQuery(
                'SELECT id FROM *PREFIX*va_applications
                 WHERE id = ? FOR UPDATE',
                [$applicationId]
            );

            try {
                $lockedId = $result->fetchOne();
            } finally {
                $result->closeCursor();
            }

            if ($lockedId === false || $lockedId === null) {
                throw new DomainException(
                    'Der Antrag wurde nicht gefunden.'
                );
            }

            $application = $this->applicationMapper->find(
                $applicationId
            );

            if (
                $application->getStatus() !==
                Application::STATUS_PENDING_VOTE
            ) {
                throw new DomainException(
                    'Die Abstimmung ist nicht geöffnet.'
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
                throw new DomainException(
                    'Die Liste der Stimmberechtigten ist ungültig.'
                );
            }

            if (!in_array($uid, $eligibleVoters, true)) {
                throw new DomainException(
                    'Du bist für diesen Antrag nicht stimmberechtigt.'
                );
            }

            $now = time();

            $createdAt = $application->getCreatedAt();
            $verifiedAt = $application->getVerifiedAt();
            $votingStartedAt = $application->getVotingStartedAt();

            if (
                $application->getId() !== $applicationId ||
                $createdAt === null ||
                $createdAt <= 0 ||
                $verifiedAt === null ||
                $verifiedAt < $createdAt ||
                $votingStartedAt === null ||
                $votingStartedAt < $verifiedAt ||
                $votingStartedAt > $now ||
                $application->getDecidedAt() !== null
            ) {
                throw new DomainException(
                    'Der gespeicherte Antragsstand ist ungültig.'
                );
            }

            $votes = $this->voteMapper->findByApplication(
                $applicationId
            );

            $approvals = 0;
            $rejections = 0;
            $seen = [];
            $seenIds = [];
            $previousVotedAt = $votingStartedAt;

            usort(
                $votes,
                static fn (Vote $a, Vote $b): int =>
                    $a->getId() <=> $b->getId()
            );

            foreach ($votes as $existingVote) {

                $voteId = $existingVote->getId();
                $votedAt = $existingVote->getVotedAt();

                if (
                    $voteId === null ||
                    $voteId <= 0 ||
                    isset($seenIds[$voteId]) ||
                    $existingVote->getApplicationId() !== $applicationId ||
                    $votedAt === null ||
                    $votedAt < $previousVotedAt ||
                    $votedAt > $now
                ) {
                    throw new DomainException(
                        'Die gespeicherte Stimme ist ungültig.'
                    );
                }

                $seenIds[$voteId] = true;
                $previousVotedAt = $votedAt;

                $voterUid = $existingVote->getVoterUid();

                if (
                    !in_array($voterUid, $eligibleVoters, true) ||
                    isset($seen[$voterUid])
                ) {
                    throw new DomainException(
                        'Der gespeicherte Abstimmungsstand ist ungültig.'
                    );
                }

                $seen[$voterUid] = true;

                if ($voterUid === $uid) {
                    throw new DomainException(
                        'Du hast bereits verbindlich abgestimmt.'
                    );
                }

                if (
                    $existingVote->getDecision() ===
                    Vote::DECISION_APPROVE
                ) {
                    $approvals++;
                } elseif (
                    $existingVote->getDecision() ===
                    Vote::DECISION_REJECT
                ) {
                    $rejections++;
                } else {
                    throw new DomainException(
                        'Ungültige gespeicherte Stimme.'
                    );
                }
            }

            if (VotingRule::outcome($approvals, $rejections, $requiredVotes, count($eligibleVoters)) !== null) {
                throw new DomainException(
                    'Die Abstimmung ist bereits entschieden.'
                );
            }

            // Verbindliche Stimme speichern.

            $vote = new Vote();

            $vote->setApplicationId($applicationId);
            $vote->setVoterUid($uid);
            $vote->setDecision($decision);
            $vote->setVotedAt($now);

            $this->voteMapper->insert($vote);

            if ($decision === Vote::DECISION_APPROVE) {
                $approvals++;
            } else {
                $rejections++;
            }

            // Beschluss ermitteln.

            $outcome = VotingRule::outcome($approvals, $rejections, $requiredVotes, count($eligibleVoters));

            if ($outcome === VotingRule::APPROVED) {

                $application->setStatus(
                    Application::STATUS_APPROVED
                );

                $application->setDecidedAt($now);

            } elseif ($outcome === VotingRule::REJECTED) {

                $application->setStatus(
                    Application::STATUS_REJECTED
                );

                $application->setDecidedAt($now);
            }

            $application->setUpdatedAt($now);

            $this->applicationMapper->update($application);

            $this->db->commit();

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }

        // Benachrichtigungen erst nach erfolgreichem Commit.

        $this->processNotifications(
            $application,
            $uid
        );

        // Admission only after the committed decision and only while
        // automatic admission is enabled; runs directly, never throws.
        if ($application->getStatus() === Application::STATUS_APPROVED) {
            $this->admissionStarter->start($applicationId);
        }

        return $application;
    }

    private function processNotifications(
        Application $application,
        string $uid
    ): void {

        $id = $application->getId();
        $status = $application->getStatus();

        $event = match ($status) {

            Application::STATUS_APPROVED =>
                NotificationService::EVENT_APPROVED,

            Application::STATUS_REJECTED =>
                NotificationService::EVENT_REJECTED,

            default => null,
        };

        try {

            $this->notificationService->clearPending(
                $id,
                $event === null ? $uid : null
            );

        } catch (\Throwable $e) {

            $this->logger->error(
                'Abstimmungshinweise konnten nicht entfernt werden.',
                [
                    'app' => 'vereinsaufnahme',
                    'applicationId' => $id,
                    'exceptionClass' => get_class($e),
                ]
            );
        }

        if ($event !== null) {

            try {

                $this->notificationService->notifyBoard(
                    $application,
                    $event
                );

            } catch (\Throwable $e) {

                $this->logger->error(
                    'Beschlussbenachrichtigung fehlgeschlagen.',
                    [
                        'app' => 'vereinsaufnahme',
                        'applicationId' => $id,
                        'exceptionClass' => get_class($e),
                    ]
                );
            }
        }
    }
}
