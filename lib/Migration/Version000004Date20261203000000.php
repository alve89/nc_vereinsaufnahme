<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\SimpleMigrationStep;
use OCP\Migration\IOutput;

class Version000004Date20261203000000 extends SimpleMigrationStep {

    public function changeSchema(
        IOutput $output,
        Closure $schemaClosure,
        array $options
    ): ?ISchemaWrapper {

        $schema = $schemaClosure();

        $table = $schema->getTable('va_applications');

        $table->addColumn('admission_plan', 'text', [
            'notnull' => false,
        ]);

        $table->addColumn('member_number', 'string', [
            'length' => 64,
            'notnull' => false,
        ]);

        $table->addColumn('assignment_id', 'bigint', [
            'unsigned' => true,
            'notnull' => false,
        ]);

        $table->addColumn('joined_at', 'string', [
            'length' => 10,
            'notnull' => false,
        ]);

        $table->addColumn('account_action', 'string', [
            'length' => 32,
            'notnull' => false,
        ]);

        $table->addColumn('planned_nc_user_id', 'string', [
            'length' => 255,
            'notnull' => false,
        ]);

        return $schema;
    }
}
