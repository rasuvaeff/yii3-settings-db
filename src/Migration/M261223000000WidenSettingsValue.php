<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3SettingsDb\Migration;

use Rasuvaeff\Yii3SettingsDb\SettingsTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * Widens `value` to `LONGTEXT` on MySQL and MariaDB, where `TEXT` ends at
 * 65,535 bytes.
 *
 * MariaDB loses a longer value without an error, even in strict mode: `set()`
 * is an `INSERT … SELECT … ON DUPLICATE KEY UPDATE`, and it stores the length
 * modulo 65,536. A secret gets there earlier, since the stored ciphertext is
 * longer than the plaintext.
 *
 * Only a `text` column on the MySQL driver is changed. A column already widened
 * by hand is left alone, so nobody pays for a second table rebuild and a
 * `longtext` is never narrowed. PostgreSQL and SQLite do not limit `text`.
 *
 * `down()` keeps the wider column: narrowing it could cut stored data.
 *
 * @api
 */
final readonly class M261223000000WidenSettingsValue implements RevertibleMigrationInterface, TransactionalMigrationInterface
{
    public function __construct(
        private SettingsTableName $table = new SettingsTableName(),
    ) {}

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        $db = $b->getDb();

        if ($db->getDriverName() !== 'mysql') {
            return;
        }

        if ($db->getTableSchema($this->table->value, true)?->getColumn('value')?->getDbType() !== 'text') {
            return;
        }

        $b->alterColumn($this->table->value, 'value', 'longtext NOT NULL');
    }

    #[\Override]
    public function down(MigrationBuilder $b): void {}
}
