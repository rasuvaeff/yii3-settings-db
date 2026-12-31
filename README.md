# rasuvaeff/yii3-settings-db

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/yii3-settings-db.svg?label=stable)](https://packagist.org/packages/rasuvaeff/yii3-settings-db)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/yii3-settings-db.svg)](https://packagist.org/packages/rasuvaeff/yii3-settings-db)
[![Build](https://img.shields.io/github/actions/workflow/status/rasuvaeff/yii3-settings-db/build.yml?branch=master)](https://github.com/rasuvaeff/yii3-settings-db/actions)
[![Static Analysis](https://img.shields.io/github/actions/workflow/status/rasuvaeff/yii3-settings-db/static-analysis.yml?branch=master&label=psalm)](https://github.com/rasuvaeff/yii3-settings-db/actions)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/yii3-settings-db/php)](https://packagist.org/packages/rasuvaeff/yii3-settings-db)
[![License](https://img.shields.io/packagist/l/rasuvaeff/yii3-settings-db.svg)](LICENSE.md)
[Русская версия](README.ru.md)

Database-backed writable settings provider for Yii3 applications. Implements `WritableSettingsProvider` and `SettingsInspector` from `rasuvaeff/yii3-settings`, persists runtime overrides in a DB table, and supports at-rest encryption of secret settings via libsodium (XChaCha20-Poly1305).

> Using an AI coding assistant? [llms.txt](llms.txt) has a compact API reference you can feed into the model.

## Requirements

- PHP 8.3+
- `ext-sodium` (bundled with PHP 7.2+)
- `rasuvaeff/yii3-settings` ^1.0
- `yiisoft/db` ^2.0
- `yiisoft/db-migration` ^2.0
- a PSR-16 cache implementation — required transitively by `yiisoft/db` 2.0
  (e.g. `yiisoft/cache`)

## Installation

```bash
composer require rasuvaeff/yii3-settings-db
```

Requires `rasuvaeff/yii3-settings` ^1.0. With Yii3 config-plugin this package binds
`SettingsProvider`, `WritableSettingsProvider` **and `SettingsInspector`**
automatically (all resolve to the same `DbSettingsProvider` instance); the core
binds the `Settings` facade. Do **not** also bind these in your application or
another backend, or `yiisoft/config` reports a `Duplicate key` error.

## Usage

### Basic provider

```php
use Rasuvaeff\Yii3Settings\SettingDefinition;
use Rasuvaeff\Yii3Settings\SettingType;
use Rasuvaeff\Yii3Settings\Settings;
use Rasuvaeff\Yii3SettingsDb\DbSettingsProvider;

$definitions = [
    'mail.from' => new SettingDefinition(key: 'mail.from', type: SettingType::String, default: 'noreply@example.com'),
    'orders.max_items' => new SettingDefinition(key: 'orders.max_items', type: SettingType::Int, default: 100),
];

$provider = new DbSettingsProvider(
    db: $connection,
    definitions: $definitions,
    table: 'settings',
);

$provider->set('mail.from', 'admin@example.com');
$provider->set('orders.max_items', '250');

$settings = new Settings(provider: $provider, definitions: $definitions);

$settings->string('mail.from');
$settings->int('orders.max_items');
```

The constructor accepts an optional `fallback` (`SettingsProvider`). When a key
has no stored DB row, `get()` delegates to the fallback (which must recognize the
same keys) instead of returning the definition default — this is how config
`values` are preserved in the DI wiring below. Without a fallback, a missing row
resolves to `SettingDefinition::default`.

### Yii3 config-plugin wiring

The package ships `config/params.php` and `config/di.php` via config-plugin.
It binds `WritableSettingsProvider`, `SettingsProvider` and `SettingsInspector`;
the `Settings` facade itself is bound by the core (`rasuvaeff/yii3-settings` ^1.0)
from the injected `SettingsProvider`. The default wiring keeps explicit config
`values` working: `DbSettingsProvider` is built with a `ConfigSettingsProvider`
fallback, so a key without a stored DB row resolves to its config `value` (and
only then to the definition default).

Encryption is turnkey: set `rasuvaeff/yii3-settings-db.cipher.key` (a 32-byte key,
base64) and the wiring builds the `KeyRing` + `SodiumCipher` for you — no manual
crypto wiring in the host app. When any secret definition exists, the key is
required (the provider throws at construction otherwise).

```php
return [
    'rasuvaeff/yii3-settings' => [
        'definitions' => [
            'mail.from' => ['type' => 'string', 'default' => 'noreply@example.com'],
            'orders.max_items' => ['type' => 'int', 'default' => 100],
        ],
        'values' => [
            'mail.from' => 'config@example.com',
        ],
    ],
    'rasuvaeff/yii3-settings-db' => [
        'table' => 'settings',
        'cipher' => [
            'key_id' => 'main',
            'key' => $env['SETTINGS_CIPHER_KEY'] ?? null, // 32-byte key, base64
        ],
    ],
];
```

Runtime precedence after wiring:

| Source | Priority |
|---|---|
| DB row | 1 |
| Explicit config `values` | 2 |
| `SettingDefinition::default` | 3 |

### Migration

Register the bundled migrations **by namespace** — no vendor paths:

```php
// config/common/di/migration.php
use Yiisoft\Db\Migration\Service\MigrationService;

return [
    MigrationService::class => [
        'setSourceNamespaces()' => [[
            'App\\Migration',
            'Rasuvaeff\\Yii3SettingsDb\\Migration',
        ]],
    ],
];
```

```bash
./yii migrate:up
./yii migrate:down --limit=1
```

`M261223000000WidenSettingsValue` widens `value` from `TEXT` to `LONGTEXT` on MySQL
and MariaDB and does nothing elsewhere. `TEXT` ends at 65,535 bytes there, and
MariaDB **loses a longer value without an error**. Its `down()` keeps the wider
column.

`yiisoft/db-migration` resolves the migration through `Injector::make()`, so
it picks up the table-name value object from the container the same way the
provider does — no manual wiring needed beyond `setSourceNamespaces()` above.

Set the table name in params — the same value reaches the migration **and**
`DbSettingsProvider`:

```php
// config/common/params.php
'rasuvaeff/yii3-settings-db' => [
    'table' => 'my_settings',
    'table_prefix' => '',   // prepended to `table`; e.g. 'rsv_' → rsv_my_settings
],
```

> **Do not configure the migration through the DI container.**
> `M...::class => ['__construct()' => ['table' => ...]]` does not work: the
> migration is built by `Injector::make()`, which resolves arguments by type
> and never reads a container definition keyed by the migration's own class.
> Worse, adding that definition makes the container fatal at build time in
> **every** request, because the class is not autoloadable until the migration
> runner requires it. That recipe was documented in 1.x; it never worked.

### Core cache decorator

```php
use Rasuvaeff\Yii3Settings\CachedSettingsProvider;

$cached = new CachedSettingsProvider(
    inner: $provider,
    cache: $psr16Cache,
    definitions: $definitions,
    ttl: 60,
);

$cached->get('mail.from');
$cached->clear('mail.from');
```

### Secret settings

```php
use Rasuvaeff\Yii3Settings\SettingDefinition;
use Rasuvaeff\Yii3Settings\SettingType;
use Rasuvaeff\Yii3SettingsDb\Crypto\KeyRing;
use Rasuvaeff\Yii3SettingsDb\Crypto\SodiumCipher;

$keyRing = new KeyRing(
    keys: ['key-2025' => sodium_crypto_aead_xchacha20poly1305_ietf_keygen()],
    activeKeyId: 'key-2025',
);
$cipher = new SodiumCipher(keyRing: $keyRing);

$definitions = [
    'billing.stripe_key' => new SettingDefinition(key: 'billing.stripe_key', type: SettingType::String, secret: true),
    'mail.from' => new SettingDefinition(key: 'mail.from', type: SettingType::String, default: 'noreply@example.com'),
];

$provider = new DbSettingsProvider(db: $db, definitions: $definitions, cipher: $cipher);

$provider->set('billing.stripe_key', 'sk_live_xxx');
// Stored as enc:v:key-2025:... in DB — plaintext never at rest.

$provider->get('billing.stripe_key'); // 'sk_live_xxx' (transparent decrypt)
```

### Settings inspector

```php
$state = $provider->describe(key: 'billing.stripe_key');
$state->key;               // 'billing.stripe_key'
$state->hasStoredOverride; // true
$state->source;            // 'db', 'config', or 'default'
$state->isSecret;          // true — value is masked (null)
$state->isWritable;        // true
```

### Key rotation

```php
$count = $provider->reencryptSecrets(
    onSkipped: fn(string $key, \Throwable $reason) => $logger->warning("{$key}: {$reason->getMessage()}"),
);
// Decrypts all stored secret values with their current key,
// re-encrypts with the active key. Plaintext values (without enc: prefix)
// are encrypted in-place. Returns count of re-encrypted keys.
```

It can run while the application works: a secret saved during the run is kept.
Switch every process to the new active key first, otherwise one that still has
the old key can save a value under it after its row was done; then run the
command again. `onSkipped` is optional and names the secrets that stayed as they
were, for example because their key is gone. The command prints them as
`Skipped "key": reason`. Do not remove the old key while it names any.

### Bulk operations

```php
// Resolve effective values for all keys starting with "mail."
$values = $provider->getByPrefix('mail.');
// ['mail.from' => 'admin@example.com', 'mail.enabled' => true]

// Set multiple values in a single transaction
$provider->setMany([
    'mail.from' => 'admin@example.com',
    'orders.max_items' => '250',
    'mail.enabled' => false,
]);
```

`getByPrefix()` runs a single query for the matching keys, then resolves each key through
the normal precedence (DB row > fallback > default). `setMany()` validates all
keys upfront (unknown → `UnknownSettingException`, readonly →
`ReadonlySettingException`), then upserts in a transaction — if any write fails
the entire batch rolls back. The rows are written in the order of their keys, so
two batches with the same keys do not deadlock over the order of their arrays.

### Console commands

```bash
# Re-encrypt all secret values with the current active key
./yii settings:reencrypt

# Report setting sources (db / config / default), stale stored keys
# and invalid stored values; exits 1 when anything is found (CI-ready)
./yii settings:report

# List stored keys without a definition (dry run)
./yii settings:prune

# Actually remove the stale rows
./yii settings:prune --apply
```

All commands work in any Symfony Console / `yiisoft/yii-console` application
and are autowired via DI.

`settings:report` validates every defined key by resolving its stored value
(secrets are decrypted, their values are never printed) and exits with failure
when stale or invalid rows exist, so it can gate CI:

```text
Setting sources:
  mail.from                                db
  cache.ttl                                config
  max.items                                db
Invalid db value for "max.items": Invalid stored int for setting "max.items": got string
  debug.enabled                            default
Stale stored keys (no definition; prune with settings:prune --apply):
  legacy.flag
2 problem(s) found.
```

The underlying provider operations are also callable directly:

```php
$provider->staleKeys();  // list<string> — stored keys without a definition
$provider->pruneStale(); // int — number of removed rows
$provider->sourceOf($key); // 'db' | 'config' | 'default' — where the effective value comes from
```

### Public API

| Class | Description |
|---|---|
| `DbSettingsProvider` | DB-backed `WritableSettingsProvider` + `SettingsInspector` |
| `KeyRing` | Key management with versioning and active key |
| `SodiumCipher` | XChaCha20-Poly1305 encryption via libsodium |
| `ReencryptSettingsCommand` | Console command (`settings:reencrypt`) |
| `SettingsReportCommand` | Console command (`settings:report`) |
| `SettingsPruneCommand` | Console command (`settings:prune [--apply]`) |
| `InvalidSettingRowException` | Stored row type mismatch |

## Security

- Unknown keys are rejected: `get()`, `set()`, and `remove()` throw `UnknownSettingException`.
- DB values are normalized through `SettingDefinition`; malformed ints/floats/arrays throw `InvalidSettingRowException`.
- Text that the database would change without an error is refused with `InvalidArgumentException`: a NUL byte on PostgreSQL, invalid UTF-8 on PostgreSQL, MySQL and MariaDB. Secrets are not affected, they are stored as base64.
- User values go through bound parameters in write/delete commands.
- Table names must be trusted application configuration.
- **At-rest encryption**: XChaCha20-Poly1305 AEAD via libsodium. Each value uses a random 24-byte nonce.
- **AAD binding**: ciphertext is bound to the setting key — a value cannot be moved to a different row.
- **Fail loud**: tampered data throws `DecryptionException`, never silent fallback.
- **Key rotation**: keyId in envelope allows reading with old key, writing with active key.
- **Secret values** do not appear in `SettingState::effectiveValue` (masked as null).
- Cipher is required when `secret: true` definitions exist — fail-fast at construction.

## Examples

See [examples/](examples/) for runnable scripts.

## Development

```bash
make install && make build
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
