<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000002Date20261202000000
    extends SimpleMigrationStep {

    public function changeSchema(
        IOutput $output,
        Closure $schemaClosure,
        array $options
    ): ?ISchemaWrapper {

        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('va_submission_locks')) {

            $table = $schema->createTable(
                'va_submission_locks'
            );

            $table->addColumn('email_hash', 'string', [
                'notnull' => true,
                'length' => 64,
            ]);

            $table->setPrimaryKey(['email_hash']);
        }

        return $schema;
    }
}
