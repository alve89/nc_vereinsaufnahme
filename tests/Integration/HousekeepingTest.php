<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Integration;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\TestDataCleanupService;
use OCA\Vereinsaufnahme\Service\UnverifiedApplicationPurger;
use OCA\Vereinsbuchhaltung\Service\MandateDocumentService;
use OCP\Files\AppData\IAppDataFactory;
use OCP\IConfig;
use OCP\IUserManager;

/**
 * Retention of unconfirmed applications and the cleanup button: every
 * bookkeeping record of a test member goes with it.
 */
final class HousekeepingTest extends IntegrationTestCase {

    protected function tearDown(): void {
        self::get(UnverifiedApplicationPurger::class)->setDays(null);
        parent::tearDown();
    }

    public function testOldUnconfirmedApplicationsArePurged(): void {

        $old = $this->submit();
        $recent = $this->submit();
        $confirmed = $this->submit();
        $this->confirm($confirmed['token']);

        // Four days old, links expired.
        foreach ([$old['id'], $confirmed['id']] as $id) {
            self::db()->executeStatement(
                'UPDATE *PREFIX*va_applications SET created_at = ? WHERE id = ?',
                [time() - 4 * 86400, $id]
            );
            self::db()->executeStatement(
                'UPDATE *PREFIX*va_tokens SET expires_at = ? WHERE application_id = ?',
                [time() - 2 * 86400, $id]
            );
        }

        $purger = self::get(UnverifiedApplicationPurger::class);

        // Switched off: nothing happens.
        $purger->setDays(null);
        self::assertSame(0, $purger->purge());

        $purger->setDays(3);
        self::assertSame(1, $purger->countDue());
        self::assertSame(1, $purger->purge());

        self::assertSame([], self::rows('SELECT id FROM *PREFIX*va_applications WHERE id = ?', [$old['id']]));
        self::assertSame([], self::rows('SELECT id FROM *PREFIX*va_tokens WHERE application_id = ?', [$old['id']]));
        self::assertSame(Application::STATUS_PENDING_VERIFICATION, self::application($recent['id'])->getStatus());
        self::assertSame(Application::STATUS_PENDING_VOTE, self::application($confirmed['id'])->getStatus());

        // Repeated run: nothing left to do.
        self::assertSame(0, $purger->purge());
    }

    public function testCleanupDeletesMandateAndAllItsTraces(): void {

        $submitted = $this->approvedApplication(true);
        $a = self::application($submitted['id']);
        self::assertSame(Application::STATUS_COMPLETED, $a->getStatus());
        $uid = (string)$a->getNcUserId();

        // The new member grants a mandate in the bookkeeping self-service.
        $mandateId = $this->insertMandate((int)$a->getMemberId());
        $now = (new \DateTimeImmutable())->format('c');
        self::db()->executeStatement(
            'INSERT INTO *PREFIX*vbh_mandate_events (mandate_id, actor_type, actor_uid, message, created_at) VALUES (?, ?, ?, ?, ?)',
            [$mandateId, 'member', $uid, 'SEPA-Mandat angelegt', $now]
        );
        self::db()->executeStatement(
            'INSERT INTO *PREFIX*vbh_mandate_activation_tokens (mandate_id, selector, validator_hash, email, created_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$mandateId, bin2hex(random_bytes(6)), hash('sha256', 'x'), 'it@example.invalid', $now, $now]
        );
        self::db()->executeStatement(
            'INSERT INTO *PREFIX*vbh_audit_log (ts, user_id, action, object_type, object_id) VALUES (?, ?, ?, ?, ?)',
            [$now, $uid, 'SEPA-Mandat angelegt (elektronisch)', 'mandate', $mandateId]
        );
        $documents = self::get(MandateDocumentService::class);
        $documents->storeInAppData($mandateId, '%PDF-1.4 integration test');
        self::db()->executeStatement(
            'UPDATE *PREFIX*vbh_mandates SET document_file_id = 0 WHERE id = ?',
            [$mandateId]
        );

        $cleanup = self::get(TestDataCleanupService::class);
        self::assertSame(
            [['id' => $submitted['id'], 'memberId' => $a->getMemberId(), 'account' => $uid, 'blocked' => null]],
            $cleanup->preview(self::ADMIN)
        );

        $result = $cleanup->cleanup(self::ADMIN);

        self::assertSame(['applications' => 1, 'members' => 1, 'accounts' => 1, 'skipped' => []], $result);
        foreach (['vbh_mandate_events', 'vbh_mandate_activation_tokens', 'vbh_mandate_amendments'] as $table) {
            self::assertSame([], self::rows('SELECT id FROM *PREFIX*' . $table . ' WHERE mandate_id = ?', [$mandateId]), $table);
        }
        self::assertSame([], self::rows('SELECT id FROM *PREFIX*vbh_mandates WHERE id = ?', [$mandateId]));
        self::assertSame([], self::rows(
            'SELECT id FROM *PREFIX*vbh_audit_log WHERE object_type = ? AND object_id = ?',
            ['mandate', $mandateId]
        ));
        self::assertSame([], self::members((string)$a->getMemberNumber()));
        self::assertNull(self::get(IUserManager::class)->get($uid));
        self::assertFalse($this->proofExists($mandateId));
    }

