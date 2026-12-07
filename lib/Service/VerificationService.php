<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use RuntimeException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\AppFramework\Db\DoesNotExistException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Token;
use OCA\Vereinsaufnahme\Db\TokenMapper;

class VerificationService {

    private const TOKEN_LIFETIME = 48 * 60 * 60;

    public function __construct(
        private TokenMapper $tokenMapper,
        private ApplicationMapper $applicationMapper,
        private IDBConnection $db,
        private IGroupManager $groupManager,
        private OperationSettingsService $operationSettings
    ) {
    }

    public function createToken(Application $application): string {

        if ($application->getId() === null) {
            throw new RuntimeException(
                'Der Antrag wurde noch nicht gespeichert.'
            );
        }

        if ($application->getStatus() !==
            Application::STATUS_PENDING_VERIFICATION) {
            throw new RuntimeException(
                'Der Antrag kann nicht verifiziert werden.'
            );
        }

        $rawToken = bin2hex(random_bytes(32));
        $now = time();

        $token = new Token();

        $token->setApplicationId($application->getId());
        $token->setTokenHash(hash('sha256', $rawToken));
        $token->setPurpose(Token::PURPOSE_EMAIL_VERIFICATION);
        $token->setCreatedAt($now);
        $token->setExpiresAt($now + self::TOKEN_LIFETIME);

        $this->tokenMapper->insert($token);

        return $rawToken;
    }

    public function validateToken(string $rawToken): Token {

        if (!preg_match('/\A[a-f0-9]{64}\z/', $rawToken)) {
            throw new RuntimeException(
                'Ungültiger Bestätigungslink.'
            );
        }

        try {

            $token = $this->tokenMapper->findByHash(
                hash('sha256', $rawToken)
            );

        } catch (DoesNotExistException $e) {

            throw new RuntimeException(
                'Ungültiger Bestätigungslink.'
            );
        }

        if ($token->getPurpose() !==
            Token::PURPOSE_EMAIL_VERIFICATION) {
            throw new RuntimeException(
                'Ungültiger Bestätigungslink.'
            );
        }

        if ($token->getUsedAt() !== null) {
            throw new RuntimeException(
                'Dieser Bestätigungslink wurde bereits verwendet.'
            );
        }

        if ($token->getExpiresAt() <= time()) {
            throw new RuntimeException(
                'Dieser Bestätigungslink ist abgelaufen.'
            );
        }

        return $token;
    }

    public function confirm(string $rawToken): Application {

        $token = $this->validateToken($rawToken);

        $group = $this->groupManager->get('Vorstand');

        if ($group === null) {
            throw new RuntimeException(
                'Die Vorstandsgruppe wurde nicht gefunden.'
            );
        }

        $eligibleVoters = [];

        foreach ($group->getUsers() as $user) {
            if ($user->isEnabled()) {
                $eligibleVoters[] = $user->getUID();
            }
        }

        sort($eligibleVoters);

        // Voters and the deciding number are frozen for this application.
        $requiredVotes = $this->operationSettings->requiredVotes();
        $problem = VotingRule::problem($requiredVotes, count($eligibleVoters));

        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        $now = time();

        $this->db->beginTransaction();

        try {

            // Token atomar als verwendet markieren.

            $qb = $this->db->getQueryBuilder();

            $affected = $qb
                ->update('va_tokens')
                ->set(
                    'used_at',
                    $qb->createNamedParameter(
                        $now,
                        IQueryBuilder::PARAM_INT
                    )
                )
                ->where(
                    $qb->expr()->eq(
                        'id',
                        $qb->createNamedParameter(
                            $token->getId(),
                            IQueryBuilder::PARAM_INT
                        )
                    )
                )
                ->andWhere(
                    $qb->expr()->isNull('used_at')
                )
                ->andWhere(
                    $qb->expr()->gt(
                        'expires_at',
                        $qb->createNamedParameter(
                            $now,
                            IQueryBuilder::PARAM_INT
                        )
                    )
                )
                ->executeStatement();

            if ($affected !== 1) {
                throw new RuntimeException(
                    'Der Bestätigungslink ist nicht mehr gültig.'
                );
            }

            // Antrag atomar zur Abstimmung freigeben.

            $qb = $this->db->getQueryBuilder();

            $affected = $qb
                ->update('va_applications')
                ->set(
                    'status',
                    $qb->createNamedParameter(
                        Application::STATUS_PENDING_VOTE
                    )
                )
                ->set(
                    'verified_at',
                    $qb->createNamedParameter(
                        $now,
                        IQueryBuilder::PARAM_INT
                    )
                )
                ->set(
                    'voting_started_at',
                    $qb->createNamedParameter(
                        $now,
                        IQueryBuilder::PARAM_INT
                    )
                )
                ->set(
                    'updated_at',
                    $qb->createNamedParameter(
                        $now,
                        IQueryBuilder::PARAM_INT
                    )
                )
                ->set(
                    'required_votes',
                    $qb->createNamedParameter(
                        $requiredVotes,
                        IQueryBuilder::PARAM_INT
                    )
                )
                ->set(
                    'eligible_voters',
                    $qb->createNamedParameter(
                        json_encode(
                            $eligibleVoters,
                            JSON_THROW_ON_ERROR
                        )
                    )
                )
                ->where(
                    $qb->expr()->eq(
                        'id',
                        $qb->createNamedParameter(
                            $token->getApplicationId(),
                            IQueryBuilder::PARAM_INT
                        )
                    )
                )
                ->andWhere(
                    $qb->expr()->eq(
                        'status',
                        $qb->createNamedParameter(
                            Application::STATUS_PENDING_VERIFICATION
                        )
                    )
                )
                ->executeStatement();

            if ($affected !== 1) {
                throw new RuntimeException(
                    'Der Antrag kann nicht mehr bestätigt werden.'
                );
            }

            $application = $this->applicationMapper->find(
                $token->getApplicationId()
            );

            $this->db->commit();

            return $application;

        } catch (\Throwable $e) {

            $this->db->rollBack();

            throw $e;
        }
    }
}
