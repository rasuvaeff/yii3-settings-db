<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3SettingsDb\Tests\Integration;

use Rasuvaeff\Yii3Settings\SettingDefinition;
use Rasuvaeff\Yii3Settings\SettingType;
use Rasuvaeff\Yii3SettingsDb\Crypto\KeyRing;
use Rasuvaeff\Yii3SettingsDb\Crypto\SodiumCipher;
use Rasuvaeff\Yii3SettingsDb\DbSettingsProvider;
use Rasuvaeff\Yii3SettingsDb\Migration\M260605120000CreateSettingsTable;
use Rasuvaeff\Yii3SettingsDb\Migration\M261223000000WidenSettingsValue;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;
use Yiisoft\Db\Pgsql\Connection as PgsqlConnection;
use Yiisoft\Db\Pgsql\Driver as PgsqlDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The bundled migrations are otherwise only ever applied to SQLite, which has
 * no limit on `text`. Runs only when `SETTINGS_TEST_DB` names a live server;
 * the ungated `database-integration` matrix job in CI supplies both.
 */
#[Test]
#[CoversNothing]
final class CrossDatabaseMigrationTest
{
    public function migrationsApplyAndRevertOnConfiguredDatabase(): void
    {
        $database = getenv('SETTINGS_TEST_DB');

        if (!in_array($database, ['mysql', 'mariadb', 'pgsql'], strict: true)) {
            Assert::true($database === false || $database === '');

            return;
        }

        $db = $this->connection($database);
        $db->open();

        try {
            $db->createCommand('DROP TABLE IF EXISTS settings')->execute();

            $create = new M260605120000CreateSettingsTable();
            $builder = new MigrationBuilder(db: $db, informer: new NullMigrationInformer());
            $create->up($builder);

            $provider = $this->provider($db);
            $provider->set('page.html', 'kept');

            $this->valueIsWidenedOnceAndNeverNarrowed($database, $db, $builder);
            Assert::same($provider->get('page.html'), 'kept');

            // over the 65,535 bytes a MySQL `text` holds, on insert and on
            // update; MariaDB used to store the length modulo 65,536 (#45)
            foreach (['page.html', 'page.new', 'api.token'] as $key) {
                $long = str_repeat('x', 70_000) . $key;
                $provider->set($key, $long);
                Assert::true($provider->get($key) === $long);
            }

            $this->readsAgreeWithWrites($provider);
            $this->textTheServerWouldChangeIsRefused($database, $provider);

            $create->down($builder);
            Assert::null($db->getTableSchema('settings', true));
        } finally {
            $db->createCommand('DROP TABLE IF EXISTS settings')->execute();
            $db->close();
        }
    }

    private function readsAgreeWithWrites(DbSettingsProvider $provider): void
    {
        $provider->setMany(['vat.rate' => 1234567.891234567, 'page.new' => 'new', 'page.html' => 'html']);

        Assert::same($provider->getByPrefix('page.'), ['page.html' => 'html', 'page.new' => 'new']);
        Assert::same($provider->get('vat.rate'), 1234567.891234567);
    }

    private function textTheServerWouldChangeIsRefused(string $database, DbSettingsProvider $provider): void
    {
        $provider->set('page.html', 'before');

        foreach ($database === 'pgsql' ? ["a\xff", "a\0b"] : ["a\xff"] as $text) {
            try {
                $provider->set('page.html', $text);
                Assert::fail('expected an InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                Assert::same($provider->get('page.html'), 'before');
            }
        }

        if ($database !== 'pgsql') {
            $provider->set('page.html', "a\0b");
            Assert::same($provider->get('page.html'), "a\0b");
        }
    }

    private function provider(ConnectionInterface $db): DbSettingsProvider
    {
        return new DbSettingsProvider(
            db: $db,
            definitions: [
                'page.html' => new SettingDefinition(key: 'page.html', type: SettingType::String, default: ''),
                'page.new' => new SettingDefinition(key: 'page.new', type: SettingType::String, default: ''),
                'vat.rate' => new SettingDefinition(key: 'vat.rate', type: SettingType::Float, default: 0.0),
                'api.token' => new SettingDefinition(key: 'api.token', type: SettingType::String, default: '', secret: true),
            ],
            cipher: new SodiumCipher(new KeyRing(keys: ['k1' => str_repeat('k', 32)], activeKeyId: 'k1')),
        );
    }

    private function valueIsWidenedOnceAndNeverNarrowed(string $database, ConnectionInterface $db, MigrationBuilder $builder): void
    {
        $widen = new M261223000000WidenSettingsValue();
        $valueType = static fn(): ?string => $db->getTableSchema('settings', true)?->getColumn('value')?->getDbType();

        if ($database !== 'pgsql') {
            $db->createCommand('ALTER TABLE settings MODIFY `value` MEDIUMTEXT NOT NULL')->execute();
            $widen->up($builder);
            Assert::same($valueType(), 'mediumtext');
            $db->createCommand('ALTER TABLE settings MODIFY `value` TEXT NOT NULL')->execute();
        }

        $widen->up($builder);
        $widen->down($builder);
        Assert::same($valueType(), $database === 'pgsql' ? 'text' : 'longtext');
        Assert::true($db->getTableSchema('settings', true)?->getColumn('value')?->isNotNull());
    }

    private function connection(string $database): ConnectionInterface
    {
        $cache = new SchemaCache(psrCache: new MemorySimpleCache());
        $mysqlPort = $database === 'mariadb'
            ? (getenv('SETTINGS_TEST_MARIADB_PORT') ?: '3307')
            : (getenv('SETTINGS_TEST_MYSQL_PORT') ?: '3306');
        $pgsqlPort = getenv('SETTINGS_TEST_PGSQL_PORT') ?: '5432';

        return $database !== 'pgsql'
            ? new MysqlConnection(
                driver: new MysqlDriver(
                    dsn: sprintf('mysql:host=127.0.0.1;port=%s;dbname=settings;charset=utf8mb4', $mysqlPort),
                    username: 'root',
                    password: 'settings',
                ),
                schemaCache: $cache,
            )
            : new PgsqlConnection(
                driver: new PgsqlDriver(
                    dsn: sprintf('pgsql:host=127.0.0.1;port=%s;dbname=settings', $pgsqlPort),
                    username: 'postgres',
                    password: 'settings',
                ),
                schemaCache: $cache,
            );
    }
}
