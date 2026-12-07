<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Service;

use OCA\Vereinsbuchhaltung\Db\AttachmentMapper;
use OCA\Vereinsbuchhaltung\Db\DonationReceiptMapper;
use OCA\Vereinsbuchhaltung\Db\InvoiceDocumentMapper;
use OCA\Vereinsbuchhaltung\Db\MandateMapper;
use OCA\Vereinsbuchhaltung\Db\ReimbursementFileMapper;
use OCA\Vereinsbuchhaltung\Service\AttachmentStorageService;
use OCA\Vereinsbuchhaltung\Service\DebitBatchXmlStorageService;
use OCA\Vereinsbuchhaltung\Service\DonationReceipt\DonationReceiptStorage;
use OCA\Vereinsbuchhaltung\Service\Invoice\InvoiceDocumentStorage;
use OCA\Vereinsbuchhaltung\Service\MandateDocumentService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Everything vereinsbuchhaltung stores for one test member: collected
 * from the member outwards (assignments, mandates, debtors, claims,
 * invoices, direct debits, returned debits, dunning, donations, receipts,
 * reimbursements, bookings with their lines and receipts, tasks, audit
 * entries) and deleted completely.
 *
 * Used only by the test data cleanup. The administrator decided
 * (06.12.2026) that everything linked to a test record is deleted, also
 * bookings in closed periods, but that general data of the club must
 * never go: master data (accounts, periods, groups, cost centres, number
 * ranges, settings) is never touched, the search never moves from a
 * booking back to other records, and a booking that also books records
 * outside the test data stops the cleanup ({@see sharedBookings()}).
 * Imported bank statement lines stay (they belong to the bank account)
 * and are only set back to "not booked".
 *
 * vereinsbuchhaltung has no foreign keys, so the order of the deletes
 * does not matter; completeness is ensured by {@see collect()}.
 */
class TestMemberDataService {

    /** document_file_id / file_id of a file kept in the app data. */
    private const APPDATA_FILE_ID = 0;

    /** Bank statement line without booking (vereinsbuchhaltung BookingService). */
    private const BANK_TX_UNASSIGNED = 'unassigned';

    /** SEPA detail of a statement line that is not matched yet. */
    private const SEPA_DETAIL_OPEN = 'offen';

