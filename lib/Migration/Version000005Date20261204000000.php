<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Marks applications submitted while test mode was on; only their
 * members and accounts may be deleted by the test data cleanup.
 * Existing applications count as real ones.
 */
class Version000005Date20261204000000 extends SimpleMigrationStep {

    public function changeSchema(
        IOutput $output,
        Closure $schemaClosure,
        array $options
    ): ?ISchemaWrapper {

        $schema = $schemaClosure();

        $table = $schema->getTable('va_applications');

        if ($table->hasColumn('test_application')) {
            return null;
        }

        $table->addColumn('test_application', 'smallint', [
            'notnull' => true,
            'default' => 0,
        ]);

        return $schema;
    }
}
