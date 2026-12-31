<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3SettingsDb\Crypto;

use Rasuvaeff\Yii3Settings\Crypto\Cipher;
use Rasuvaeff\Yii3Settings\Crypto\DecryptionException;

/**
 * @api
 */
final readonly class SodiumCipher implements Cipher
{
    private const string ENVELOPE_PREFIX = 'enc:v:';

    public function __construct(
        private KeyRing $keyRing,
    ) {}

    public function activeKeyId(): string
    {
        return $this->keyRing->activeKeyId();
    }

    /**
     * Whether the value is an envelope written with the active key.
     *
     * @internal
     */
    public function isUnderActiveKey(string $envelope): bool
    {
        $parts = $this->parts($envelope);

        return $parts !== null && $parts[0] === $this->keyRing->activeKeyId();
    }

    #[\Override]
    public function encrypt(string $plaintext, string $aad): string
    {
        $keyId = $this->keyRing->activeKeyId();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext,
            $aad,
            $nonce,
            $this->keyRing->keyFor($keyId),
        );

        return sprintf(
            '%s%s:%s:%s',
            self::ENVELOPE_PREFIX,
            $keyId,
            base64_encode($nonce),
            base64_encode($ciphertext),
        );
    }

    #[\Override]
    public function decrypt(string $ciphertext, string $aad): string
    {
        $parts = $this->parts($ciphertext);

        if ($parts === null) {
            throw new DecryptionException('Invalid envelope format');
        }

        [$keyId, $nonce, $encrypted] = $parts;
        $nonce = base64_decode($nonce, strict: true);
        $encrypted = base64_decode($encrypted, strict: true);

        if ($nonce === false || $encrypted === false) {
            throw new DecryptionException('Invalid envelope encoding');
        }

        if (strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new DecryptionException('Invalid nonce length in envelope');
        }

        $key = $this->keyRing->keyFor($keyId);
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $encrypted,
            $aad,
            $nonce,
            $key,
        );

        if ($plaintext === false) {
            throw new DecryptionException(
                message: 'Failed to decrypt: data has been tampered with or AAD mismatch',
            );
        }

        return $plaintext;
    }

    /**
     * @return array{string, string, string}|null key id, encoded nonce, encoded ciphertext
     */
    private function parts(string $envelope): ?array
    {
        if (!str_starts_with($envelope, self::ENVELOPE_PREFIX)) {
            return null;
        }

        // Base64 has no colon, so the last two parts are taken from the end:
        // a key id like "2026:01" contains one itself.
        $parts = explode(':', substr($envelope, \strlen(self::ENVELOPE_PREFIX)));
        $encrypted = array_pop($parts);
        $nonce = array_pop($parts);

        if ($nonce === null || $parts === []) {
            return null;
        }

        return [implode(':', $parts), $nonce, $encrypted];
    }
}
