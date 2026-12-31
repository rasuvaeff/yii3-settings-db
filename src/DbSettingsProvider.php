<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3SettingsDb;

use Rasuvaeff\Yii3Settings\ConfigSettingsProvider;
use Rasuvaeff\Yii3Settings\Crypto\Cipher;
use Rasuvaeff\Yii3Settings\Exception\ReadonlySettingException;
use Rasuvaeff\Yii3Settings\Exception\UnknownSettingException;
use Rasuvaeff\Yii3Settings\SettingDefinition;
use Rasuvaeff\Yii3Settings\SettingsInspector;
use Rasuvaeff\Yii3Settings\SettingsProvider;
use Rasuvaeff\Yii3Settings\SettingState;
use Rasuvaeff\Yii3Settings\WritableSettingsProvider;
use Rasuvaeff\Yii3SettingsDb\Crypto\SodiumCipher;
use Rasuvaeff\Yii3SettingsDb\Exception\InvalidSettingRowException;
use Rasuvaeff\Yii3SettingsDb\Exception\SkippedSecret;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

/**
 * @api
 */
final readonly class DbSettingsProvider implements WritableSettingsProvider, SettingsInspector
{
    /**
     * How many times a secret that others keep changing is read again.
     */
    private const int REENCRYPT_ATTEMPTS = 3;

    /**
     * @var array<string, SettingDefinition>
     */
    private array $definitions;

    private SettingRowMapper $rowMapper;

    private string $table;

    /**
     * @param array<string, SettingDefinition|array{type: string, default?: mixed, secret?: bool}> $definitions
     * @param non-empty-string $table
     * @param SettingsProvider|null $fallback source for keys without a stored DB row
     *                                         (e.g. config `values`); must recognize the same keys
     * @param Cipher|null $cipher optional encryption for secret settings
     */
    public function __construct(
        private ConnectionInterface $db,
        array $definitions = [],
        string $table = 'settings',
        private ?SettingsProvider $fallback = null,
        private ?Cipher $cipher = null,
    ) {
        // validation lives in the value object, so the provider and the bundled
        // migration cannot disagree about what a valid table name is
        $this->table = (new SettingsTableName($table))->value;
        $this->definitions = ConfigSettingsProvider::normalizeDefinitions($definitions);
        $this->rowMapper = new SettingRowMapper();

        foreach ($this->definitions as $definition) {
            if ($definition->isSecret() && $cipher === null) {
                throw new \InvalidArgumentException(
                    message: sprintf('Cipher is required when secret definitions exist (setting "%s")', $definition->key),
                );
            }
        }
    }

    #[\Override]
    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    #[\Override]
    public function get(string $key): mixed
    {
        $definition = $this->definition($key);
        $row = $this->queryRow($key);

        if ($row === null) {
            if ($this->fallback === null) {
                return $definition->default;
            }

            return $this->fallback->get($key);
        }

        if ($definition->isSecret()) {
            assert($this->cipher !== null);

            $storedValue = $row['value'];
            if (!\is_string($storedValue)) {
                throw new \InvalidArgumentException(
                    message: sprintf('Malformed stored value for secret setting "%s"', $key),
                );
            }

            $plaintext = $this->cipher->decrypt(ciphertext: $storedValue, aad: $key);

            return $this->rowMapper->toValue(row: ['value' => $plaintext], definition: $definition);
        }

        return $this->rowMapper->toValue(row: $row, definition: $definition);
    }

    #[\Override]
    public function set(string $key, mixed $value): void
    {
        $definition = $this->definition($key);

        if ($definition->readonly) {
            throw new ReadonlySettingException(
                message: sprintf('Setting "%s" is read-only', $key),
            );
        }

        $this->upsert($key, $this->storedValue(definition: $definition, value: $value));
    }

    #[\Override]
    public function remove(string $key): void
    {
        $definition = $this->definition($key);

        if ($definition->readonly) {
            throw new ReadonlySettingException(
                message: sprintf('Setting "%s" is read-only', $key),
            );
        }

        $this->db->createCommand()
            ->delete($this->table, ['key' => $key])
            ->execute();
    }

    #[\Override]
    public function describe(string $key): SettingState
    {
        $definition = $this->definition($key);
        $row = $this->queryRow($key);
        $hasStoredOverride = $row !== null;
        $source = $this->resolveSource($key, $hasStoredOverride);

        $effectiveValue = null;
        if (!$definition->isSecret()) {
            $effectiveValue = $hasStoredOverride
                ? $this->rowMapper->toValue(row: $row, definition: $definition)
                : $this->get($key);
        }

        return new SettingState(
            key: $key,
            effectiveValue: $effectiveValue,
            hasStoredOverride: $hasStoredOverride,
            source: $source,
            isSecret: $definition->isSecret(),
            isWritable: !$definition->readonly,
        );
    }

    /**
     * Where the effective value of a defined key comes from: `db` (stored
     * override), `config` (fallback provider) or `default`. Resolves the source
     * only, never the value, so it works for keys whose value fails validation.
     *
     * @return 'db'|'config'|'default'
     */
    public function sourceOf(string $key): string
    {
        $this->definition($key);

        return $this->resolveSource($key, $this->queryRow($key) !== null);
    }

    /**
     * @return list<SettingState>
     */
    #[\Override]
    public function describeAll(): array
    {
        $states = [];

        foreach (array_keys($this->definitions) as $key) {
            $states[] = $this->describe($key);
        }

        return $states;
    }

    /**
     * Re-encrypts all stored secret values using the active key.
     * Detects plaintext values (without envelope prefix) and encrypts them.
     *
     * A value another process saves during the run wins: it is never replaced
     * by the older one read here.
     *
     * @param (\Closure(string, \Throwable): void)|null $onSkipped told the key and the reason of every secret that
     *                                                              could not be moved to the active key: it does not
     *                                                              decrypt, or it changed on every attempt
     *
     * @return int number of re-encrypted keys
     */
    public function reencryptSecrets(?\Closure $onSkipped = null): int
    {
        $rows = (new Query($this->db))
            ->from($this->table)
            ->select(['key', 'value'])
            ->all();

        $count = 0;

        foreach ($rows as $row) {
            /** @var array<array-key, mixed> $row */
            $key = $row['key'];
            if (!\is_string($key) || !isset($this->definitions[$key])) {
                continue;
            }

            if (!$this->definitions[$key]->isSecret()) {
                continue;
            }

            try {
                $count += $this->reencryptRow(key: $key, stored: $row['value'] ?? null) ? 1 : 0;
            } catch (SkippedSecret $skipped) {
                if ($onSkipped instanceof \Closure) {
                    $onSkipped($key, $skipped->reason);
                }
            }
        }

        return $count;
    }

    /**
     * @throws SkippedSecret
     */
    private function reencryptRow(string $key, mixed $stored): bool
    {
        assert($this->cipher !== null);

        for ($attempt = 0; $attempt < self::REENCRYPT_ATTEMPTS; ++$attempt) {
            if (!\is_string($stored)) {
                throw new SkippedSecret(new InvalidSettingRowException(
                    message: sprintf('Malformed stored value for secret setting "%s"', $key),
                ));
            }

            if ($this->cipher instanceof SodiumCipher && $this->cipher->isUnderActiveKey($stored)) {
                return false;
            }

            try {
                $plaintext = str_starts_with($stored, 'enc:')
                    ? $this->cipher->decrypt(ciphertext: $stored, aad: $key)
                    : $stored;
            } catch (\Throwable $e) {
                throw new SkippedSecret($e);
            }

            $reEncrypted = $this->cipher->encrypt(plaintext: $plaintext, aad: $key);
            if ($reEncrypted === $stored) {
                return false;
            }

            $updated = $this->db->createCommand()
                ->update($this->table, ['value' => $reEncrypted], ['key' => $key, 'value' => $stored])
                ->execute();

            if ($updated > 0) {
                return true;
            }

            // Saved or removed by another process since it was read. The new
            // value may still be under the old key, so it gets its own turn.
            $row = $this->queryRow($key);
            if ($row === null) {
                return false;
            }

            /** @psalm-var mixed $stored */
            $stored = $row['value'] ?? null;
        }

        throw new SkippedSecret(new \RuntimeException('The value changed on every attempt'));
    }

    /**
     * Lists all keys declared in definitions, in declaration order.
     *
     * @return list<string>
     */
    public function definedKeys(): array
    {
        return array_keys($this->definitions);
    }

    /**
     * Lists stored keys that no longer have a definition. Such rows are
     * invisible to reads but keep occupying the table until pruned.
     *
     * @return list<string>
     */
    public function staleKeys(): array
    {
        $stale = [];

        foreach ($this->storedKeys() as $key) {
            if (!isset($this->definitions[$key])) {
                $stale[] = $key;
            }
        }

        return $stale;
    }

    /**
     * Removes all stored keys without a definition.
     *
     * @return int number of removed rows
     */
    public function pruneStale(): int
    {
        $stale = $this->staleKeys();

        if ($stale === []) {
            return 0;
        }

        return $this->db->createCommand()
            ->delete($this->table, ['key' => $stale])
            ->execute();
    }

    /**
     * Resolves effective values for all defined keys whose name starts with `$prefix`.
     *
     * @param non-empty-string $prefix
     *
     * @return array<string, mixed> key → effective value
     */
    public function getByPrefix(string $prefix): array
    {
        $matchingKeys = array_filter(
            array_keys($this->definitions),
            static fn(string $key): bool => str_starts_with($key, $prefix),
        );

        if ($matchingKeys === []) {
            return [];
        }

        $rows = $this->queryRowsByKeys(array_values($matchingKeys));
        /** @var array<string, mixed> $results */
        $results = [];

        foreach ($matchingKeys as $key) {
            $results[$key] = $this->resolveEffectiveValue(
                definition: $this->definitions[$key],
                row: $rows[$key] ?? null,
            );
        }

        return $results;
    }

    /**
     * Sets multiple values in a single transaction. The rows are written in the
     * order of their keys, whatever the order of the array: two callers with the
     * same keys then wait for each other instead of deadlocking.
     *
     * @param array<string, mixed> $values key → value pairs
     *
     * @throws UnknownSettingException if any key is not declared in definitions
     * @throws ReadonlySettingException if any key is marked readonly
     */
    public function setMany(array $values): void
    {
        if ($values === []) {
            return;
        }

        $rows = [];
        foreach ($values as $key => $value) {
            $definition = $this->definition($key);

            if ($definition->readonly) {
                throw new ReadonlySettingException(
                    message: sprintf('Setting "%s" is read-only', $key),
                );
            }

            $rows[$key] = $this->storedValue(definition: $definition, value: $value);
        }

        ksort($rows, SORT_STRING);

        $this->db->transaction(function () use ($rows): void {
            foreach ($rows as $key => $stored) {
                $this->upsert($key, $stored);
            }
        });
    }

    private function storedValue(SettingDefinition $definition, mixed $value): string
    {
        if ($definition->isSecret()) {
            assert($this->cipher !== null);

            return $this->cipher->encrypt(plaintext: (string) $definition->cast($value), aad: $definition->key);
        }

        $stored = $this->rowMapper->toStorage(definition: $definition, value: $value);
        $this->rowMapper->assertStorable(key: $definition->key, stored: $stored, driver: $this->db->getDriverName());

        return $stored;
    }

    private function upsert(string $key, string $stored): void
    {
        $this->db->createCommand()
            ->upsert($this->table, ['key' => $key, 'value' => $stored])
            ->execute();
    }

    /**
     * @param array<array-key, mixed>|null $row
     */
    private function resolveEffectiveValue(SettingDefinition $definition, ?array $row): mixed
    {
        if ($row === null) {
            return $this->fallback !== null && $this->fallback->has($definition->key)
                ? $this->fallback->get($definition->key)
                : $definition->default;
        }

        if ($definition->isSecret()) {
            assert($this->cipher !== null);

            $storedValue = $row['value'];
            if (!\is_string($storedValue)) {
                throw new \InvalidArgumentException(
                    message: sprintf('Malformed stored value for secret setting "%s"', $definition->key),
                );
            }

            $plaintext = $this->cipher->decrypt(ciphertext: $storedValue, aad: $definition->key);

            return $this->rowMapper->toValue(row: ['value' => $plaintext], definition: $definition);
        }

        return $this->rowMapper->toValue(row: $row, definition: $definition);
    }

    private function definition(string $key): SettingDefinition
    {
        if (!isset($this->definitions[$key])) {
            throw new UnknownSettingException(
                message: sprintf('Unknown setting "%s"', $key),
            );
        }

        return $this->definitions[$key];
    }

    /**
     * @return 'db'|'config'|'default'
     */
    private function resolveSource(string $key, bool $hasStoredOverride): string
    {
        if ($hasStoredOverride) {
            return 'db';
        }

        if ($this->fallback !== null && $this->fallback->has($key)) {
            return 'config';
        }

        return 'default';
    }

    /**
     * @return list<string>
     */
    private function storedKeys(): array
    {
        $keys = (new Query($this->db))
            ->from($this->table)
            ->select('key')
            ->column();

        $result = [];
        foreach ($keys as $key) {
            if (\is_string($key)) {
                $result[] = $key;
            }
        }

        return $result;
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, array<array-key, mixed>>
     */
    private function queryRowsByKeys(array $keys): array
    {
        $rows = (new Query($this->db))
            ->from($this->table)
            ->where(['key' => $keys])
            ->all();

        $result = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || !isset($row['key'])) {
                continue;
            }
            /** @var string $key */
            $key = $row['key'];
            $result[$key] = $row;
        }

        return $result;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function queryRow(string $key): ?array
    {
        $row = (new Query($this->db))
            ->from($this->table)
            ->where(['key' => $key])
            ->one();

        return \is_array($row) ? $row : null;
    }
}
