# AGENTS.md — yii3-settings-db

Guidance for AI agents working on this package. Read before changing code.

## What this is

Database-backed writable settings provider for Yii3. Implements
`WritableSettingsProvider` from `rasuvaeff/yii3-settings`, stores runtime
setting overrides in a `settings` table, and leaves types/defaults in core
`SettingDefinition` config. Namespace: `Rasuvaeff\Yii3SettingsDb`.

Public API: `DbSettingsProvider`, `Console\ReencryptSettingsCommand`,
`Exception\InvalidSettingRowException`.
`SettingRowMapper` is `@internal` and is the only place that knows DB row ↔ typed
setting conversion. The package ships a `yiisoft/db-migration` migration in
`src/Migration/` and Yii3 config-plugin wiring in `config/`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Unknown or invalid data must fail loudly.** Unknown key →
   `UnknownSettingException`; invalid stored DB row → `InvalidSettingRowException`.
   Never silently skip bad rows.
4. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
```

`composer.lock` is gitignored (library).

## Invariants & gotchas

- **The table name is a VO, not a string, because `Injector` cannot resolve a
  scalar.** `yiisoft/db-migration` builds migrations via `Injector::make()`,
  which resolves arguments by name or by type and never reads a container
  definition keyed by the migration's own class. That is why the 1.x recipe
  `M...::class => ['__construct()' => ['table' => …]]` silently did nothing —
  and why adding it made `Yiisoft\Di\Container` fatal at build time (the global
  class was not autoloadable until the runner required the file). Never
  reintroduce a scalar `string $table` on a migration.
- **One source of truth for the name.** `config/di.php` builds
  `SettingsTableName` from `table_prefix` + `table` params and passes it to both
  the provider and the migration.
- Migrations live in `src/Migration/` and are therefore covered by cs, psalm and
  infection. `MigrationTableNameTest` asserts the column set — without it,
  `ArrayItemRemoval` mutants in `createTable` escape and the MSI gate fails.
- `M261223000000WidenSettingsValue` acts on the MySQL driver only: `TEXT` ends at
  65,535 bytes there, and MariaDB truncates an upsert silently (#45). The
  `database-integration` CI job checks it on MySQL, MariaDB and PostgreSQL.
- `setSourceNamespaces()` registration works as of `yiisoft/db-migration` ^2.1.
  Earlier releases (≤ 2.0.1) matched the PSR-4 map by string prefix, so
  `Rasuvaeff\Yii3SettingsDb\Migration` resolved into the core package and
  discovery silently found zero — see the README.
- `composer test` runs only the Unit suite; `composer mutation` runs every
  suite. An integration test left pointing at `migrations/` passes the first and
  fails the second.
- Identifier patterns are anchored with `\z`, not `$`: PCRE's `$` also matches
  before a trailing newline.
- `has()` means "key is declared in definitions", not "row exists in DB".
- `get()` with no DB row delegates to the optional `fallback` provider; with no
  fallback it returns `SettingDefinition::default`.
- `set()` and `remove()` still validate the key against definitions.
- Explicit config `values` must stay working in Yii3 integration: `di.php` builds
  `DbSettingsProvider` with a `ConfigSettingsProvider` fallback (precedence: DB row
  > config value > default). Do **not** reintroduce `ChainSettingsProvider([Db, Config])` —
  the DB provider's `has()` is always true for defined keys, so the chain would
  shadow the config provider and silently drop `values`.
- DI ownership: this package binds `WritableSettingsProvider` and `SettingsProvider`
  only. The `Settings` facade is bound by the core (`rasuvaeff/yii3-settings` ^2.0).
  Do **not** re-bind `Settings` here — two vendor packages binding it (or
  `SettingsProvider`) in the `di` group trigger a `yiisoft/config` `Duplicate key`
  error.
- **Never write a column name into a condition by hand.** `"key"` is a string on
  MySQL and MariaDB, so `getByPrefix()` matched nothing there (#48). Use array
  conditions; `CrossDatabaseMigrationTest` reads and writes on the real servers.
- **`reencryptSecrets()` updates a row only while it still holds the value that was
  read**, otherwise it reverts a secret saved during the run. After a lost race
  the row is read again, a bounded number of times: inside a caller's snapshot
  the second read shows the old value for ever.
- The envelope is parsed from its end, because a key id may contain colons.
- `setMany()` writes in key order; keep the sort, it prevents deadlocks.
- Row mapping is strict for stored ints/floats/arrays; malformed data throws
  `InvalidSettingRowException`.
- Cache is delegated to core `CachedSettingsProvider`; DB writes do not auto-clear cache.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.

## When you finish

- Update `README.md` (and `examples/` if usage changed); update `CHANGELOG.md`
  when releasing.
- Re-run `composer build` and paste the output.