    /**
     * One row in every table that can belong to a member, several only
     * reachable through others (fee claim via returned debit, booking via
     * donation, credit note via invoice). All of it goes; bank statement
     * lines stay unbooked, and data of another member stays untouched.
     */
    public function testCleanupDeletesEverythingLinkedToTheTestMember(): void {

        $submitted = $this->approvedApplication(true);
        $a = self::application($submitted['id']);
        $m = (int)$a->getMemberId();
        $uid = (string)$a->getNcUserId();
        $now = (new \DateTimeImmutable())->format('c');
        $day = (new \DateTimeImmutable())->format('Y-m-d');

        $t = [];
        $add = function (string $table, array $values) use (&$t): int {
            $id = $this->insert($table, $values);
            $t[$table][] = $id;

            return $id;
        };
        $journal = fn () => $add('vbh_journal', ['user_id' => self::ADMIN, 'date' => $day, 'created_at' => date('Y-m-d H:i:s')]);
        $claim = fn (array $v) => $add('vbh_open_items', $v + ['debtor' => 'Integrationstest', 'amount_cents' => 100, 'created_at' => $now]);
        $audit = fn (string $type, int $id, string $user = self::ADMIN) =>
            $add('vbh_audit_log', ['ts' => $now, 'user_id' => $user, 'action' => 'IT', 'object_type' => $type, 'object_id' => $id]);

        // Another member, not a test record.
        $other = $this->insert('vbh_members', ['joined_at' => $day, 'created_at' => $now]);
        $otherClaim = $this->insert('vbh_open_items', ['debtor' => 'Echt', 'amount_cents' => 1, 'created_at' => $now, 'member_id' => $other]);
        $otherAudit = $this->insert('vbh_audit_log', ['ts' => $now, 'user_id' => self::ADMIN, 'action' => 'IT', 'object_type' => 'member', 'object_id' => $other]);

        $item = static fn (int $batch, int $claim, int $mandate) => [
            'batch_id' => $batch, 'open_item_id' => $claim, 'mandate_id' => $mandate, 'amount_cents' => 100,
            'account_holder' => 'Ina Test', 'mandate_reference' => 'IT', 'signed_date' => $day,
            'end_to_end_id' => 'IT-' . bin2hex(random_bytes(6)), 'remittance_info' => 'IT', 'created_at' => $now,
        ];
        $batch = static fn () => [
            'due_date' => $day, 'released_at' => $now, 'msg_id' => 'IT-' . bin2hex(random_bytes(4)),
            'creation_date_time' => $now, 'creditor_id' => 'IT', 'creditor_name' => 'IT', 'creditor_iban' => 'IT',
        ];
        $sharedBatch = $this->insert('vbh_debit_batches', $batch());
        $otherItem = $this->insert('vbh_debit_items', $item($sharedBatch, $otherClaim, 0));

        try {
            $mandate = $this->insertMandate($m);
            $t['vbh_mandates'][] = $mandate;
            $debtor = $add('vbh_debtors', ['name' => 'IT', 'created_at' => $now, 'member_id' => $m]);
            $plan = $add('vbh_invoice_plans', [
                'name' => 'IT', 'debtor_id' => $debtor, 'start_date' => $day, 'lines' => '[]',
                'created_at' => $now, 'created_by' => self::ADMIN,
            ]);
            $invoice = $add('vbh_invoices', ['created_by' => self::ADMIN, 'created_at' => $now, 'updated_at' => $now, 'debtor_id' => $debtor]);
            $add('vbh_invoices', ['created_by' => self::ADMIN, 'created_at' => $now, 'updated_at' => $now, 'preceding_invoice_id' => $invoice]);
            $add('vbh_invoice_lines', ['invoice_id' => $invoice, 'name' => 'IT']);
            $add('vbh_invoice_documents', [
                'invoice_id' => $invoice, 'kind' => 'invoice', 'file_id' => 0, 'file_name' => 'it.pdf',
                'sha256' => 'x', 'generated_at' => $now,
            ]);
            $add('vbh_invoice_dunnings', [
                'invoice_id' => $invoice, 'level' => 1, 'sent_at' => $now, 'sent_to' => 'it@example.invalid',
                'remaining_cents' => 100, 'created_by' => self::ADMIN,
            ]);

            // Paid claim of the invoice, with booking, receipt and statement line.
            $paid = $journal();
            $invoiceClaim = $claim(['invoice_id' => $invoice, 'paid_journal_id' => $paid]);
            $add('vbh_invoice_payments', [
                'invoice_id' => $invoice, 'open_item_id' => $invoiceClaim, 'amount_cents' => 100,
                'created_at' => $now, 'created_by' => self::ADMIN, 'journal_id' => $paid,
            ]);
            $line = $add('vbh_journal_line', ['journal_id' => $paid, 'account_id' => 1]);
            $add('vbh_line_alloc', ['line_id' => $line, 'cost_center_id' => 1, 'amount_cents' => 100]);
            $add('vbh_attachments', ['journal_id' => $paid, 'user_id' => self::ADMIN, 'file_name' => 'it.pdf', 'uploaded_at' => date('Y-m-d H:i:s')]);
            $statement = $this->insert('vbh_bank_tx', [
                'user_id' => self::ADMIN, 'booking_date' => $day, 'amount_cents' => 100,
                'hash' => 'IT-' . bin2hex(random_bytes(6)), 'status' => 'assigned', 'journal_id' => $paid,
            ]);

            // Direct debit of a mandate claim, returned with a fee.
            $mandateClaim = $claim(['mandate_id' => $mandate]);
            $testBatch = $add('vbh_debit_batches', $batch());
            $debit = $add('vbh_debit_items', $item($sharedBatch, $mandateClaim, $mandate));
            $add('vbh_debit_items', $item($testBatch, $mandateClaim, $mandate));
            $sepa = $this->insert('vbh_bank_tx_sepa_details', [
                'bank_tx_id' => $statement, 'amount_cents' => 100, 'created_at' => $now,
                'status' => 'zugeordnet', 'debit_item_id' => $debit,
            ]);
            $returnBooking = $journal();
            $returned = $add('vbh_returned_debits', [
                'debit_item_id' => $debit, 'received_at' => $now, 'created_at' => $now,
                'bank_tx_sepa_detail_id' => $sepa, 'journal_id' => $returnBooking,
            ]);
            $fee = $claim([]);
            self::db()->executeStatement('UPDATE *PREFIX*vbh_returned_debits SET fee_open_item_id = ? WHERE id = ?', [$fee, $returned]);
            self::db()->executeStatement('UPDATE *PREFIX*vbh_mandates SET returned_debit_id = ? WHERE id = ?', [$returned, $mandate]);
            self::db()->executeStatement('UPDATE *PREFIX*vbh_invoice_plans SET last_invoice_id = ? WHERE id = ?', [$invoice, $plan]);
            $add('vbh_mandate_amendments', ['mandate_id' => $mandate, 'type' => 'iban', 'created_at' => $now]);
            $add('vbh_dunning_notices', [
                'open_item_id' => $mandateClaim, 'stage' => 1, 'sent_at' => $now,
                'mail_batch_reference' => 'IT', 'created_at' => $now,
            ]);
            $add('vbh_incoming_pay_rejects', ['bank_tx_id' => $statement, 'open_item_id' => $mandateClaim, 'rejected_at' => $now]);

            // Donation with its booking, receipt, reimbursement.
            $add('vbh_donations', ['journal_id' => $journal(), 'created_at' => $now, 'created_by' => self::ADMIN, 'member_id' => $m]);
            $receipt = $add('vbh_donation_receipts', [
                'member_id' => $m, 'receipt_year' => 2026, 'number' => 'IT-' . bin2hex(random_bytes(4)), 'amount_cents' => 100,
                'period_from' => $day, 'period_to' => $day, 'items' => '[]', 'file_name' => 'it.pdf',
                'sha256' => 'x', 'issued_at' => $now, 'issued_by' => self::ADMIN,
            ]);
            $reimbursement = $add('vbh_reimbursements', [
                'member_id' => $m, 'amount_cents' => 100, 'expense_date' => $day, 'purpose' => 'IT',
                'iban' => 'x', 'status' => 'submitted', 'required_approvals' => 1,
                'submitted_by' => $uid, 'submitted_at' => $now,
            ]);
            $reimbursementClaim = $claim(['reimbursement_id' => $reimbursement]);
            $add('vbh_reimbursement_events', [
                'reimbursement_id' => $reimbursement, 'seq' => 1, 'action' => 'submit', 'actor_uid' => $uid,
                'actor_role' => 'member', 'created_at' => $now, 'hash' => 'x',
            ]);
            $add('vbh_reimbursement_files', [
                'reimbursement_id' => $reimbursement, 'file_name' => 'it.pdf', 'mime_type' => 'application/pdf',
                'file_size' => 1, 'uploaded_at' => $now,
            ]);

            // Tasks, audit entries, own audit entries and permissions of the test account.
            $add('vbh_tasks', ['severity' => 'info', 'message' => 'IT', 'created_at' => $now, 'object_type' => 'open_item', 'object_id' => $fee]);
            foreach ([
                'debtor' => $debtor, 'invoice' => $invoice, 'invoice_plan' => $plan, 'open_item' => $reimbursementClaim,
                'reimbursement' => $reimbursement, 'donation_receipt' => $receipt, 'journal' => $returnBooking,
                'debit_batch' => $testBatch,
            ] as $type => $id) {
                $audit($type, $id);
            }
            $add('vbh_audit_log', ['ts' => $now, 'user_id' => $uid, 'action' => 'IT', 'object_type' => 'settings']);
            $add('vbh_permissions', ['principal_type' => 'user', 'principal_id' => $uid, 'role' => 'viewer']);

            $result = self::get(TestDataCleanupService::class)->cleanup(self::ADMIN);

            self::assertSame(['applications' => 1, 'members' => 1, 'accounts' => 1, 'skipped' => []], $result);
            foreach ($t as $table => $ids) {
                self::assertSame(
                    [],
                    self::rows('SELECT id FROM *PREFIX*' . $table . ' WHERE id IN (' . implode(',', $ids) . ')'),
                    $table
                );
            }
            foreach (['vbh_assignments', 'vbh_mandates', 'vbh_debtors', 'vbh_reimbursements', 'vbh_donations', 'vbh_donation_receipts', 'vbh_open_items'] as $table) {
                self::assertSame([], self::rows('SELECT id FROM *PREFIX*' . $table . ' WHERE member_id = ?', [$m]), $table);
            }
            self::assertSame([], self::rows('SELECT id FROM *PREFIX*vbh_audit_log WHERE user_id = ?', [$uid]));
            // Logged by vereinsbuchhaltung when the account was deleted.
            self::assertSame([], self::rows(
                'SELECT id FROM *PREFIX*vbh_audit_log WHERE object_type = ? AND details LIKE ?',
                ['permission', '%' . $uid . '%']
            ));
            self::assertSame([], self::rows('SELECT id FROM *PREFIX*vbh_permissions WHERE principal_id = ?', [$uid]));
            self::assertSame([], self::members((string)$a->getMemberNumber()));

            // Statement line and SEPA detail stay, without their bookings.
            self::assertSame(
                [['journal_id' => null, 'status' => 'unassigned']],
                self::rows('SELECT journal_id, status FROM *PREFIX*vbh_bank_tx WHERE id = ?', [$statement])
            );
            self::assertSame(
                [['debit_item_id' => null, 'status' => 'offen']],
                self::rows('SELECT debit_item_id, status FROM *PREFIX*vbh_bank_tx_sepa_details WHERE id = ?', [$sepa])
            );

            // The other member and the batch it is in stay.
            self::assertCount(1, self::rows('SELECT id FROM *PREFIX*vbh_members WHERE id = ?', [$other]));
            self::assertCount(1, self::rows('SELECT id FROM *PREFIX*vbh_open_items WHERE id = ?', [$otherClaim]));
            self::assertCount(1, self::rows('SELECT id FROM *PREFIX*vbh_audit_log WHERE id = ?', [$otherAudit]));
            self::assertCount(1, self::rows('SELECT id FROM *PREFIX*vbh_debit_items WHERE id = ?', [$otherItem]));
            self::assertCount(1, self::rows('SELECT id FROM *PREFIX*vbh_debit_batches WHERE id = ?', [$sharedBatch]));

        } finally {
            foreach ($t as $table => $ids) {
                self::db()->executeStatement('DELETE FROM *PREFIX*' . $table . ' WHERE id IN (' . implode(',', $ids) . ')');
            }
            foreach ([
                'vbh_members' => $other, 'vbh_open_items' => $otherClaim, 'vbh_audit_log' => $otherAudit,
                'vbh_debit_items' => $otherItem, 'vbh_debit_batches' => $sharedBatch,
            ] as $table => $id) {
                self::db()->executeStatement('DELETE FROM *PREFIX*' . $table . ' WHERE id = ?', [$id]);
            }
            if (isset($statement)) {
                self::db()->executeStatement('DELETE FROM *PREFIX*vbh_bank_tx WHERE id = ?', [$statement]);
            }
            if (isset($sepa)) {
                self::db()->executeStatement('DELETE FROM *PREFIX*vbh_bank_tx_sepa_details WHERE id = ?', [$sepa]);
            }
        }
    }

