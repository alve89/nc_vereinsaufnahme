<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use DomainException;
use OCA\Vereinsaufnahme\BackgroundJob\ProcessAdmissionJob;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsbuchhaltung\Service\ReimbursementDraftCleaner;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Deletes test applications (submitted in test mode) together with
 * everything that belongs to them: the account the admission created and
 * all data of the member in vereinsbuchhaltung ({@see TestMemberDataService}),
 * including mandates, claims, invoices, debits, bookings and their files.
 * Only while test mode is on.
 *
 * vereinsbuchhaltung offers no way to delete such a member, so its rows
 * are deleted directly; the administrator explicitly allowed this for
 * test data only (04.12.2026) and decided that everything linked to a
 * test record goes (06.12.2026). Accounts are deleted only if the
 * admission created them, never for admin or board members.
 */
class TestDataCleanupService {

    public const PROTECTED_GROUPS = ['admin', 'Vorstand'];

    public const SHARED_BOOKING = 'Eine Buchung des Testdatensatzes bucht auch Daten, die nicht zum Test gehören.';

    public function __construct(
        private IConfig $config,
        private IDBConnection $db,
        private IUserManager $userManager,
        private IGroupManager $groupManager,
        private NotificationService $notificationService,
        private LoggerInterface $logger,
        private TestMemberDataService $memberData,
        private ReimbursementDraftCleaner $reimbursementDrafts,
        private IJobList $jobList,
    ) {
    }

    public function isTestMode(): bool {
        return $this->config->getAppValue('vereinsaufnahme', 'test_mode', 'no') === 'yes';
    }

    /**
     * What a cleanup would do now.
     *
     * @return list<array{id: int, memberId: ?int, account: ?string, blocked: ?string}>
     */
    public function preview(?string $actorUid = null): array {

        $plans = [];

        foreach ($this->findTestApplications() as $row) {
            $plans[] = $this->plan($row, $actorUid);
        }

        return $plans;
    }

