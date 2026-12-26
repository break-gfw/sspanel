<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager;

final class DB extends Manager
{
    public static function init(): void
    {
        $db = new DB();

        $db->addConnection(self::getConfig());
        $db->getConnection()->getPdo();

        $db->setAsGlobal();
        $db->bootEloquent();

        View::$connection = $db->getDatabaseManager();
        $db->getDatabaseManager()->connection('default')->enableQueryLog();
    }

    public static function getConfig(): array
    {
        $driver = self::normalizeDriver($_ENV['db_driver'] ?? 'mariadb');

        if ($driver === 'sqlite') {
            $database = $_ENV['db_database'] ?? ':memory:';
            if ($database !== ':memory:' && ! str_starts_with($database, '/')) {
                $database = rtrim((string) (defined('BASE_PATH') ? BASE_PATH : getcwd()), '/') . '/' . ltrim($database, '/');
            }

            return [
                'driver' => 'sqlite',
                'database' => $database,
                'prefix' => $_ENV['db_prefix'] ?? '',
                'foreign_key_constraints' => true,
            ];
        }

        if ($_ENV['enable_db_rw_split'] ?? false) {
            $config = [
                'driver' => $driver,
                'read' => [
                    'host' => $_ENV['read_db_hosts'],
                ],
                'write' => [
                    'host' => $_ENV['write_db_host'],
                ],
                'sticky' => true,
                'database' => $_ENV['db_database'],
                'username' => $_ENV['db_username'],
                'password' => $_ENV['db_password'],
                'charset' => $_ENV['db_charset'],
                'collation' => $_ENV['db_collation'],
                'prefix' => $_ENV['db_prefix'],
                'port' => $_ENV['db_port'],
            ];

            if ($driver === 'pgsql') {
                unset($config['charset'], $config['collation']);
            }

            return $config;
        }

        $config = [
            'driver' => $driver,
            'host' => $_ENV['db_host'],
        ];

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $config['unix_socket'] = $_ENV['db_socket'] ?? '';
        }

        $config += [
            'database' => $_ENV['db_database'],
            'username' => $_ENV['db_username'],
            'password' => $_ENV['db_password'],
        ];

        if ($driver === 'pgsql') {
            $config['charset'] = 'utf8';
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $config['charset'] = $_ENV['db_charset'];
            $config['collation'] = $_ENV['db_collation'];
        }

        $config['prefix'] = $_ENV['db_prefix'];
        $config['port'] = $_ENV['db_port'];

