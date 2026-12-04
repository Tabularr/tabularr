<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Web\Setup\AddressCheckCode;
use PHPUnit\Framework\TestCase;

/** A code passes the address check only when this install signed it and it has not expired. */
final class AddressCheckCodeTest extends TestCase
{
    private string $keyPath;

    protected function setUp(): void
    {
        $this->keyPath = sys_get_temp_dir() . '/tabularr-check-' . bin2hex(random_bytes(6)) . '.key';
    }

    protected function tearDown(): void
    {
        if (is_file($this->keyPath)) {
            unlink($this->keyPath);
        }
    }

    public function testAnIssuedCodeValidatesUntilItExpires(): void
    {
        $codes = new AddressCheckCode($this->keyPath);
        $code = $codes->issue(1_000_000);

        self::assertTrue($codes->validates($code, 1_000_000));
        self::assertTrue($codes->validates($code, 1_000_000 + AddressCheckCode::LIFETIME_SECONDS));
        self::assertFalse($codes->validates($code, 1_000_001 + AddressCheckCode::LIFETIME_SECONDS));
    }

    public function testAnotherInstallsCodeOrAnAlteredOneFails(): void
    {
        $codes = new AddressCheckCode($this->keyPath);
        $foreignPath = $this->keyPath . '.other';
        $foreign = (new AddressCheckCode($foreignPath))->issue(1_000_000);
        unlink($foreignPath);
        $parts = explode('.', $codes->issue(1_000_000));
        self::assertCount(3, $parts);

        self::assertFalse($codes->validates($foreign, 1_000_000));
        self::assertFalse($codes->validates(((int) $parts[0] + 9999) . '.' . $parts[1] . '.' . $parts[2], 1_000_000), 'a later expiry breaks the signature');
        self::assertFalse($codes->validates('', 1_000_000));
        self::assertFalse($codes->validates('tbr_0123456789abcdef', 1_000_000));
    }

    public function testNoKeyFileMeansNoCodeValidates(): void
    {
        self::assertFalse((new AddressCheckCode($this->keyPath))->validates(str_repeat('1', 10) . '.' . str_repeat('a', 32) . '.' . str_repeat('b', 64), 1));
        self::assertFileDoesNotExist($this->keyPath, 'checking a code creates no key');
    }
}
