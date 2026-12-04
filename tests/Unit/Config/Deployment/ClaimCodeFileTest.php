<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\ClaimCodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A fresh install's claim code: minted once, readable only by its owner, entered once.
 */
final class ClaimCodeFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private function file(?\Closure $bytes = null): ClaimCodeFile
    {
        return new ClaimCodeFile($this->createTemporaryDirectory('claim') . '/claim-code.txt', $bytes);
    }

    public function testAnInstallWithNoFileIsNotPending(): void
    {
        $file = $this->file();

        self::assertFalse($file->isPending());
        self::assertTrue($file->read()->isFailure());
        self::assertFalse($file->matches('2222-2222-2222-2222'));
    }

    public function testAMintedCodeIsSixteenSymbolsInFourGroups(): void
    {
        $minted = $this->file()->mint();

        self::assertTrue($minted->isSuccess(), $minted->getMessage());
        self::assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{4}(-[2-9A-HJ-NP-Z]{4}){3}$/', $minted->getValue());
    }

    public function testTheCodeTakesEveryRandomByteIntoAccount(): void
    {
        $file = $this->file(static fn(int $length): string => str_repeat("\x00", $length - 1) . "\x1f");

        self::assertSame('2222-2222-2222-222Z', $file->mint()->getValue());
    }

    public function testAMintNeverReplacesACodeAlreadyIssued(): void
    {
        $file = $this->file();
        $first = $file->mint();
        self::assertTrue($first->isSuccess(), $first->getMessage());

        self::assertTrue($file->mint()->isFailure());
        self::assertSame($first->getValue(), $file->read()->getValue());
    }

    public function testTheFileIsReadableByItsOwnerAlone(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows protects the file by the data root folder access.');
        }
        $directory = $this->createTemporaryDirectory('claim-mode');
        $file = new ClaimCodeFile($directory . '/claim-code.txt');
        self::assertTrue($file->mint()->isSuccess());

        self::assertSame(0600, fileperms($directory . '/claim-code.txt') & 0777);
    }

    public function testTheCodeMatchesWhateverCaseSpacesOrDashesItIsTypedWith(): void
    {
        $file = $this->file(static fn(int $length): string => str_repeat("\x08", $length));
        $code = $file->mint()->getValue();
        self::assertSame('AAAA-AAAA-AAAA-AAAA', $code);

        self::assertTrue($file->matches($code));
        self::assertTrue($file->matches(' aaaa aaaa aaaa aaaa '));
        self::assertTrue($file->matches('AAAAAAAAAAAAAAAA'));
        self::assertFalse($file->matches('AAAA-AAAA-AAAA-AAAB'));
        self::assertFalse($file->matches('AAAA-AAAA-AAAA'));
        self::assertFalse($file->matches(''));
    }

    public function testCompletingDeletesTheFileAndEndsTheClaimState(): void
    {
        $file = $this->file();
        $code = $file->mint()->getValue();

        self::assertTrue($file->complete()->isSuccess());
        self::assertFalse($file->isPending());
        self::assertFalse($file->matches($code));
        self::assertTrue($file->complete()->isSuccess());
    }

    public function testAFileThatHoldsNoCodeMatchesNothing(): void
    {
        $directory = $this->createTemporaryDirectory('claim-garbage');
        file_put_contents($directory . '/claim-code.txt', "\n");
        $file = new ClaimCodeFile($directory . '/claim-code.txt');

        self::assertTrue($file->isPending());
        self::assertTrue($file->read()->isFailure());
        self::assertFalse($file->matches(''));
        self::assertFalse($file->matches('2222'));
    }
}
