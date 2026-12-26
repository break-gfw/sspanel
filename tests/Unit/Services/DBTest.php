<?php

declare(strict_types=1);

use App\Services\DB;

beforeEach(function () {
    resetEnv();
});

afterEach(function () {
    resetEnv();
});

it('propagates connection failures', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_driver'] = 'mariadb';
    $_ENV['db_host'] = '127.0.0.1';
    $_ENV['db_socket'] = '';
    $_ENV['db_port'] = 1;

    expect(fn () => DB::init())->toThrow(PDOException::class);
});

it('gets config with read/write split enabled', function () {
    $_ENV['enable_db_rw_split'] = true;
    $_ENV['db_driver'] = 'mariadb';
    $_ENV['read_db_hosts'] = 'localhost';
    $_ENV['write_db_host'] = 'localhost';
    $_ENV['db_database'] = 'test_db';
    $_ENV['db_username'] = 'username';
    $_ENV['db_password'] = 'password';
    $_ENV['db_charset'] = 'utf8';
    $_ENV['db_collation'] = 'utf8_unicode_ci';
    $_ENV['db_prefix'] = '';
    $_ENV['db_port'] = '3306';

    $expected = [
        'driver' => 'mariadb',
        'read' => [
            'host' => 'localhost',
        ],
        'write' => [
            'host' => 'localhost',
        ],
        'sticky' => true,
        'database' => 'test_db',
        'username' => 'username',
        'password' => 'password',
        'charset' => 'utf8',
        'collation' => 'utf8_unicode_ci',
        'prefix' => '',
        'port' => '3306',
    ];

    $result = DB::getConfig();
    expect($result)->toBe($expected);
});

it('gets config with read/write split disabled', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_driver'] = 'mariadb';
    $_ENV['db_host'] = 'localhost';
    $_ENV['db_socket'] = '/tmp/mysql.sock';
    $_ENV['db_database'] = 'test_db';
    $_ENV['db_username'] = 'username';
    $_ENV['db_password'] = 'password';
    $_ENV['db_charset'] = 'utf8';
    $_ENV['db_collation'] = 'utf8_unicode_ci';
    $_ENV['db_prefix'] = '';
    $_ENV['db_port'] = '3306';

    $expected = [
        'driver' => 'mariadb',
        'host' => 'localhost',
        'unix_socket' => '/tmp/mysql.sock',
        'database' => 'test_db',
        'username' => 'username',
        'password' => 'password',
        'charset' => 'utf8',
        'collation' => 'utf8_unicode_ci',
        'prefix' => '',
        'port' => '3306',
    ];

    $result = DB::getConfig();
    expect($result)->toBe($expected);
});

it('gets mysql config', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_driver'] = 'mysql';
    $_ENV['db_host'] = 'localhost';
    $_ENV['db_socket'] = '';
    $_ENV['db_database'] = 'test_db';
    $_ENV['db_username'] = 'username';
    $_ENV['db_password'] = 'password';
    $_ENV['db_charset'] = 'utf8mb4';
    $_ENV['db_collation'] = 'utf8mb4_unicode_ci';
    $_ENV['db_prefix'] = '';
    $_ENV['db_port'] = '3306';

    expect(DB::getConfig()['driver'])->toBe('mysql');
});

it('gets postgres config', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_driver'] = 'postgresql';
    $_ENV['db_host'] = 'localhost';
    $_ENV['db_database'] = 'test_db';
    $_ENV['db_username'] = 'username';
    $_ENV['db_password'] = 'password';
    $_ENV['db_prefix'] = '';
    $_ENV['db_port'] = '5432';

    expect(DB::getConfig())->toMatchArray([
        'driver' => 'pgsql',
        'host' => 'localhost',
        'database' => 'test_db',
        'port' => '5432',
    ]);
});

it('gets sqlite config', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_driver'] = 'sqlite';
    $_ENV['db_database'] = '/tmp/sspanel.sqlite';
    $_ENV['db_prefix'] = '';

    expect(DB::getConfig())->toBe([
        'driver' => 'sqlite',
        'database' => '/tmp/sspanel.sqlite',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
});

it('resolves relative sqlite paths from the project root', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_driver'] = 'sqlite';
    $_ENV['db_database'] = 'storage/test.sqlite';
    $_ENV['db_prefix'] = '';

    expect(DB::getConfig()['database'])->toBe(BASE_PATH . '/storage/test.sqlite');
});

it('runs the initial migration on sqlite', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_driver'] = 'sqlite';
    $_ENV['db_database'] = ':memory:';
    $_ENV['db_prefix'] = '';

    DB::init();

    $migration = require dirname(__DIR__, 3) . '/db/migrations/2023020100-init.php';
    $migration->up();

    expect(DB::tableExists('announcement'))->toBeTrue()
        ->and(DB::tableExists('user'))->toBeTrue()
        ->and(DB::tableExists('config'))->toBeTrue();

    $idColumn = DB::select('PRAGMA table_info("config")')[0];
    expect((int) $idColumn->pk)->toBeGreaterThanOrEqual(1);

    expect(DB::select('PRAGMA index_list("config")'))->not->toBe([]);
});

