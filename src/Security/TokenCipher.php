<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Encrypts OAuth tokens at rest with libsodium (XSalsa20-Poly1305, authenticated).
 * The 32-byte key comes from an environment variable and is never committed.
 * Stored format: base64(nonce . ciphertext).
 */
final class TokenCipher
{
    private string $key;

    public function __construct(
        #[Autowire(env: 'EVENTBRITE_TOKEN_KEY')]
        string $base64Key,
    ) {
        $key = base64_decode($base64Key, true);
        if (false === $key || SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($key)) {
            throw new \InvalidArgumentException('EVENTBRITE_TOKEN_KEY must be a base64-encoded 32-byte key.');
        }
        $this->key = $key;
    }

    public function encrypt(#[\SensitiveParameter] string $token): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($token, $nonce, $this->key));
    }

    public function decrypt(string $stored): string
    {
        $raw = base64_decode($stored, true);
        if (false === $raw || \strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Stored token is malformed.');
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );
        if (false === $plain) {
            throw new \RuntimeException('Stored token cannot be decrypted with the current key.');
        }

        return $plain;
    }
}
