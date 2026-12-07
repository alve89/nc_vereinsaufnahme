<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class TokenMapper extends QBMapper {

    public function __construct(IDBConnection $db) {
        parent::__construct(
            $db,
            'va_tokens',
            Token::class
        );
    }

    public function findByHash(string $hash): Token {

        $qb = $this->db->getQueryBuilder();

        $qb->select('*')
            ->from($this->getTableName())
            ->where(
                $qb->expr()->eq(
                    'token_hash',
                    $qb->createNamedParameter($hash)
                )
            );

        return $this->findEntity($qb);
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
            ->orderBy('created_at', 'DESC');

        return $this->findEntities($qb);
    }
}