it('runs all migrations on sqlite', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_driver'] = 'sqlite';
    $_ENV['db_database'] = ':memory:';
    $_ENV['db_prefix'] = '';

    DB::init();

    foreach (glob(dirname(__DIR__, 3) . '/db/migrations/*.php') as $migrationFile) {
        $migration = require $migrationFile;
        $migration->up();
    }

    expect(DB::tableExists('mfa_devices'))->toBeTrue()
        ->and(DB::tableExists('syslog'))->toBeTrue();

    $configColumns = DB::select('PRAGMA table_info("config")');
    expect((int) $configColumns[0]->pk)->toBeGreaterThanOrEqual(1);

    $syslogColumns = DB::select('PRAGMA table_info("syslog")');
    $syslogNames = array_map(static fn (object $column): string => (string) $column->name, $syslogColumns);
    expect($syslogNames)->toContain('datetime');

    $configIndexes = DB::select('PRAGMA index_list("config")');
    expect($configIndexes)->not->toBe([]);
});

it('preserves postgres primary keys indexes and modify clauses', function () {
    $method = new ReflectionMethod(DB::class, 'convertMigrationSql');

    $create = $method->invoke(
        null,
        'CREATE TABLE `config` (`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `item` varchar(255), PRIMARY KEY (`id`), KEY `item` (`item`)) ENGINE=InnoDB;',
        'pgsql'
    );

    expect($create)->toContain('PRIMARY KEY')
        ->and($create)->toContain('CREATE INDEX')
        ->and($create)->not->toContain('KEY `');

    $modify = $method->invoke(
        null,
        'ALTER TABLE `user` MODIFY COLUMN `money` decimal(12,2) NOT NULL DEFAULT 0.00',
        'pgsql'
    );

    expect($modify)->toContain('ALTER COLUMN "money" TYPE')
        ->and($modify)->toContain('SET NOT NULL')
        ->and($modify)->toContain('SET DEFAULT');
});

it('runs all migrations on postgres', function () {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql is not installed');
    }

    $database = 'sspanel_test_' . bin2hex(random_bytes(6));
    try {
        $maintenance = new PDO(
            'pgsql:host=127.0.0.1;port=5432;dbname=postgres',
            'sspanel_test',
            'sspanel_test'
        );
    } catch (PDOException $e) {
        $this->markTestSkipped('PostgreSQL test server is unavailable: ' . $e->getMessage());
    }
    $maintenance->exec('CREATE DATABASE "' . $database . '"');

    try {
        $_ENV['enable_db_rw_split'] = false;
        $_ENV['db_driver'] = 'pgsql';
        $_ENV['db_host'] = '127.0.0.1';
        $_ENV['db_port'] = '5432';
        $_ENV['db_database'] = $database;
        $_ENV['db_username'] = 'sspanel_test';
        $_ENV['db_password'] = 'sspanel_test';
        $_ENV['db_prefix'] = '';

        DB::init();

        foreach (glob(dirname(__DIR__, 3) . '/db/migrations/*.php') as $migrationFile) {
            $migration = require $migrationFile;
            $migration->up();
        }

        expect(DB::tableExists('config'))->toBeTrue()
            ->and(DB::tableExists('announcement'))->toBeTrue()
            ->and(DB::tableExists('mfa_devices'))->toBeTrue();

        $identity = DB::select(
            "SELECT is_identity FROM information_schema.columns WHERE table_name = 'announcement' AND column_name = 'id'"
        );
        expect($identity)->not->toBe([])
            ->and((string) $identity[0]->is_identity)->toBe('YES');

        $configIndexes = DB::select(
            "SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'config'"
        );
        expect($configIndexes)->not->toBe([]);

        $incrementalIndexes = DB::select(
            "SELECT tablename, indexname FROM pg_indexes
         WHERE schemaname = current_schema()
           AND tablename IN ('announcement', 'docs')
           AND indexname LIKE '%_status'"
        );
        expect($incrementalIndexes)->toHaveCount(2);
    } finally {
        $maintenance->exec('DROP DATABASE IF EXISTS "' . $database . '" WITH (FORCE)');
    }
});

it('uses table-qualified names for duplicate migration index names', function () {
    $method = new ReflectionMethod(DB::class, 'convertMigrationSql');

    $one = $method->invoke(
        null,
        'CREATE TABLE `config` (`id` bigint, `status` tinyint, KEY `status` (`status`))',
        'pgsql'
    );
    $two = $method->invoke(
        null,
        'CREATE TABLE `product` (`id` bigint, `status` tinyint, KEY `status` (`status`))',
        'pgsql'
    );

    expect($one)->toContain('index_config_status')
        ->and($two)->toContain('index_product_status')
        ->and($one)->not->toContain('index_status');
});

it('uses table-qualified names for incremental indexes and drops', function () {
    $method = new ReflectionMethod(DB::class, 'convertMigrationSql');

    $announcement = $method->invoke(
        null,
        'ALTER TABLE announcement ADD KEY IF NOT EXISTS `status` (`status`)',
        'pgsql'
    );
    $docs = $method->invoke(
        null,
        'ALTER TABLE docs ADD KEY IF NOT EXISTS `status` (`status`)',
        'pgsql'
    );
    $drop = $method->invoke(
        null,
        'ALTER TABLE invoice DROP KEY IF EXISTS `type`',
        'pgsql'
    );

    expect($announcement)->toContain('index_announcement_status')
        ->and($docs)->toContain('index_docs_status')
        ->and($announcement)->not->toBe($docs)
        ->and($drop)->toContain('DROP INDEX IF EXISTS "index_invoice_type"');
});