    /**
     * A collective booking pays a claim of the test member and one of
     * another member: nothing is deleted, the booking and the other
     * member's data stay, and the reason is shown.
     */
    public function testCleanupStopsAtBookingSharedWithOtherData(): void {

        $submitted = $this->approvedApplication(true);
        $a = self::application($submitted['id']);
        $now = (new \DateTimeImmutable())->format('c');
        $day = (new \DateTimeImmutable())->format('Y-m-d');

        $booking = $this->insert('vbh_journal', ['user_id' => self::ADMIN, 'date' => $day, 'created_at' => date('Y-m-d H:i:s')]);
        $line = $this->insert('vbh_journal_line', ['journal_id' => $booking, 'account_id' => 1]);
        $testClaim = $this->insert('vbh_open_items', [
            'debtor' => 'IT', 'amount_cents' => 100, 'created_at' => $now,
            'member_id' => $a->getMemberId(), 'paid_journal_id' => $booking,
        ]);
        $other = $this->insert('vbh_members', ['joined_at' => $day, 'created_at' => $now]);
        $otherClaim = $this->insert('vbh_open_items', [
            'debtor' => 'Echt', 'amount_cents' => 100, 'created_at' => $now,
            'member_id' => $other, 'paid_journal_id' => $booking,
        ]);

        try {
            $cleanup = self::get(TestDataCleanupService::class);
            self::assertSame(TestDataCleanupService::SHARED_BOOKING, $cleanup->preview(self::ADMIN)[0]['blocked']);

            $result = $cleanup->cleanup(self::ADMIN);

            self::assertSame([$submitted['id'] => TestDataCleanupService::SHARED_BOOKING], $result['skipped']);
            self::assertSame(0, $result['applications']);
            foreach ([
                'vbh_journal' => $booking, 'vbh_journal_line' => $line, 'vbh_open_items' => $testClaim,
                'vbh_members' => $other,
            ] as $table => $id) {
                self::assertCount(1, self::rows('SELECT id FROM *PREFIX*' . $table . ' WHERE id = ?', [$id]), $table);
            }
            self::assertCount(1, self::rows('SELECT id FROM *PREFIX*vbh_open_items WHERE id = ?', [$otherClaim]));
            self::assertCount(1, self::members((string)$a->getMemberNumber()));
            self::assertNotNull(self::get(IUserManager::class)->get((string)$a->getNcUserId()));
        } finally {
            // Without the other member's claim the booking is test data
            // only; the cleanup after the test removes it with the member.
            self::db()->executeStatement('DELETE FROM *PREFIX*vbh_open_items WHERE id = ?', [$otherClaim]);
            self::db()->executeStatement('DELETE FROM *PREFIX*vbh_members WHERE id = ?', [$other]);
        }

        // Now only test data: deleted completely, booking included.
        $result = self::get(TestDataCleanupService::class)->cleanup(self::ADMIN);
        self::assertSame([], $result['skipped']);
        foreach (['vbh_journal' => $booking, 'vbh_journal_line' => $line, 'vbh_open_items' => $testClaim] as $table => $id) {
            self::assertSame([], self::rows('SELECT id FROM *PREFIX*' . $table . ' WHERE id = ?', [$id]), $table);
        }
    }

