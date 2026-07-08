<?php

use App\Core\MigrationContext;

return [
    'description' => 'Add matricule column to users table, copy existing email values.',
    'up' => static function (MigrationContext $context): void {
        if (!$context->tableExists('users')) {
            return;
        }

        $context->addColumnIfNotExists('users', 'matricule', 'VARCHAR(100) NULL');

        $driver = $context->driver();

        if ($driver === 'sqlite') {
            $context->execute("UPDATE users SET matricule = email WHERE matricule IS NULL OR matricule = ''");
        } else {
            $context->execute("UPDATE users SET matricule = email WHERE matricule IS NULL OR matricule = ''");
        }
    },
];
