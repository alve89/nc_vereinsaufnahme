<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class VoteMapper extends QBMapper {

    public function __construct(IDBConnection $db) {
        parent::__construct(
            $db,
            'va_votes',
            Vote::class
        );
    }

    public function findByApplication(int $applicationId): array {

        $qb = $this->db->getQueryBuilder();

        $qb->select('*')
            ->from($this->getTableName())
            ->where(
                $qb->expr()->eq(
                    'application_id',
                    $qb->createNamedParameter(
                        $applicationId,
                        IQueryBuilder::PARAM_INT
                    )
                )
            )
            ->orderBy('id', 'ASC');

        return $this->findEntities($qb);
    }

    public function findByVoter(
        int $applicationId,
        string $voterUid
    ): Vote {

        $qb = $this->db->getQueryBuilder();

        $qb->select('*')
            ->from($this->getTableName())
            ->where(
                $qb->expr()->eq(
                    'application_id',
                    $qb->createNamedParameter(
                        $applicationId,
                        IQueryBuilder::PARAM_INT
                    )
                )
            )
            ->andWhere(
                $qb->expr()->eq(
                    'voter_uid',
                    $qb->createNamedParameter($voterUid)
                )
            );

        return $this->findEntity($qb);
    }

    public function countByDecision(
        int $applicationId,
        string $decision
    ): int {

        $qb = $this->db->getQueryBuilder();

        $qb->selectAlias(
                $qb->createFunction('COUNT(*)'),
                'vote_count'
            )
            ->from($this->getTableName())
            ->where(
                $qb->expr()->eq(
                    'application_id',
                    $qb->createNamedParameter(
                        $applicationId,
                        IQueryBuilder::PARAM_INT
                    )
                )
            )
            ->andWhere(
                $qb->expr()->eq(
                    'decision',
                    $qb->createNamedParameter($decision)
                )
            );

        $result = $qb->executeQuery();

        try {
            return (int) $result->fetchOne();
        } finally {
            $result->closeCursor();
        }
    }
}
