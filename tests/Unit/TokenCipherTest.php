<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Security\TokenCipher;
use PHPUnit\Framework\TestCase;

final class TokenCipherTest extends TestCase
{
    public function testRoundTripWithoutLeakingThePlainToken(): void
    {
        $cipher = new TokenCipher(base64_encode(random_bytes(32)));

        $stored = $cipher->encrypt('my-oauth-token');

        self::assertStringNotContainsString('my-oauth-token', $stored);
        self::assertStringNotContainsString(base64_encode('my-oauth-token'), $stored);
        self::assertSame('my-oauth-token', $cipher->decrypt($stored));
    }

    public function testEachEncryptionUsesAFreshNonce(): void
    {
        $cipher = new TokenCipher(base64_encode(random_bytes(32)));

        self::assertNotSame($cipher->encrypt('same'), $cipher->encrypt('same'));
    }

    public function testAnotherKeyCannotDecrypt(): void
    {
        $stored = (new TokenCipher(base64_encode(random_bytes(32))))->encrypt('my-oauth-token');

        $this->expectException(\RuntimeException::class);
        (new TokenCipher(base64_encode(random_bytes(32))))->decrypt($stored);
    }

    public function testTamperedCiphertextIsRejected(): void
    {
        $cipher = new TokenCipher(base64_encode(random_bytes(32)));
        $raw = base64_decode($cipher->encrypt('my-oauth-token'));
        $raw[-1] = \chr(\ord($raw[-1]) ^ 1);

        $this->expectException(\RuntimeException::class);
        $cipher->decrypt(base64_encode($raw));
    }

    public function testAMissingOrShortKeyIsRefusedAtBoot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TokenCipher('');
    }
}