    public function __construct(
        private IDBConnection $db,
        private IRootFolder $rootFolder,
        private MandateDocumentService $mandateDocuments,
        private DonationReceiptMapper $receiptMapper,
        private DonationReceiptStorage $receiptStorage,
        private InvoiceDocumentMapper $invoiceDocumentMapper,
        private InvoiceDocumentStorage $invoiceDocumentStorage,
        private AttachmentMapper $attachmentMapper,
        private MandateMapper $mandateMapper,
        private ReimbursementFileMapper $reimbursementFileMapper,
        private AttachmentStorageService $attachmentStorage,
        private DebitBatchXmlStorageService $batchXmlStorage,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * All rows linked to the member, as table => ids.
     *
     * @return array<string, list<int>>
     */
    public function collect(int $memberId): array {

        $c = array_fill_keys([
            'vbh_members', 'vbh_assignments', 'vbh_assignment_events', 'vbh_mandates',
            'vbh_mandate_events', 'vbh_mandate_activation_tokens', 'vbh_mandate_amendments',
            'vbh_debtors', 'vbh_open_items', 'vbh_invoices', 'vbh_invoice_lines',
            'vbh_invoice_documents', 'vbh_invoice_payments', 'vbh_invoice_dunnings',
            'vbh_invoice_plans', 'vbh_debit_items', 'vbh_returned_debits',
            'vbh_dunning_notices', 'vbh_incoming_pay_rejects', 'vbh_donations',
            'vbh_donation_receipts', 'vbh_reimbursements', 'vbh_reimbursement_events',
            'vbh_reimbursement_files', 'vbh_journal', 'vbh_journal_line', 'vbh_line_alloc',
            'vbh_attachments', 'vbh_bank_tx', 'vbh_bank_tx_sepa_details',
        ], []);

        $c['vbh_members'] = $this->ids('SELECT id FROM *PREFIX*vbh_members WHERE id = ?', [$memberId]);
        if ($c['vbh_members'] === []) {
            return $c;
        }

        $member = [$memberId];
        $c['vbh_assignments'] = $this->idsIn('vbh_assignments', 'member_id', $member);
        $c['vbh_mandates'] = $this->idsIn('vbh_mandates', 'member_id', $member);
        $c['vbh_debtors'] = $this->idsIn('vbh_debtors', 'member_id', $member);
        $c['vbh_reimbursements'] = $this->idsIn('vbh_reimbursements', 'member_id', $member);
        $c['vbh_invoice_plans'] = $this->idsIn('vbh_invoice_plans', 'debtor_id', $c['vbh_debtors']);

        // Claims, invoices, debits, returned debits and bookings refer to
        // each other in both directions: collect until nothing new turns up.
        do {
            $before = $this->size($c);

            $c['vbh_invoices'] = $this->union(
                $c['vbh_invoices'],
                $this->idsIn('vbh_invoices', 'debtor_id', $c['vbh_debtors']),
                $this->idsIn('vbh_invoices', 'open_item_id', $c['vbh_open_items']),
                $this->idsIn('vbh_invoices', 'preceding_invoice_id', $c['vbh_invoices']),
                $this->columnIn('vbh_invoice_plans', 'last_invoice_id', 'id', $c['vbh_invoice_plans']),
            );
            $c['vbh_open_items'] = $this->union(
                $c['vbh_open_items'],
                $this->idsIn('vbh_open_items', 'member_id', $member),
                $this->idsIn('vbh_open_items', 'mandate_id', $c['vbh_mandates']),
                $this->idsIn('vbh_open_items', 'assignment_id', $c['vbh_assignments']),
                $this->idsIn('vbh_open_items', 'invoice_id', $c['vbh_invoices']),
                $this->idsIn('vbh_open_items', 'reimbursement_id', $c['vbh_reimbursements']),
                $this->columnIn('vbh_invoices', 'open_item_id', 'id', $c['vbh_invoices']),
                $this->columnIn('vbh_reimbursements', 'open_item_id', 'id', $c['vbh_reimbursements']),
                $this->columnIn('vbh_returned_debits', 'fee_open_item_id', 'id', $c['vbh_returned_debits']),
                $this->columnIn('vbh_debit_items', 'open_item_id', 'id', $c['vbh_debit_items']),
                $this->columnIn('vbh_debit_items', 'live_open_item_id', 'id', $c['vbh_debit_items']),
            );
            $c['vbh_debit_items'] = $this->union(
                $c['vbh_debit_items'],
                $this->idsIn('vbh_debit_items', 'mandate_id', $c['vbh_mandates']),
                $this->idsIn('vbh_debit_items', 'open_item_id', $c['vbh_open_items']),
                $this->idsIn('vbh_debit_items', 'live_open_item_id', $c['vbh_open_items']),
            );
            $c['vbh_returned_debits'] = $this->union(
                $c['vbh_returned_debits'],
                $this->idsIn('vbh_returned_debits', 'debit_item_id', $c['vbh_debit_items']),
                $this->idsIn('vbh_returned_debits', 'fee_open_item_id', $c['vbh_open_items']),
                $this->columnIn('vbh_mandates', 'returned_debit_id', 'id', $c['vbh_mandates']),
            );
            $c['vbh_donations'] = $this->union(
                $c['vbh_donations'],
                $this->idsIn('vbh_donations', 'member_id', $member),
                $this->idsIn('vbh_donations', 'debtor_id', $c['vbh_debtors']),
            );
            $c['vbh_invoice_payments'] = $this->union(
                $c['vbh_invoice_payments'],
                $this->idsIn('vbh_invoice_payments', 'invoice_id', $c['vbh_invoices']),
                $this->idsIn('vbh_invoice_payments', 'open_item_id', $c['vbh_open_items']),
            );
            // Bookings only forwards, from records of the member: never
            // back from a booking to what else it books ({@see sharedBookings()}).
            $c['vbh_journal'] = $this->union(
                $c['vbh_journal'],
                $this->columnIn('vbh_open_items', 'paid_journal_id', 'id', $c['vbh_open_items']),
                $this->columnIn('vbh_donations', 'journal_id', 'id', $c['vbh_donations']),
                $this->columnIn('vbh_reimbursements', 'journal_id', 'id', $c['vbh_reimbursements']),
                $this->columnIn('vbh_returned_debits', 'journal_id', 'id', $c['vbh_returned_debits']),
                $this->columnIn('vbh_invoice_payments', 'journal_id', 'id', $c['vbh_invoice_payments']),
            );
        } while ($this->size($c) !== $before);

        $c['vbh_assignment_events'] = $this->idsIn('vbh_assignment_events', 'assignment_id', $c['vbh_assignments']);
        $c['vbh_mandate_events'] = $this->idsIn('vbh_mandate_events', 'mandate_id', $c['vbh_mandates']);
        $c['vbh_mandate_activation_tokens'] = $this->idsIn('vbh_mandate_activation_tokens', 'mandate_id', $c['vbh_mandates']);
        $c['vbh_mandate_amendments'] = $this->union(
            $this->idsIn('vbh_mandate_amendments', 'mandate_id', $c['vbh_mandates']),
            $this->idsIn('vbh_mandate_amendments', 'debit_item_id', $c['vbh_debit_items']),
        );
        $c['vbh_invoice_lines'] = $this->idsIn('vbh_invoice_lines', 'invoice_id', $c['vbh_invoices']);
        $c['vbh_invoice_documents'] = $this->idsIn('vbh_invoice_documents', 'invoice_id', $c['vbh_invoices']);
        $c['vbh_invoice_dunnings'] = $this->idsIn('vbh_invoice_dunnings', 'invoice_id', $c['vbh_invoices']);
        $c['vbh_dunning_notices'] = $this->idsIn('vbh_dunning_notices', 'open_item_id', $c['vbh_open_items']);
        $c['vbh_incoming_pay_rejects'] = $this->idsIn('vbh_incoming_pay_rejects', 'open_item_id', $c['vbh_open_items']);
        $c['vbh_donation_receipts'] = $this->union(
            $this->idsIn('vbh_donation_receipts', 'member_id', $member),
            $this->idsIn('vbh_donation_receipts', 'debtor_id', $c['vbh_debtors']),
        );
        $c['vbh_reimbursement_events'] = $this->idsIn('vbh_reimbursement_events', 'reimbursement_id', $c['vbh_reimbursements']);
        $c['vbh_reimbursement_files'] = $this->idsIn('vbh_reimbursement_files', 'reimbursement_id', $c['vbh_reimbursements']);
        $c['vbh_journal_line'] = $this->idsIn('vbh_journal_line', 'journal_id', $c['vbh_journal']);
        $c['vbh_line_alloc'] = $this->idsIn('vbh_line_alloc', 'line_id', $c['vbh_journal_line']);
        $c['vbh_attachments'] = $this->idsIn('vbh_attachments', 'journal_id', $c['vbh_journal']);

        // Statement lines stay; only their link to test data goes.
        $c['vbh_bank_tx'] = $this->union(
            $this->idsIn('vbh_bank_tx', 'journal_id', $c['vbh_journal']),
            $this->columnIn('vbh_journal', 'bank_tx_id', 'id', $c['vbh_journal']),
        );
        $c['vbh_bank_tx_sepa_details'] = $this->union(
            $this->idsIn('vbh_bank_tx_sepa_details', 'debit_item_id', $c['vbh_debit_items']),
            $this->idsIn('vbh_bank_tx_sepa_details', 'open_item_id', $c['vbh_open_items']),
            $this->columnIn('vbh_returned_debits', 'bank_tx_sepa_detail_id', 'id', $c['vbh_returned_debits']),
        );

        return $c;
    }

    /** Records that can be booked; a booking is shared if one outside the test data refers to it. */
    private const BOOKED = [
        'vbh_open_items' => 'paid_journal_id',
        'vbh_donations' => 'journal_id',
        'vbh_invoice_payments' => 'journal_id',
        'vbh_reimbursements' => 'journal_id',
        'vbh_returned_debits' => 'journal_id',
    ];

    /**
     * Number of collected bookings that also book something outside the
     * test data (a collective booking, say). Deleting them would delete
     * real bookkeeping, so the cleanup stops instead.
     *
     * @param array<string, list<int>> $c from {@see collect()}
     */
    public function sharedBookings(array $c): int {

        $shared = [];
        foreach (self::BOOKED as $table => $column) {
            foreach (array_chunk($c['vbh_journal'], 500) as $chunk) {
                $sql = 'SELECT DISTINCT ' . $column . ' AS id FROM *PREFIX*' . $table
                    . ' WHERE ' . $column . ' IN (' . $this->marks($chunk) . ')';
                $params = $chunk;
                if ($c[$table] !== []) {
                    $sql .= ' AND id NOT IN (' . $this->marks($c[$table]) . ')';
                    $params = array_merge($params, $c[$table]);
                }
                $shared = array_merge($shared, $this->ids($sql, $params));
            }
        }

        return count(array_unique($shared));
    }

    /**
     * Deletes the collected rows, their tasks and audit entries, emptied
     * debit batches and the audit entries of the test account. Runs in
     * the transaction of the caller; files go with {@see deleteFiles()}
     * after the commit.
     *
     * @param array<string, list<int>> $c from {@see collect()}
     * @return array{files: array<string, mixed>} what deleteFiles() needs
     */
    public function delete(array $c, ?string $testAccount): array {

        // Files must be known before their rows are gone.
        $files = [
            'mandateProofs' => [],
            'mandateDocuments' => [],
            'receipts' => $this->entities($this->receiptMapper, $c['vbh_donation_receipts']),
            'invoiceDocuments' => $this->entities($this->invoiceDocumentMapper, $c['vbh_invoice_documents']),
            // findByJournals() groups by booking.
            'attachments' => array_merge([], ...array_values($this->attachmentMapper->findByJournals($c['vbh_journal']))),
            'reimbursementFiles' => $this->entities($this->reimbursementFileMapper, $c['vbh_reimbursement_files']),
            'batchMessages' => [],
        ];
        foreach ($this->rows('vbh_mandates', ['id', 'document_file_id'], $c['vbh_mandates']) as $row) {
            if ($row['document_file_id'] === null) {
                continue;
            }
            if ((int)$row['document_file_id'] === self::APPDATA_FILE_ID) {
                $files['mandateProofs'][] = (int)$row['id'];
            } else {
                // In the files of the storage user; vereinsbuchhaltung finds it.
                $files['mandateDocuments'] = array_merge(
                    $files['mandateDocuments'],
                    $this->entities($this->mandateMapper, [(int)$row['id']])
                );
            }
        }

        $attachmentFileIds = array_values(array_filter(array_map(
            static fn ($a) => $a->getFileId() === null ? null : (int)$a->getFileId(),
            $files['attachments']
        )));
        $batchIds = $this->columnIn('vbh_debit_items', 'batch_id', 'id', $c['vbh_debit_items']);

        // Statement lines back to "not booked", SEPA details back to "open".
        $this->update(
            'UPDATE *PREFIX*vbh_bank_tx SET journal_id = NULL, contra_account_id = NULL, status = ? WHERE id IN (%s)',
            [self::BANK_TX_UNASSIGNED],
            $c['vbh_bank_tx']
        );
        $this->update(
            'UPDATE *PREFIX*vbh_bank_tx_sepa_details SET debit_item_id = NULL, open_item_id = NULL,'
                . ' status = ?, decided_at = NULL, decided_by = NULL WHERE id IN (%s)',
            [self::SEPA_DETAIL_OPEN],
            $c['vbh_bank_tx_sepa_details']
        );

        foreach ($c as $table => $ids) {
            if (in_array($table, ['vbh_bank_tx', 'vbh_bank_tx_sepa_details'], true)) {
                continue;
            }
            $this->deleteIds($table, 'id', $ids);
        }
        $this->deleteIds('vbh_receipt_index', 'file_id', $attachmentFileIds);
        $this->deleteIds('vbh_receipt_hashes', 'file_id', $attachmentFileIds);

        // Debit batches without any item left.
        $emptyBatches = [];
        foreach ($batchIds as $batchId) {
            if ($this->ids('SELECT id FROM *PREFIX*vbh_debit_items WHERE batch_id = ?', [$batchId]) === []) {
                $emptyBatches[] = $batchId;
            }
        }
        foreach ($this->rows('vbh_debit_batches', ['id', 'msg_id'], $emptyBatches) as $row) {
            $files['batchMessages'][] = (string)$row['msg_id'];
        }
        $this->deleteIds('vbh_debit_batches', 'id', $emptyBatches);

        // Tasks and audit entries of every deleted object.
        $objects = [
            'member' => $c['vbh_members'],
            'assignment' => $c['vbh_assignments'],
            'mandate' => $c['vbh_mandates'],
            'debtor' => $c['vbh_debtors'],
            'open_item' => $c['vbh_open_items'],
            'invoice' => $c['vbh_invoices'],
            'invoice_plan' => $c['vbh_invoice_plans'],
            'reimbursement' => $c['vbh_reimbursements'],
            'donation_receipt' => $c['vbh_donation_receipts'],
            'journal' => $c['vbh_journal'],
            'attachment' => $c['vbh_attachments'],
            'debit_batch' => $emptyBatches,
        ];
        foreach (['vbh_tasks', 'vbh_audit_log'] as $table) {
            foreach ($objects as $type => $ids) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    $this->db->executeStatement(
                        'DELETE FROM *PREFIX*' . $table . ' WHERE object_type = ? AND object_id IN ('
                            . $this->marks($chunk) . ')',
                        array_merge([$type], $chunk)
                    );
                }
            }
        }

