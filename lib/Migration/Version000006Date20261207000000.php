<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Number of equal votes that decides an application, frozen when the vote
 * opens (like the list of voters). Existing applications were decided by
 * two of three votes.
 */
class Version000006Date20261207000000 extends SimpleMigrationStep {

    public function changeSchema(
        IOutput $output,
        Closure $schemaClosure,
        array $options
    ): ?ISchemaWrapper {

        $schema = $schemaClosure();

        $table = $schema->getTable('va_applications');

        if ($table->hasColumn('required_votes')) {
            return null;
        }

        $table->addColumn('required_votes', 'smallint', [
            'notnull' => true,
            'default' => 2,
        ]);

        return $schema;
    }
}
