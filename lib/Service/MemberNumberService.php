<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCP\IDBConnection;
use OCA\Vereinsbuchhaltung\Service\MemberService;

class MemberNumberService {

    public function __construct(
        private IDBConnection $db,
        private MemberService $memberService,
    ) {
    }

    public function generate(string $joinedAt): string {
        if ($this->db->inTransaction()) {
            throw new \LogicException(
                'Es ist bereits eine Datenbanktransaktion aktiv.'
            );
        }

        $year = $this->validateYear($joinedAt);

        $this->db->beginTransaction();

        try {
            $number = $this->allocateNumber($year);

            $this->db->commit();

            return $number;

        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Allocate a number within a transaction owned by the caller.
     *
     * The caller must commit or roll back the transaction.
     */
    public function generateWithinTransaction(
        string $joinedAt
    ): string {

        if (!$this->db->inTransaction()) {
            throw new \LogicException(
                'Eine aktive Datenbanktransaktion ist erforderlich.'
            );
        }

        return $this->allocateNumber(
            $this->validateYear($joinedAt)
        );
    }

    private function validateYear(string $joinedAt): int {

        $date = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $joinedAt
        );

        if ($date === false ||
            $date->format('Y-m-d') !== $joinedAt) {
            throw new \InvalidArgumentException(
                'Ungültiges Eintrittsdatum.'
            );
        }

        $year = (int)$date->format('Y');

        return $year;
    }

    private function allocateNumber(int $year): string {

        $this->db->executeStatement(
            'INSERT INTO *PREFIX*va_member_seq
                (year, last_number)
             VALUES (?, 0)
             ON DUPLICATE KEY UPDATE
                last_number = last_number',
            [$year]
        );

        $result = $this->db->executeQuery(
            'SELECT last_number
             FROM *PREFIX*va_member_seq
             WHERE year = ?
             FOR UPDATE',
            [$year]
        );

        try {
            $lastNumber = $this->parseCounter($result->fetchOne());
        } finally {
            $result->closeCursor();
        }

        foreach ($this->memberService->findAll() as $member) {
            $number = $member->getMemberNumber();

            if ($number === null) {
                continue;
            }

            if (preg_match(
                '/^' . $year . '-([0-9]+)$/D',
                $number,
                $matches
            )) {
                $lastNumber = max(
                    $lastNumber,
                    $this->parseCounter($matches[1])
                );
            }
        }

        if ($lastNumber === PHP_INT_MAX) {
            throw new \RuntimeException(
                'Mitgliedsnummernzähler ausgeschöpft.'
            );
        }

        $nextNumber = $lastNumber + 1;

        $affectedRows = $this->db->executeStatement(
            'UPDATE *PREFIX*va_member_seq
             SET last_number = ?
             WHERE year = ?',
            [$nextNumber, $year]
        );

        if ($affectedRows !== 1) {
            throw new \RuntimeException(
                'Mitgliedsnummernzähler konnte nicht eindeutig aktualisiert werden.'
            );
        }

        return sprintf(
            '%04d-%04d',
            $year,
            $nextNumber
        );
    }

    private function parseCounter(mixed $value): int {

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (
            !is_string($value) ||
            preg_match('/^[0-9]+$/D', $value) !== 1
        ) {
            throw new \RuntimeException(
                'Ungültiger Mitgliedsnummernzähler.'
            );
        }

        $normalized = ltrim($value, '0');

        if ($normalized === '') {
            return 0;
        }

        $maximum = (string) PHP_INT_MAX;

        if (
            strlen($normalized) > strlen($maximum) ||
            (
                strlen($normalized) === strlen($maximum) &&
                strcmp($normalized, $maximum) > 0
            )
        ) {
            throw new \RuntimeException(
                'Mitgliedsnummernzähler überschreitet den zulässigen Wertebereich.'
            );
        }

        return (int)$normalized;
    }
}
