<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Web\Services\DatabaseRecoveryCodes;
use App\Web\Services\RecoveryCodeVerdict;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The form token and the recovery code that stand in for CSRF and sign-in on the recovery page.
 */
final class DatabaseRecoveryCodesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('recovery-codes') . '/runtime';
    }

    public function testEveryWorkerReadsTheSameValues(): void
    {
        $first = new DatabaseRecoveryCodes($this->dir);
        $second = new DatabaseRecoveryCodes($this->dir);

        self::assertSame($first->formToken(), $second->formToken());
        self::assertSame($first->code(), $second->code());
        self::assertNotSame($first->formToken(), $first->code());
    }

    public function testTheCodeIsTenCharactersThatCannotBeMisread(): void
    {
        $code = (new DatabaseRecoveryCodes($this->dir))->code();

        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{10}$/', $code);
    }

    public function testNothingIsAcceptedBeforeAValueWasIssued(): void
    {
        $codes = new DatabaseRecoveryCodes($this->dir);

        self::assertFalse($codes->acceptsFormToken(''));
        self::assertFalse($codes->acceptsCode(''));
    }

    public function testATypedCodeIgnoresCaseSpacesAndDashes(): void
    {
        $codes = new DatabaseRecoveryCodes($this->dir);
        $code = $codes->code();

        self::assertTrue($codes->acceptsCode(strtolower(substr($code, 0, 4)) . ' - ' . substr($code, 4)));
        self::assertFalse($codes->acceptsCode(substr($code, 0, 9)));
    }

    public function testTheCapOfWrongCodesReplacesTheCode(): void
    {
        $codes = new DatabaseRecoveryCodes($this->dir);
        $first = $codes->code();

        for ($i = 1; $i < SettingsRegistry::DATABASE_RECOVERY_CODE_ATTEMPTS; $i++) {
            self::assertSame(RecoveryCodeVerdict::Wrong, $codes->verifyCode('WRONGCODE' . $i), 'wrong code ' . $i);
            self::assertTrue($codes->acceptsCode($first));
        }
        self::assertSame(RecoveryCodeVerdict::Replaced, $codes->verifyCode('WRONGCODE'));

        self::assertFalse($codes->acceptsCode($first));
        self::assertNotSame($first, $codes->code());
        self::assertSame(RecoveryCodeVerdict::Wrong, $codes->verifyCode('WRONGCODE'), 'the count starts over with the new code');
    }

    public function testTheRightCodeIsAcceptedAndNotCounted(): void
    {
        $codes = new DatabaseRecoveryCodes($this->dir);
        $code = $codes->code();

        for ($i = 0; $i < SettingsRegistry::DATABASE_RECOVERY_CODE_ATTEMPTS + 1; $i++) {
            self::assertSame(RecoveryCodeVerdict::Accepted, $codes->verifyCode($code));
        }
        self::assertSame($code, $codes->code());
    }

    /** An empty file left by a process that died while writing it is replaced, not obeyed forever. */
    public function testAnAbandonedEmptyTokenFileIsReplaced(): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0777, true);
        }
        $path = $this->dir . '/' . DatabaseRecoveryCodes::FORM_FILE_NAME;
        touch($path, time() - 60);
        $codes = new DatabaseRecoveryCodes($this->dir);

        $token = $codes->formToken();

        self::assertNotSame('', $token);
        self::assertTrue($codes->acceptsFormToken($token));
    }

    public function testClearIssuesNewValuesNextTime(): void
    {
        $codes = new DatabaseRecoveryCodes($this->dir);
        $token = $codes->formToken();
        $codes->code();
        $codes->verifyCode('WRONGCODE');

        $codes->clear();

        self::assertFileDoesNotExist($codes->codePath());
        self::assertFileDoesNotExist($this->dir . '/' . DatabaseRecoveryCodes::ATTEMPTS_FILE_NAME);
        self::assertFalse($codes->acceptsFormToken($token));
        self::assertNotSame($token, $codes->formToken());
    }
}
