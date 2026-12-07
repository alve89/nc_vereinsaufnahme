<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\Db\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Deletes applications whose e-mail address was never confirmed, after
 * a retention period set by an administrator (off by default).
 *
 * Only untouched applications are deleted (same conditions as the manual
 * deletion in test mode), never one with a still valid confirmation link.
 * Each deletion runs in its own transaction under the submission lock of
 * the e-mail address.
 */
class UnverifiedApplicationPurger {

    public const APP_ID = 'vereinsaufnahme';
    public const DAYS_KEY = 'unverified_retention_days';

    public const MIN_DAYS = 3;
    public const MAX_DAYS = 365;

    /** Per run; the rest follows in the next run. */
    public const BATCH_SIZE = 100;

    public function __construct(
        private IConfig $config,
        private IDBConnection $db,
        private ITimeFactory $time,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int|null days, null if switched off
     */
    public function getDays(): ?int {

        $raw = $this->config->getAppValue(self::APP_ID, self::DAYS_KEY, '');

        if (!preg_match('/\A[0-9]+\z/', $raw)) {
            return null;
        }

        $days = (int)$raw;

        return $days >= self::MIN_DAYS && $days <= self::MAX_DAYS
            ? $days
            : null;
    }

    /**
     * @param int|null $days null switches the deletion off
     *
     * @throws DomainException outside the allowed range, nothing changed
     */
    public function setDays(?int $days): void {

        if ($days === null) {
            $this->config->setAppValue(self::APP_ID, self::DAYS_KEY, '');

            return;
        }

        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new DomainException(
                'Die Frist muss zwischen ' . self::MIN_DAYS . ' und '
                . self::MAX_DAYS . ' Tagen liegen.'
            );
        }

        $this->config->setAppValue(self::APP_ID, self::DAYS_KEY, (string)$days);
    }

    /**
     * Number of applications the next run would delete (at most a few
     * hundred are expected, so no limit here).
     */
    public function countDue(): int {

        $days = $this->getDays();

        if ($days === null) {
            return 0;
        }

        return count($this->findCandidates($days, null));
    }

    /**
     * @return int number of deleted applications
     */
    public function purge(): int {

        $days = $this->getDays();

        if ($days === null) {
            return 0;
        }

        $deleted = 0;
        $failed = 0;

        foreach ($this->findCandidates($days, self::BATCH_SIZE) as $candidate) {
            try {
                if ($this->deleteOne($candidate['id'], $candidate['email'], $days)) {
                    $deleted++;
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->logger->error(
                    'Löschen eines unbestätigten Mitgliedsantrags fehlgeschlagen.',
                    [
                        'app' => self::APP_ID,
                        'applicationId' => $candidate['id'],
                        'exceptionClass' => get_class($e),
                    ]
                );
            }
        }

        if ($deleted > 0 || $failed > 0) {
            $this->logger->info(
                'Unbestätigte Mitgliedsanträge nach Ablauf der Frist gelöscht.',
                [
                    'app' => self::APP_ID,
                    'deleted' => $deleted,
                    'failed' => $failed,
                    'retentionDays' => $days,
                ]
            );
        }

        return $deleted;
    }

    /**
     * @return list<array{id: int, email: string}>
     */
    private function findCandidates(int $days, ?int $limit): array {

        $sql = 'SELECT id, email FROM *PREFIX*va_applications
                WHERE status = ?
                AND verified_at IS NULL
                AND created_at < ?
                ORDER BY id ASC';

        if ($limit !== null) {
            $sql .= ' LIMIT ' . $limit;
        }

        $result = $this->db->executeQuery(
            $sql,
            [Application::STATUS_PENDING_VERIFICATION, $this->cutoff($days)]
        );
        $rows = $result->fetchAll();
        $result->closeCursor();

        return array_map(
            static fn (array $row): array => [
                'id' => (int)$row['id'],
                'email' => (string)$row['email'],
            ],
            $rows
        );
    }

    private function deleteOne(int $id, string $email, int $days): bool {

        $emailHash = hash('sha256', $email);
        $now = $this->time->getTime();

        $this->db->beginTransaction();

        try {

            // Same lock as a new submission with this address.
            $this->db->executeStatement(
                'INSERT INTO *PREFIX*va_submission_locks
                 (email_hash) VALUES (?)
                 ON DUPLICATE KEY UPDATE email_hash = email_hash',
                [$emailHash]
            );

            // All conditions again, now under the lock.
            $affected = $this->db->executeStatement(
                'DELETE FROM *PREFIX*va_applications
                 WHERE id = ?
                 AND status = ?
                 AND verified_at IS NULL
                 AND created_at < ?
                 AND member_id IS NULL
                 AND nc_user_id IS NULL
                 AND integration_step IS NULL
                 AND processing_started_at IS NULL
                 AND processing_attempts = 0
                 AND NOT EXISTS (
                     SELECT 1 FROM *PREFIX*va_tokens
                     WHERE application_id = ?
                     AND used_at IS NULL
                     AND expires_at > ?
                 )',
                [
                    $id,
                    Application::STATUS_PENDING_VERIFICATION,
                    $this->cutoff($days),
                    $id,
                    $now,
                ]
            );

            if ($affected === 1) {
                foreach (['va_tokens', 'va_votes'] as $table) {
                    $this->db->executeStatement(
                        'DELETE FROM *PREFIX*' . $table . ' WHERE application_id = ?',
                        [$id]
                    );
                }
            }

            $this->db->executeStatement(
                'DELETE FROM *PREFIX*va_submission_locks WHERE email_hash = ?',
                [$emailHash]
            );

            $this->db->commit();

        } catch (\Throwable $e) {
            $this->db->rollBack();

            throw $e;
        }

        return $affected === 1;
    }

    private function cutoff(int $days): int {
        return $this->time->getTime() - $days * 86400;
    }
}