        // What the test account itself did in the bookkeeping.
        if ($testAccount !== null && $testAccount !== '') {
            $this->db->executeStatement('DELETE FROM *PREFIX*vbh_audit_log WHERE user_id = ?', [$testAccount]);
            foreach (['vbh_mandate_events', 'vbh_assignment_events'] as $table) {
                $this->db->executeStatement('DELETE FROM *PREFIX*' . $table . ' WHERE actor_uid = ?', [$testAccount]);
            }
            $this->db->executeStatement(
                'DELETE FROM *PREFIX*vbh_permissions WHERE principal_type = ? AND principal_id = ?',
                ['user', $testAccount]
            );
            // Granting and removing its permissions, also the removal
            // vereinsbuchhaltung logs when the account is deleted. The
            // details always start {"typ":"user","wer":"<uid>",.
            $this->db->executeStatement(
                'DELETE FROM *PREFIX*vbh_audit_log WHERE object_type = ? AND details LIKE ?',
                [
                    'permission',
                    $this->db->escapeLikeParameter(
                        '{"typ":"user","wer":' . json_encode($testAccount, JSON_UNESCAPED_UNICODE) . ','
                    ) . '%',
                ]
            );
        }

        return ['files' => $files];
    }

    /**
     * Files of the deleted rows, after the commit. A file that cannot be
     * deleted is logged; the rows stay deleted.
     *
     * @param array<string, mixed> $files from {@see delete()}
     * @return int files that could not be deleted
     */
    public function deleteFiles(array $files): int {

        $failed = 0;
        $run = function (callable $step) use (&$failed): void {
            try {
                $step();
            } catch (\Throwable $e) {
                $failed++;
                $this->logger->error(
                    'Datei eines Testdatensatzes nicht gelöscht.',
                    ['app' => 'vereinsaufnahme', 'exception' => get_class($e)]
                );
            }
        };

        foreach ($files['mandateProofs'] as $mandateId) {
            $run(fn () => $this->mandateDocuments->deleteFromAppData($mandateId));
        }
        foreach ($files['mandateDocuments'] as $mandate) {
            $run(fn () => $this->mandateDocuments->nodeOrNull($mandate)?->delete());
        }
        if ($files['receipts'] !== []) {
            $run(fn () => $this->receiptStorage->deleteFiles($files['receipts']));
        }
        if ($files['invoiceDocuments'] !== []) {
            $run(fn () => $this->invoiceDocumentStorage->deleteFiles($files['invoiceDocuments']));
        }
        // One by one: deleteAllFiles() would empty the whole receipt store.
        // The rows are gone already; files linked from the watch folder stay.
        foreach ($files['attachments'] as $attachment) {
            $run(fn () => $this->attachmentStorage->deleteOne($attachment));
        }
        if ($files['reimbursementFiles'] !== []) {
            $run(fn () => $this->attachmentStorage->deleteAllReimbursementFiles($files['reimbursementFiles']));
        }
        foreach ($files['batchMessages'] as $msgId) {
            $run(fn () => $this->deleteBatchXml($msgId));
        }

        return $failed;
    }

    /** The optional copy of a debit batch file in the storage folder. */
    private function deleteBatchXml(string $msgId): void {
        $user = $this->attachmentStorage->storageUser();
        if ($user === '' || $msgId === '') {
            return;
        }
        $folder = $this->rootFolder->getUserFolder($user);
        $path = $this->batchXmlStorage->folderPath();
        if (!$folder->nodeExists($path)) {
            return;
        }
        $dir = $folder->get($path);
        if (!($dir instanceof \OCP\Files\Folder)) {
            return;
        }
        foreach ($dir->getDirectoryListing() as $node) {
            // msgId.xml, or msgId (2).xml when the name was taken.
            if (str_starts_with($node->getName(), $msgId) && str_ends_with($node->getName(), '.xml')) {
                $node->delete();
            }
        }
    }

    /** @param list<int> $ids */
    private function entities(object $mapper, array $ids): array {
        $out = [];
        foreach ($ids as $id) {
            try {
                $out[] = $mapper->find($id);
            } catch (\OCP\AppFramework\Db\DoesNotExistException) {
                // already gone
            }
        }

        return $out;
    }

    /** @param array<string, list<int>> $c */
    private function size(array $c): int {
        return array_sum(array_map('count', $c));
    }

    /** @return list<int> */
    private function union(array ...$lists): array {
        $all = array_values(array_unique(array_merge(...$lists)));
        sort($all);

        return $all;
    }

    /**
     * Ids of $table rows whose $column is one of $values.
     *
     * @param list<int> $values
     * @return list<int>
     */
    private function idsIn(string $table, string $column, array $values): array {
        return $this->columnIn($table, 'id', $column, $values);
    }

    /**
     * Non-null $select values of $table rows whose $where is one of $values.
     *
     * @param list<int> $values
     * @return list<int>
     */
    private function columnIn(string $table, string $select, string $where, array $values): array {
        $out = [];
        foreach (array_chunk($values, 500) as $chunk) {
            $out = array_merge($out, $this->ids(
                'SELECT ' . $select . ' AS id FROM *PREFIX*' . $table
                    . ' WHERE ' . $where . ' IN (' . $this->marks($chunk) . ') AND ' . $select . ' IS NOT NULL',
                $chunk
            ));
        }

        return $this->union($out);
    }

    /**
     * @param list<string> $columns
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function rows(string $table, array $columns, array $ids): array {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $result = $this->db->executeQuery(
                'SELECT ' . implode(', ', $columns) . ' FROM *PREFIX*' . $table
                    . ' WHERE id IN (' . $this->marks($chunk) . ')',
                $chunk
            );
            $out = array_merge($out, $result->fetchAll());
            $result->closeCursor();
        }

        return $out;
    }

    /** @return list<int> */
    private function ids(string $sql, array $params): array {
        $result = $this->db->executeQuery($sql, $params);
        $ids = array_map(static fn (array $r) => (int)$r['id'], $result->fetchAll());
        $result->closeCursor();

        return $ids;
    }

    /** @param list<int> $ids */
    private function deleteIds(string $table, string $column, array $ids): void {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->executeStatement(
                'DELETE FROM *PREFIX*' . $table . ' WHERE ' . $column . ' IN (' . $this->marks($chunk) . ')',
                $chunk
            );
        }
    }

    /** @param list<int> $ids */
    private function update(string $sql, array $params, array $ids): void {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->executeStatement(sprintf($sql, $this->marks($chunk)), array_merge($params, $chunk));
        }
    }

    private function marks(array $values): string {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
