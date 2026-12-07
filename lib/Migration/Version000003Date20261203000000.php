<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\SimpleMigrationStep;
use OCP\Migration\IOutput;

class Version000003Date20261203000000 extends SimpleMigrationStep {

    public function changeSchema(
        IOutput $output,
        Closure $schemaClosure,
        array $options
    ): ?ISchemaWrapper {
        $schema = $schemaClosure();

        if (!$schema->hasTable('va_member_seq')) {
            $table = $schema->createTable(
                'va_member_seq'
            );

            $table->addColumn('year', 'integer', [
                'notnull' => true,
                'unsigned' => true,
            ]);

            $table->addColumn('last_number', 'bigint', [
                'notnull' => true,
                'unsigned' => true,
                'default' => 0,
            ]);

            $table->setPrimaryKey(['year']);
        }

        return $schema;
    }
}