    private function insert(string $table, array $values): int {
        self::db()->executeStatement(
            // Quoted: `lines` is reserved in MariaDB.
            'INSERT INTO *PREFIX*' . $table . ' (`' . implode('`, `', array_keys($values)) . '`) VALUES ('
                . implode(', ', array_fill(0, count($values), '?')) . ')',
            array_values($values)
        );

        return (int)self::db()->lastInsertId('*PREFIX*' . $table);
    }

    private function insertMandate(int $memberId): int {
        self::db()->executeStatement(
            'INSERT INTO *PREFIX*vbh_mandates (member_id, mandate_reference, account_holder, created_at)
             VALUES (?, ?, ?, ?)',
            [$memberId, 'IT-' . bin2hex(random_bytes(4)), 'Ina Test', (new \DateTimeImmutable())->format('c')]
        );

        return (int)self::rows('SELECT MAX(id) AS id FROM *PREFIX*vbh_mandates WHERE member_id = ?', [$memberId])[0]['id'];
    }

    private function proofExists(int $mandateId): bool {
        try {
            return self::get(IAppDataFactory::class)->get('vereinsbuchhaltung')
                ->getFolder('mandates')->fileExists((string)$mandateId);
        } catch (\OCP\Files\NotFoundException) {
            return false;
        }
    }

    public function testCleanupIsRefusedOutsideTestMode(): void {

        $submitted = $this->submit();

        self::get(IConfig::class)->setAppValue('vereinsaufnahme', 'test_mode', 'no');

        try {
            self::get(TestDataCleanupService::class)->cleanup(self::ADMIN);
            self::fail('Expected the cleanup to be refused');
        } catch (\DomainException $e) {
            self::assertSame('Testdaten können nur im Testmodus gelöscht werden.', $e->getMessage());
        }

        self::assertCount(1, self::rows('SELECT id FROM *PREFIX*va_applications WHERE id = ?', [$submitted['id']]));
    }
}
