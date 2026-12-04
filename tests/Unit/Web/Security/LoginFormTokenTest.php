<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Http\Request;
use App\Web\Security\LoginFormToken;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

final class LoginFormTokenTest extends TestCase
{
    private string $keyPath;

    protected function setUp(): void
    {
        $this->keyPath = UnusedTempPath::with('login-form-', '.key');
        file_put_contents($this->keyPath, str_repeat('ab', 32));
    }

    protected function tearDown(): void
    {
        @unlink($this->keyPath);
    }

    private static function post(string $nonce, string $token): Request
    {
        return new Request('POST', '/login', [], ['Cookie' => LoginFormToken::COOKIE . '=' . $nonce], ['_csrf' => $token]);
    }

    private static function tokenFor(string $nonce): string
    {
        return hash_hmac('sha256', 'login-form|' . $nonce, str_repeat('ab', 32));
    }

    public function testTheSignatureOfTheCookiesNonceValidates(): void
    {
        $nonce = str_repeat('c', 32);

        self::assertTrue((new LoginFormToken($this->keyPath))->validates(self::post($nonce, self::tokenFor($nonce))));
    }

    /** A token for another nonce, the bare nonce, or no cookie at all is refused. */
    public function testAnythingElseIsRefused(): void
    {
        $token = new LoginFormToken($this->keyPath);
        $nonce = str_repeat('c', 32);

        self::assertFalse($token->validates(self::post($nonce, self::tokenFor(str_repeat('d', 32)))));
        self::assertFalse($token->validates(self::post($nonce, $nonce)));
        self::assertFalse($token->validates(new Request('POST', '/login', body: ['_csrf' => self::tokenFor($nonce)])));
        self::assertFalse($token->validates(self::post('not-hex', self::tokenFor('not-hex'))));
    }

    /** The token is under a label of its own, so the key's other signatures never pass for it. */
    public function testAPlainSignatureOfTheNonceIsRefused(): void
    {
        $nonce = str_repeat('c', 32);

        self::assertFalse((new LoginFormToken($this->keyPath))->validates(self::post($nonce, hash_hmac('sha256', $nonce, str_repeat('ab', 32)))));
    }

    /** Without its key file nothing validates, and nothing is created by asking. */
    public function testWithoutAKeyNothingValidates(): void
    {
        @unlink($this->keyPath);
        $nonce = str_repeat('c', 32);

        self::assertFalse((new LoginFormToken($this->keyPath))->validates(self::post($nonce, self::tokenFor($nonce))));
        self::assertFileDoesNotExist($this->keyPath);
    }
}
