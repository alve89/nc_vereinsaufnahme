<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000001Date20261201000000 extends SimpleMigrationStep {

    public function changeSchema(
        IOutput $output,
        Closure $schemaClosure,
        array $options
    ): ?ISchemaWrapper {

        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        // =========================================================
        // Mitgliedsanträge
        // =========================================================

        if (!$schema->hasTable('va_applications')) {

            $table = $schema->createTable('va_applications');

            $table->addColumn('id', 'bigint', [
                'autoincrement' => true,
                'notnull' => true,
                'unsigned' => true,
            ]);

            // Persönliche Daten

            foreach ([
                'first_name' => 100,
                'last_name' => 100,
                'street' => 255,
                'postal_code' => 20,
                'city' => 100,
                'country' => 100,
                'email' => 254,
            ] as $column => $length) {

                $table->addColumn($column, 'string', [
                    'length' => $length,
                    'notnull' => true,
                ]);
            }

            $table->addColumn('phone', 'string', [
                'length' => 50,
                'notnull' => false,
            ]);

            // Mitgliedschaft

            $table->addColumn('membership_type', 'string', [
                'length' => 20,
                'notnull' => true,
            ]);

            $table->addColumn('remarks', 'text', [
                'notnull' => false,
            ]);

            // Rechtliche Erklärungen

            foreach ([
                'binding_application',
                'accept_statutes',
                'accept_contribution_rules',
                'acknowledge_privacy',
                'media_consent',
            ] as $column) {

                $table->addColumn($column, 'smallint', [
                    'notnull' => true,
                ]);
            }

            // Versionen der akzeptierten Dokumente

            foreach ([
                'statutes_version',
                'contribution_rules_version',
                'privacy_version',
                'media_consent_version',
            ] as $column) {

                $table->addColumn($column, 'string', [
                    'length' => 64,
                    'notnull' => false,
                ]);
            }

            // Bearbeitungsstatus

            $table->addColumn('status', 'string', [
                'length' => 32,
                'notnull' => true,
                'default' => 'pending_verification',
            ]);

            // Stimmberechtigte Vorstandsmitglieder als JSON

            $table->addColumn('eligible_voters', 'text', [
                'notnull' => false,
            ]);

            // Zeitstempel (Unix-Zeit in Sekunden)

            foreach ([
                'created_at',
                'updated_at',
            ] as $column) {

                $table->addColumn($column, 'bigint', [
                    'notnull' => true,
                    'unsigned' => true,
                ]);
            }

            foreach ([
                'verified_at',
                'voting_started_at',
                'decided_at',
                'processing_started_at',
                'completed_at',
            ] as $column) {

                $table->addColumn($column, 'bigint', [
                    'notnull' => false,
                    'unsigned' => true,
                ]);
            }

            // Integration mit Vereinsbuchhaltung

            $table->addColumn('member_id', 'bigint', [
                'notnull' => false,
                'unsigned' => true,
            ]);

            $table->addColumn('nc_user_id', 'string', [
                'length' => 255,
                'notnull' => false,
            ]);

            $table->addColumn('integration_step', 'string', [
                'length' => 64,
                'notnull' => false,
            ]);

            $table->addColumn('processing_error', 'text', [
                'notnull' => false,
            ]);

            $table->addColumn('processing_attempts', 'integer', [
                'notnull' => true,
                'default' => 0,
                'unsigned' => true,
            ]);

            // Indizes

            $table->setPrimaryKey(['id']);

            $table->addIndex(
                ['email'],
                'va_app_email_idx'
            );

            $table->addIndex(
                ['status', 'created_at'],
                'va_app_status_idx'
            );

            $table->addUniqueIndex(
                ['member_id'],
                'va_app_member_uidx'
            );
        }

        // =========================================================
        // E-Mail-Verifizierungstoken
        // =========================================================

        if (!$schema->hasTable('va_tokens')) {

            $table = $schema->createTable('va_tokens');

            $table->addColumn('id', 'bigint', [
                'autoincrement' => true,
                'notnull' => true,
                'unsigned' => true,
            ]);

            $table->addColumn('application_id', 'bigint', [
                'notnull' => true,
                'unsigned' => true,
            ]);

            $table->addColumn('token_hash', 'string', [
                'length' => 64,
                'notnull' => true,
            ]);

            $table->addColumn('purpose', 'string', [
                'length' => 32,
                'notnull' => true,
                'default' => 'email_verification',
            ]);

            foreach ([
                'created_at',
                'expires_at',
            ] as $column) {

                $table->addColumn($column, 'bigint', [
                    'notnull' => true,
                    'unsigned' => true,
                ]);
            }

            $table->addColumn('used_at', 'bigint', [
                'notnull' => false,
                'unsigned' => true,
            ]);

            $table->setPrimaryKey(['id']);

            $table->addUniqueIndex(
                ['token_hash'],
                'va_tok_hash_uidx'
            );

            $table->addIndex(
                ['application_id'],
                'va_tok_app_idx'
            );

            $table->addIndex(
                ['expires_at'],
                'va_tok_exp_idx'
            );
        }

        // =========================================================
        // Vorstandsabstimmungen
        // =========================================================

        if (!$schema->hasTable('va_votes')) {

            $table = $schema->createTable('va_votes');

            $table->addColumn('id', 'bigint', [
                'autoincrement' => true,
                'notnull' => true,
                'unsigned' => true,
            ]);

            $table->addColumn('application_id', 'bigint', [
                'notnull' => true,
                'unsigned' => true,
            ]);

            $table->addColumn('voter_uid', 'string', [
                'length' => 255,
                'notnull' => true,
            ]);

            $table->addColumn('decision', 'string', [
                'length' => 16,
                'notnull' => true,
            ]);

            $table->addColumn('voted_at', 'bigint', [
                'notnull' => true,
                'unsigned' => true,
            ]);

            $table->setPrimaryKey(['id']);

            // Pro Antrag und Vorstandsmitglied nur eine Stimme

            $table->addUniqueIndex(
                ['application_id', 'voter_uid'],
                'va_vote_app_user_uidx'
            );
        }

        return $schema;
    }
}
