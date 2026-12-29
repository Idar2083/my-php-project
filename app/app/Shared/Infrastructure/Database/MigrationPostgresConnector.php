<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Database;

use Illuminate\Database\Connectors\PostgresConnector;

final class MigrationPostgresConnector extends PostgresConnector
{
    /** @param array<string, mixed> $config */
    public function connect(array $config): \PDO
    {
        $pdo = parent::connect($config);

        if ($config['username'] === 'pizza_migrator') {
            $pdo->exec('SET ROLE pizza_schema_owner');
        }

        return $pdo;
    }
}