    /**
     * @return array{applications: int, members: int, accounts: int, skipped: array<int, string>}
     *
     * @throws DomainException while test mode is off
     */
    public function cleanup(string $actorUid): array {

        if (!$this->isTestMode()) {
            throw new DomainException('Testdaten können nur im Testmodus gelöscht werden.');
        }

        $result = ['applications' => 0, 'members' => 0, 'accounts' => 0, 'skipped' => []];

        foreach ($this->findTestApplications() as $row) {

            $plan = $this->plan($row, $actorUid);
            $id = $plan['id'];

            if ($plan['blocked'] !== null) {
                $result['skipped'][$id] = $plan['blocked'];
                continue;
            }

            // Account first: if that fails, nothing else is deleted and a
            // later run starts over; a missing account is skipped then.
            if ($plan['account'] !== null) {
                $user = $this->userManager->get($plan['account']);

                try {
                    $deleted = $user !== null && $user->delete();
                } catch (\Throwable $e) {
                    $deleted = false;
                }

                if (!$deleted) {
                    $result['skipped'][$id] = 'Das Konto konnte nicht gelöscht werden.';
                    $this->logFailure($id, 'account');
                    continue;
                }

                $result['accounts']++;
            }

            try {
                if ($plan['memberId'] !== null) {
                    // Private drafts of the member; vereinsbuchhaltung runs
                    // its own transaction, so before ours.
                    $this->reimbursementDrafts->deleteAllForMember($plan['memberId']);
                }
                [$memberDeleted, $files] = $this->deleteRows($id, $plan['memberId'], $plan['account']);
            } catch (TestDataBlockedException $e) {
                $result['skipped'][$id] = $e->getMessage();
                $this->logFailure($id, 'blocked');
                continue;
            } catch (\Throwable $e) {
                $result['skipped'][$id] = 'Antrag und Mitglied konnten nicht gelöscht werden.';
                $this->logFailure($id, get_class($e));
                continue;
            }

            if ($files !== null && $this->memberData->deleteFiles($files) > 0) {
                $this->logFailure($id, 'files');
            }

            try {
                $this->jobList->remove(ProcessAdmissionJob::class, ['applicationId' => $id]);
            } catch (\Throwable $e) {
                $this->logFailure($id, 'job');
            }

            $result['applications']++;
            $result['members'] += $memberDeleted ? 1 : 0;

            $this->notificationService->clearAll($id);
        }

        $this->logger->info(
            'Testdaten der Vereinsaufnahme gelöscht.',
            [
                'app' => 'vereinsaufnahme',
                'actor' => $actorUid,
                'applications' => $result['applications'],
                'members' => $result['members'],
                'accounts' => $result['accounts'],
                'skipped' => array_keys($result['skipped']),
            ]
        );

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findTestApplications(): array {

        $result = $this->db->executeQuery(
            'SELECT id, status, member_id, member_number, nc_user_id,
                    account_action, processing_error
             FROM *PREFIX*va_applications
             WHERE test_application = 1
             ORDER BY id ASC'
        );
        $rows = $result->fetchAll();
        $result->closeCursor();

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, memberId: ?int, account: ?string, blocked: ?string}
     */
    private function plan(array $row, ?string $actorUid): array {

        $id = (int)$row['id'];
        $plan = ['id' => $id, 'memberId' => null, 'account' => null, 'blocked' => null];

        if (
            $row['status'] === Application::STATUS_PROCESSING &&
            ($row['processing_error'] ?? null) === null
        ) {
            $plan['blocked'] = 'Die Aufnahme läuft gerade.';
            return $plan;
        }

        if ($row['member_id'] !== null) {
            $memberId = (int)$row['member_id'];
            $member = $this->fetchOne(
                'SELECT id, member_number FROM *PREFIX*vbh_members WHERE id = ?',
                [$memberId]
            );

            if ($member !== null) {
                if (
                    $row['member_number'] !== null &&
                    $member['member_number'] !== $row['member_number']
                ) {
                    $plan['blocked'] = 'Die Mitgliedsnummer passt nicht zum Antrag.';
                    return $plan;
                }

                if ($this->memberData->sharedBookings($this->memberData->collect($memberId)) > 0) {
                    $plan['blocked'] = self::SHARED_BOOKING;
                    return $plan;
                }

                $plan['memberId'] = $memberId;
            }
        }

        $uid = $row['nc_user_id'];

        if (
            is_string($uid) && $uid !== '' &&
            $row['account_action'] === 'create_new' &&
            $uid !== $actorUid &&
            $this->userManager->userExists($uid)
        ) {
            foreach (self::PROTECTED_GROUPS as $group) {
                if ($this->groupManager->isInGroup($uid, $group)) {
                    $plan['blocked'] = 'Das Konto gehört zur Gruppe „' . $group . '“.';
                    return $plan;
                }
            }

            $plan['account'] = $uid;
        }

        return $plan;
    }

    /**
     * @return array{0: bool, 1: ?array<string, mixed>} whether a member was
     *         deleted, and the files to delete after the commit
     */
    private function deleteRows(int $applicationId, ?int $memberId, ?string $testAccount): array {

        $this->db->beginTransaction();

        try {

            $memberDeleted = false;
            $files = null;

            if ($memberId !== null || $testAccount !== null) {
                // Collected under the transaction: nothing added meanwhile
                // is left behind. Without a member only the traces of the
                // account go (member 0 does not exist).
                $data = $this->memberData->collect($memberId ?? 0);
                if ($this->memberData->sharedBookings($data) > 0) {
                    throw new TestDataBlockedException(self::SHARED_BOOKING);
                }
                $memberDeleted = $data['vbh_members'] !== [];
                $files = $this->memberData->delete($data, $testAccount)['files'];
            }

            foreach (['va_votes', 'va_tokens'] as $table) {
                $this->db->executeStatement(
                    'DELETE FROM *PREFIX*' . $table . ' WHERE application_id = ?',
                    [$applicationId]
                );
            }

            $deleted = $this->db->executeStatement(
                'DELETE FROM *PREFIX*va_applications WHERE id = ? AND test_application = 1',
                [$applicationId]
            );

            if ($deleted !== 1) {
                throw new DomainException('Application changed meanwhile.');
            }

            $this->db->commit();

        } catch (\Throwable $e) {
            $this->db->rollBack();

            throw $e;
        }

        return [$memberDeleted, $files];
    }

    private function fetchOne(string $sql, array $params): ?array {

        $result = $this->db->executeQuery($sql, $params);
        $row = $result->fetch();
        $result->closeCursor();

        return $row === false ? null : $row;
    }

    private function logFailure(int $applicationId, string $what): void {
        $this->logger->error(
            'Löschen von Testdaten fehlgeschlagen.',
            ['app' => 'vereinsaufnahme', 'applicationId' => $applicationId, 'failed' => $what]
        );
    }
}