        return $config;
    }

    public static function normalizeDriver(string $driver): string
    {
        return match (strtolower(trim($driver))) {
            'mysql', 'mariadb' => strtolower(trim($driver)),
            'pg', 'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => throw new \InvalidArgumentException('Unsupported database driver: ' . $driver),
        };
    }

    public static function getDriver(): string
    {
        return self::normalizeDriver($_ENV['db_driver'] ?? 'mariadb');
    }

    public static function tableExists(string $table): bool
    {
        return self::getSchemaBuilder()->hasTable($table);
    }

    public static function executeMigrationSql(string $sql): void
    {
        $driver = self::getDriver();
        if ($driver === 'mariadb') {
            self::getPdo()->exec($sql);

            return;
        }

        foreach (self::splitStatements($sql) as $sourceStatement) {
            $statement = self::convertMigrationSql($sourceStatement, $driver);

            if ($statement === '' || $statement === ';') {
                continue;
            }

            if ($driver === 'sqlite') {
                $statements = self::prepareSQLiteStatements($statement);
            } else {
                $statements = self::splitStatements($statement);
            }

            foreach ($statements as $prepared) {
                if ($prepared !== '') {
                    try {
                        self::getPdo()->exec($prepared);
                    } catch (\PDOException $e) {
                        throw new \PDOException($e->getMessage() . "\nConverted SQL:\n" . $prepared, (int) $e->getCode(), $e);
                    }
                }
            }
        }
    }

    private static function splitStatements(string $sql): array
    {
        $parts = preg_split('/;\\s*(?:\\r?\\n|$)/', $sql) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
    }

    private static function convertMigrationSql(string $sql, string $driver): string
    {
        if ($driver === 'mysql') {
            $sql = preg_replace('/\\b(?:inet4|inet6|uuid)\\b/i', 'VARCHAR(64)', $sql) ?? $sql;

            return trim($sql);
        }

        $sql = preg_replace('/\\bENGINE\s*=\s*\w+\b[^\\n]*$/i', '', $sql) ?? $sql;
        $sql = preg_replace('/\\bDEFAULT\s+CHARSET\s*=\s*[\\w]+\s*(?:COLLATE\s*=\s*[\\w_]+)?/i', '', $sql) ?? $sql;
        $sql = preg_replace("/\\s+COMMENT\\s+'(?:''|[^'])*'/i", '', $sql) ?? $sql;
        $sql = str_replace('`', '"', $sql);

        $sql = preg_replace_callback(
            '/ALTER TABLE\s+"?([\w]+)"?\s+ADD\s+(UNIQUE\s+)?KEY\s+(?:IF\s+NOT\s+EXISTS\s+)?"([^"]+)"\s*\(([^)]*)\)/i',
            static fn (array $m): string => 'CREATE ' . (isset($m[2]) && $m[2] !== '' ? 'UNIQUE ' : '')
                . 'INDEX IF NOT EXISTS "' . (isset($m[2]) && $m[2] !== '' ? 'unique_' : 'index_') . $m[1] . '_' . $m[3]
                . '" ON "' . $m[1] . '" (' . $m[4] . ')',
            $sql
        ) ?? $sql;

        if ($driver === 'sqlite') {
            $sql = preg_replace('/\\bSET\\s+FOREIGN_KEY_CHECKS\\s*=\\s*[01]/i', '', $sql) ?? $sql;
            if (preg_match('/^CREATE\\s+TABLE/i', $sql)) {
                $sql = self::convertSQLiteCreateTable($sql);
            } else {
                $sql = preg_replace('/\\bADD\\s+COLUMN\\s+IF\\s+NOT\\s+EXISTS\\b/i', 'ADD COLUMN', $sql) ?? $sql;
                $sql = preg_replace('/\\bDROP\\s+COLUMN\\s+IF\\s+EXISTS\\b/i', 'DROP COLUMN', $sql) ?? $sql;
                if (! preg_match('/\bMODIFY\s+COLUMN\b/i', $sql)) {
                    $sql = self::convertSqlTypes($sql, 'sqlite');
                }
                $sql = preg_replace('/\\bUNSIGNED\\b/i', '', $sql) ?? $sql;
            }
        } else {
            $sql = preg_replace('/\\bSET\\s+FOREIGN_KEY_CHECKS\\s*=\\s*[01]/i', '', $sql) ?? $sql;
            $sql = preg_replace('/\bALTER\s+TABLE\s+(?!")([A-Za-z_][A-Za-z0-9_]*)\b/i', 'ALTER TABLE "$1"', $sql) ?? $sql;
            $sql = preg_replace_callback(
                '/\bDROP\s+TABLE\s+IF\s+EXISTS\s+(?!")([A-Za-z_][A-Za-z0-9_]*)\b/i',
                static fn (array $m): string => 'DROP TABLE IF EXISTS "' . $m[1] . '"',
                $sql
            ) ?? $sql;
            $sql = preg_replace_callback(
                '/\bDROP\s+TABLE\s+(?!IF\s+EXISTS\b)(?!")([A-Za-z_][A-Za-z0-9_]*)\b/i',
                static fn (array $m): string => 'DROP TABLE "' . $m[1] . '"',
                $sql
            ) ?? $sql;
            $sql = preg_replace_callback(
                '/\b(UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+(?!")([A-Za-z_][A-Za-z0-9_]*)\b/i',
                static fn (array $m): string => strtoupper($m[1]) . ' "' . $m[2] . '"',
                $sql
            ) ?? $sql;
            if (preg_match('/^CREATE\\s+TABLE/i', $sql)) {
                $sql = self::convertPostgreSQLCreateTable($sql);
            } else {
                if (preg_match('/^ALTER\s+TABLE\s+"?([\w]+)"?\s+CHANGE\s+COLUMN\s+(?:IF\s+EXISTS\s+)?"?([\w]+)"?\s+"?([\w]+)"?/i', $sql, $change)) {
                    $sql = self::postgresColumnExists($change[1], $change[2])
                        ? 'ALTER TABLE "' . $change[1] . '" RENAME COLUMN "' . $change[2] . '" TO "' . $change[3] . '"'
                        : '';
                } elseif (preg_match('/^ALTER\s+TABLE\s+"?([\w]+)"?\s+MODIFY\s+COLUMN\s+"?([\w]+)"?(.*)$/is', $sql, $modify)) {
                    $sql = self::convertPostgreSQLModify($modify[1], $modify[2], $modify[3]);
                } elseif (preg_match('/^ALTER\s+TABLE\s+"?([\w]+)"?\s+DROP\s+(UNIQUE\s+)?KEY\s+(?:IF\s+EXISTS\s+)?"?([\w]+)"?/i', $sql, $dropKey)) {
                    $sql = 'DROP INDEX IF EXISTS "' . (isset($dropKey[2]) && $dropKey[2] !== '' ? 'unique_' : 'index_')
                        . $dropKey[1] . '_' . $dropKey[3] . '"';
                } else {
                    $sql = self::convertSqlTypes($sql, 'pgsql');
                    $sql = preg_replace('/\bUNSIGNED\b/i', '', $sql) ?? $sql;
                }
            }
            $sql = preg_replace('/\\bUNSIGNED\\b/i', '', $sql) ?? $sql;
            $sql = preg_replace('/\\bAUTO_INCREMENT\\b/i', 'GENERATED ALWAYS AS IDENTITY', $sql) ?? $sql;
            $sql = preg_replace('/\\bCHECK\\s*\\(json_valid\\([^)]*\\)\\)/i', '', $sql) ?? $sql;
            $sql = preg_replace('/\\bMODIFY\\s+COLUMN\\s+"([^"]+)"\\s+([^\\s]+)/i', 'ALTER COLUMN "$1" TYPE $2', $sql) ?? $sql;
            $sql = preg_replace('/\\bADD\\s+COLUMN\\s+IF\\s+NOT\\s+EXISTS\\b/i', 'ADD COLUMN IF NOT EXISTS', $sql) ?? $sql;
            $sql = preg_replace('/\\bDROP\\s+COLUMN\\s+IF\\s+EXISTS\\b/i', 'DROP COLUMN IF EXISTS', $sql) ?? $sql;
        }

        return trim($sql);
    }

    private static function convertPostgreSQLModify(string $table, string $column, string $definition): string
    {
        $definition = trim($definition);
        $type = 'TEXT';

        if (preg_match('/^([a-zA-Z]+(?:\([^)]*\))?)/', $definition, $typeMatch) === 1) {
            $type = self::convertSqlTypes($typeMatch[1], 'pgsql');
            $type = preg_replace('/\bUNSIGNED\b/i', '', $type) ?? $type;
            $type = trim($type);
        }

        $using = '';
        if (strtolower($type) === 'inet') {
            $using = ' USING "' . $column . '"::inet';
        } elseif (strtolower($type) === 'uuid') {
            $using = ' USING "' . $column . '"::uuid';
        }
        $statements = ['ALTER TABLE "' . $table . '" ALTER COLUMN "' . $column . '" TYPE ' . $type . $using];

        if (preg_match('/\bNOT\s+NULL\b/i', $definition)) {
            $statements[] = 'ALTER TABLE "' . $table . '" ALTER COLUMN "' . $column . '" SET NOT NULL';
        } elseif (preg_match('/\bNULL\b/i', $definition)) {
            $statements[] = 'ALTER TABLE "' . $table . '" ALTER COLUMN "' . $column . '" DROP NOT NULL';
        }

        if (preg_match('/\bDEFAULT\s+(\'(?:\'\'|[^\'])*\'|[^\s]+)/i', $definition, $default)) {
            $statements[] = 'ALTER TABLE "' . $table . '" ALTER COLUMN "' . $column . '" SET DEFAULT ' . $default[1];
        }

        if (preg_match('/\bAUTO_INCREMENT\b/i', $definition) && ! self::postgresColumnIsIdentity($table, $column)) {
            $statements[] = 'ALTER TABLE "' . $table . '" ALTER COLUMN "' . $column . '" ADD GENERATED ALWAYS AS IDENTITY';
        }

        return implode('; ', $statements);
    }

    private static function postgresColumnIsIdentity(string $table, string $column): bool
    {
        try {
            $rows = self::select(
                'SELECT is_identity FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
                [$table, $column]
            );

            return $rows !== [] && strtoupper((string) ($rows[0]->is_identity ?? 'NO')) === 'YES';
        } catch (\Throwable) {
            return false;
        }
    }

    private static function postgresColumnExists(string $table, string $column): bool
    {
        try {
            $rows = self::select(
                'SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
                [$table, $column]
            );

            return $rows !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    private static function convertSqlTypes(string $sql, string $driver): string
    {
        $sql = preg_replace('/\b(?:big|medium|small)?int(?:\(\d+\))?(?:\s+unsigned)?/i', $driver === 'sqlite' ? 'INTEGER' : 'BIGINT', $sql) ?? $sql;
        $sql = preg_replace('/\btinyint(?:\(\d+\))?(?:\s+unsigned)?/i', $driver === 'sqlite' ? 'INTEGER' : 'SMALLINT', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:long|medium|tiny)text\b/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\bvarchar\(\d+\)/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/(?<=\s)inet(?:4|6)(?=\s)/i', 'INET', $sql) ?? $sql;
        $sql = preg_replace('/(?<=\s)uuid(?=\s)/i', 'UUID', $sql) ?? $sql;
        $sql = preg_replace('/(?<!["`])\bdatetime\b(?!["`])/i', 'TIMESTAMP', $sql) ?? $sql;
        $sql = preg_replace('/\b(?:float|double)(?:\s+unsigned)?/i', 'NUMERIC', $sql) ?? $sql;
        return preg_replace('/\bdecimal\(([^)]*)\)(?:\s+unsigned)?/i', 'NUMERIC($1)', $sql) ?? $sql;
    }

    private static function convertSQLiteCreateTable(string $sql): string
    {
        [$sql, $indexes] = self::stripTableKeys($sql, 'sqlite');
        $sql = self::convertCreateTableColumns($sql, 'sqlite');
        $sql = preg_replace('/,\s*\n\s*\)/', "\n)", $sql) ?? $sql;

        foreach ($indexes as $index) {
            $sql .= ";\n" . $index;
        }

        return $sql;
    }

    private static function convertPostgreSQLCreateTable(string $sql): string
    {
        [$sql, $indexes] = self::stripTableKeys($sql, 'pgsql');
        $sql = self::convertCreateTableColumns($sql, 'pgsql');
        $sql = preg_replace('/"date"\s+date\s+NOT\s+NULL\s+DEFAULT\s+0\b/i', '"date" date NOT NULL DEFAULT \'1970-01-01\'', $sql) ?? $sql;
        $sql = preg_replace('/"date"\s+date\s+DEFAULT\s+0\b/i', '"date" date DEFAULT \'1970-01-01\'', $sql) ?? $sql;
        $sql = preg_replace('/,\s*\n\s*\)/', "\n)", $sql) ?? $sql;

        foreach ($indexes as $index) {
            $sql .= ";\n" . $index;
        }

        return $sql;
    }

    private static function convertCreateTableColumns(string $sql, string $driver): string
    {
        $sql = self::convertSqlTypes($sql, $driver);

        if ($driver === 'sqlite') {
            $sql = preg_replace('/\bAUTO_INCREMENT\b/i', 'PRIMARY KEY AUTOINCREMENT', $sql) ?? $sql;
        } else {
            $sql = preg_replace('/\bAUTO_INCREMENT\b/i', 'GENERATED ALWAYS AS IDENTITY', $sql) ?? $sql;
        }

        $sql = preg_replace('/\bUNSIGNED\b/i', '', $sql) ?? $sql;
        return preg_replace('/\s+CHECK\s*\(json_valid\([^)]+\)\)/i', '', $sql) ?? $sql;
    }

    private static function stripTableKeys(string $sql, string $driver): array
    {
        $table = preg_match('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"?([\w]+)"?/i', $sql, $match) === 1
            ? $match[1]
            : '';
        $indexes = [];

        $sql = preg_replace_callback(
            '/,\s*(UNIQUE\s+)?KEY\s+(?:IF\s+NOT\s+EXISTS\s+)?"?([\w]+)"?\s*\(([^)]*)\)/i',
            static function (array $m) use (&$indexes, $table): string {
                if ($table !== '') {
                    $unique = isset($m[1]) && $m[1] !== '';
                    $indexes[] = ($unique ? 'CREATE UNIQUE INDEX' : 'CREATE INDEX')
                        . ' IF NOT EXISTS "' . ($unique ? 'unique_' : 'index_') . $table . '_' . $m[2]
                        . '" ON "' . $table . '" (' . trim($m[3]) . ')';
                }

                return '';
            },
            $sql
        ) ?? $sql;

        $sql = preg_replace_callback(
            '/,\s*(UNIQUE\s+)?KEY\s*\(([^)]*)\)/i',
            static function (array $m) use (&$indexes, $table): string {
                if ($table !== '') {
                    $suffix = preg_replace('/[^a-zA-Z0-9]+/', '_', trim($m[2]));
                    $unique = isset($m[1]) && $m[1] !== '';
                    $indexes[] = ($unique ? 'CREATE UNIQUE INDEX' : 'CREATE INDEX')
                        . ' IF NOT EXISTS "' . ($unique ? 'unique_' : 'index_') . $table . '_' . $suffix
                        . '" ON "' . $table . '" (' . trim($m[2]) . ')';
                }

                return '';
            },
            $sql
        ) ?? $sql;

        $lines = preg_split('/\r?\n/', $sql) ?: [];
        $kept = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (preg_match('/^KEY\s*\(([^)]*)\)/i', $trimmed)) {
                if ($table !== '' && preg_match('/^KEY\s*\(([^)]*)\)/i', $trimmed, $unnamedKey) === 1) {
                    $indexName = 'key_' . $table . '_' . preg_replace('/[^a-zA-Z0-9]+/', '_', trim($unnamedKey[1]));
                    $indexes[] = 'CREATE INDEX IF NOT EXISTS "' . $indexName . '" ON "' . $table . '" (' . trim($unnamedKey[1]) . ')';
                }
                continue;
            }
            if (preg_match('/^UNIQUE\s+KEY\s*\(([^)]*)\)/i', $trimmed, $unnamedUnique)) {
                if ($table !== '') {
                    $indexes[] = 'CREATE UNIQUE INDEX IF NOT EXISTS "unique_' . $table . '_'
                        . preg_replace('/[^a-zA-Z0-9]+/', '_', trim($unnamedUnique[1]))
                        . '" ON "' . $table . '" (' . trim($unnamedUnique[1]) . ')';
                }
                continue;
            }
            if (preg_match('/^(UNIQUE\s+)?KEY\s+(?:IF\s+NOT\s+EXISTS\s+)?"?([^"\s]+)"?\s*\(([^)]*)\)/i', $trimmed, $key)) {
                if ($table !== '') {
                    $unique = isset($key[1]) && $key[1] !== '';
                    $prefix = $unique ? 'CREATE UNIQUE INDEX' : 'CREATE INDEX';
                    $namePrefix = $unique ? 'unique_' : 'index_';
                    $indexes[] = $prefix . ' IF NOT EXISTS "' . $namePrefix . $table . '_' . $key[2] . '" ON "' . $table . '" (' . trim($key[3]) . ')';
                }
                continue;
            }
            if (preg_match('/^CONSTRAINT\b/i', $trimmed)) {
                continue;
            }
            if ($driver === 'sqlite' && preg_match('/^PRIMARY\s+KEY\b/i', $trimmed)) {
                continue;
            }
            $kept[] = $line;
        }

        return [implode("\n", $kept), $indexes];
    }

    private static function prepareSQLiteStatements(string $statement): array
    {
        if (preg_match('/^ALTER\s+TABLE\s+"?([\w]+)"?\s+CHANGE\s+COLUMN\s+(?:IF\s+EXISTS\s+)?"?([\w]+)"?\s+"?([\w]+)"?/i', $statement, $change)) {
            if (! self::sqliteColumnExists($change[1], $change[2])) {
                return [];
            }
            if (self::sqliteColumnExists($change[1], $change[3])) {
                return [];
            }

            return ['ALTER TABLE "' . $change[1] . '" RENAME COLUMN "' . $change[2] . '" TO "' . $change[3] . '"'];
        }

        if (preg_match('/^ALTER\s+TABLE\s+"?([\w]+)"?\s+MODIFY\s+COLUMN\s+"?([\w]+)"?\s+(.*)$/is', $statement, $modify)) {
            return self::rebuildSQLiteColumn($modify[1], $modify[2], $modify[3]);
        }

        if (preg_match('/^ALTER\s+TABLE\s+"?[\w]+"?\s+(?:CHANGE|RENAME)\s+COLUMN\b/i', $statement)
            || preg_match('/^ALTER\s+TABLE\s+"?[\w]+"?\s+CHANGE\s+COLUMN\b/i', $statement)) {
            return [];
        }

        if (preg_match('/^ALTER\s+TABLE\s+"?[\w]+"?\s+DROP\s+(?:UNIQUE\s+)?KEY\b/i', $statement)) {
            return [];
        }

        if (preg_match('/^ALTER\s+TABLE\s+"?([\w]+)"?\s+DROP\s+COLUMN\s+(.*)$/i', $statement, $match)) {
            $columns = preg_split('/\s*,\s*DROP\s+COLUMN\s+/i', $match[2]) ?: [];
            $prepared = [];

            foreach ($columns as $column) {
                $column = trim(preg_replace('/^(?:IF\s+EXISTS\s+)?"?([\w]+)"?.*$/i', '$1', $column) ?? $column, '"');
                if (! self::sqliteColumnExists($match[1], $column)) {
                    continue;
                }
                foreach (self::sqliteIndexesForColumn($match[1], $column) as $index) {
                    $prepared[] = 'DROP INDEX IF EXISTS "' . str_replace('"', '""', $index) . '"';
                }
                $prepared[] = 'ALTER TABLE "' . $match[1] . '" DROP COLUMN "' . $column . '"';
            }

            return $prepared;
        }

        if (preg_match('/^ALTER\s+TABLE\s+"?([\w]+)"?\s+ADD\s+COLUMN\s+"?([\w]+)"?/i', $statement, $match)) {
            if (self::sqliteColumnExists($match[1], $match[2])) {
                return [];
            }
        }

        return [$statement];
    }

    private static function rebuildSQLiteColumn(string $table, string $column, string $definition): array
    {
        if (! self::sqliteColumnExists($table, $column)) {
            return [];
        }

        $tableRows = self::select(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table]
        );

        if ($tableRows === []) {
            return [];
        }

        $createSql = (string) ($tableRows[0]->sql ?? '');
        if ($createSql === '') {
            return [];
        }

        $type = 'TEXT';
        if (preg_match('/^([a-zA-Z]+(?:\([^)]*\))?)/', trim($definition), $typeMatch) === 1) {
            $type = trim(self::convertSqlTypes($typeMatch[1], 'sqlite'));
        }

        $target = '"' . str_replace('"', '""', $column) . '" ' . $type;
        $existingColumnRows = self::select('PRAGMA table_info("' . str_replace('"', '""', $table) . '")');
        foreach ($existingColumnRows as $existingColumn) {
            if ((string) ($existingColumn->name ?? '') === $column && (int) ($existingColumn->pk ?? 0) === 1) {
                $target .= ' PRIMARY KEY';
                if (stripos((string) ($existingColumn->type ?? ''), 'INT') !== false) {
                    $target .= ' AUTOINCREMENT';
                }
                break;
            }
        }
        if (preg_match('/\bNOT\s+NULL\b/i', $definition)) {
            $target .= ' NOT NULL';
        }
        if (preg_match('/\bDEFAULT\s+(\'(?:\'\'|[^\'])*\'|[^\s]+)/i', $definition, $default)) {
            $target .= ' DEFAULT ' . $default[1];
        }

        $lines = preg_split('/\r?\n/', $createSql) ?: [];
        $replacementCount = 0;
        $columnPrefix = '"' . str_replace('"', '""', $column) . '"';

        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*' . preg_quote($columnPrefix, '/') . '\s+/i', $line) !== 1) {
                continue;
            }

            preg_match('/^(\s*)/', $line, $indentMatch);
            $indent = $indentMatch[1] ?? '';
            $trailingComma = str_ends_with(rtrim($line), ',') ? ',' : '';
            $lines[$index] = $indent . $target . $trailingComma;
            $replacementCount++;
            break;
        }
        $newCreateSql = implode("\n", $lines);

        if ($replacementCount !== 1) {
            throw new \RuntimeException('Could not rebuild SQLite column "' . $table . '.' . $column . '"');
        }

        $indexRows = self::select(
            "SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL",
            [$table]
        );
        $indexSql = [];
        foreach ($indexRows as $index) {
            if (is_string($index->sql) && $index->sql !== '') {
                $indexSql[] = $index->sql;
            }
        }

        $columnRows = self::select('PRAGMA table_info("' . str_replace('"', '""', $table) . '")');
        $columns = [];
        foreach ($columnRows as $columnRow) {
            $name = (string) ($columnRow->name ?? '');
            if ($name !== '') {
                $columns[] = '"' . str_replace('"', '""', $name) . '"';
            }
        }

        $oldTable = '__sspanel_rebuild_' . bin2hex(random_bytes(6));
        $quotedOld = '"' . str_replace('"', '""', $oldTable) . '"';
        $quotedTable = '"' . str_replace('"', '""', $table) . '"';
        $columnList = implode(', ', $columns);

        $statements = [
            'PRAGMA foreign_keys = OFF',
            'ALTER TABLE ' . $quotedTable . ' RENAME TO ' . $quotedOld,
            $newCreateSql,
            'INSERT INTO ' . $quotedTable . ' (' . $columnList . ') SELECT ' . $columnList . ' FROM ' . $quotedOld,
            'DROP TABLE ' . $quotedOld,
        ];
        foreach ($indexSql as $sql) {
            $statements[] = $sql;
        }
        $statements[] = 'PRAGMA foreign_keys = ON';

        return $statements;
    }

    private static function sqliteColumnExists(string $table, string $column): bool
    {
        $quotedTable = str_replace('"', '""', $table);
        $rows = self::select('PRAGMA table_info("' . $quotedTable . '")');

        foreach ($rows as $row) {
            if ((string) ($row->name ?? '') === $column) {
                return true;
            }
        }

        return false;
    }

    private static function sqliteIndexesForColumn(string $table, string $column): array
    {
        $quotedTable = str_replace('"', '""', $table);
        $indexes = self::select('PRAGMA index_list("' . $quotedTable . '")');
        $matching = [];

        foreach ($indexes as $index) {
            $indexName = (string) ($index->name ?? '');
            $quotedIndex = str_replace('"', '""', $indexName);
            $columns = self::select('PRAGMA index_info("' . $quotedIndex . '")');

            foreach ($columns as $indexColumn) {
                if ((string) ($indexColumn->name ?? '') === $column) {
                    $matching[] = $indexName;
                    break;
                }
            }
        }

        return $matching;
    }
}
