<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class ApplicationMapper extends QBMapper {

    public function __construct(IDBConnection $db) {
        parent::__construct(
            $db,
            'va_applications',
            Application::class
        );
    }

    public function find(int $id): Application {

        $qb = $this->db->getQueryBuilder();

        $qb->select('*')
            ->from($this->getTableName())
            ->where(
                $qb->expr()->eq(
                    'id',
                    $qb->createNamedParameter(
                        $id,
                        IQueryBuilder::PARAM_INT
                    )
                )
            );

        return $this->findEntity($qb);
    }

    public function findAll(): array {

        $qb = $this->db->getQueryBuilder();

        $qb->select('*')
            ->from($this->getTableName())
            ->orderBy('created_at', 'DESC');

        return $this->findEntities($qb);
    }

    public function findByStatus(string $status): array {

        $qb = $this->db->getQueryBuilder();

        $qb->select('*')
            ->from($this->getTableName())
            ->where(
                $qb->expr()->eq(
                    'status',
                    $qb->createNamedParameter($status)
                )
            )
            ->orderBy('created_at', 'DESC');

        return $this->findEntities($qb);
    }

    public function findByEmail(string $email): array {

        $qb = $this->db->getQueryBuilder();

        $qb->select('*')
            ->from($this->getTableName())
            ->where(
                $qb->expr()->eq(
                    'email',
                    $qb->createNamedParameter($email)
                )
            )
            ->orderBy('created_at', 'DESC');

        return $this->findEntities($qb);
    }
}
