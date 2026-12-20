<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\HardLinkCount;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\FileUse\FileUseCause;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Pipeline\Models\HardLinkPolicy;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\Streaming\HlsSessionStopper;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Each `tasks.hard_link_policy` choice on real hard links in a scratch directory: Edit a copy
 * leaves the other name with the original bytes, Skip defers, Edit in Place reaches both
 * names, and a file with one name takes the plain path.
 */
final class HardLinkGuardTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    private string $file;

    private string $otherName;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('hard-link-guard');
        mkdir($this->dir . '/.tmp');
        $this->file = $this->dir . '/Episode.mkv';
        $this->otherName = $this->dir . '/seeding.mkv';
        file_put_contents($this->file, 'original');
        if (!@link($this->file, $this->otherName)) {
            self::markTestSkipped('This filesystem makes no hard links.');
        }
    }

    public function testEditACopyLeavesTheOtherNameWithTheOriginal(): void
    {
        $item = new TaskRunFile($this->file);

        $result = $this->guard(HardLinkPolicy::Copy)->beforeInPlaceEdit($item, false);
        file_put_contents($this->file, 'edited');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('original', file_get_contents($this->otherName));
        self::assertSame(1, HardLinkCount::of($this->file));
        self::assertSame(1, HardLinkCount::of($this->otherName));
        self::assertSame(strlen('original'), $item->getBrokenHardLinkBytes());
        self::assertSame([], glob($this->dir . '/.tmp/*'));
    }

    public function testADryRunCopiesNothing(): void
    {
        $item = new TaskRunFile($this->file);

        $result = $this->guard(HardLinkPolicy::Copy)->beforeInPlaceEdit($item, true);

        self::assertTrue($result->isSuccess());
        self::assertSame(2, HardLinkCount::of($this->file));
        self::assertNull($item->getBrokenHardLinkBytes());
    }

    /** A refused edit fails before the hard link policy, so Edit a copy makes no copy, in a dry run too. */
    public function testARefusedEditFailsBeforeTheHardLinkPolicy(): void
    {
        $policy = self::createStub(WritePolicy::class);
        $policy->method('inPlaceVerdictFor')->willReturn(WriteVerdict::refused(WriteRefusal::OutsideLibraries, 'Outside every library.'));
        $guard = $this->guard(HardLinkPolicy::Copy, $policy);

        foreach ([false, true] as $dryRun) {
            $result = $guard->beforeInPlaceEdit(new TaskRunFile($this->file), $dryRun);

            self::assertTrue($result->isFailure(), 'dry run: ' . var_export($dryRun, true));
            self::assertSame('Outside every library.', $result->getMessage());
            self::assertSame(WriteRefusal::OutsideLibraries, $result->getFailureReason());
            self::assertSame(2, HardLinkCount::of($this->file), 'no copy was made');
        }
    }

    /** The refusal a caller returns keeps the sentence, the reason and the level, with the refusal as its cause. */
    public function testARefusalKeepsItsSentenceAndReason(): void
    {
        $refused = Result::invalidArgumentFailure('Outside every library.', LogLevel::Warning, WriteRefusal::OutsideLibraries);

        $result = HardLinkGuard::refusal($refused);

        self::assertTrue($result->isFailure());
        self::assertSame('Outside every library.', $result->getMessage());
        self::assertSame(WriteRefusal::OutsideLibraries, $result->getFailureReason());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertSame($refused, $result->getCause());
    }

    public function testSkipDefersTheFileAsHardLinked(): void
    {
        $item = new TaskRunFile($this->file);

        $result = $this->guard(HardLinkPolicy::Skip)->beforeInPlaceEdit($item, false);

        self::assertTrue($result->isFileInUseNoOp());
        self::assertSame(FileUseCause::HardLink, $result->getFailureReason());
        self::assertSame(2, HardLinkCount::of($this->file));
        self::assertNull($item->getBrokenHardLinkBytes());
    }

    public function testEditInPlaceChangesBothNames(): void
    {
        $item = new TaskRunFile($this->file);

        $result = $this->guard(HardLinkPolicy::InPlace)->beforeInPlaceEdit($item, false);
        $handle = fopen($this->file, 'r+b');
        self::assertNotFalse($handle);
        fwrite($handle, 'ORIG');
        fclose($handle);

        self::assertTrue($result->isSuccess());
        self::assertSame('ORIGinal', file_get_contents($this->otherName));
        self::assertNull($item->getBrokenHardLinkBytes());
    }

    public function testAFileWithOneNameTakesThePlainPath(): void
    {
        $single = $this->dir . '/Single.mkv';
        file_put_contents($single, 'alone');
        $item = new TaskRunFile($single);

        foreach (HardLinkPolicy::cases() as $policy) {
            self::assertTrue($this->guard($policy)->beforeInPlaceEdit($item, false)->isSuccess());
        }
        self::assertNull($item->getBrokenHardLinkBytes());
        self::assertSame([], glob($this->dir . '/.tmp/*'));
    }

    public function testAnUnknownStoredValueEditsACopy(): void
    {
        self::assertSame(HardLinkPolicy::Copy, HardLinkPolicy::fromStored('sideways'));
        self::assertSame(HardLinkPolicy::InPlace, HardLinkPolicy::fromStored(' in_place '));
    }

    private function guard(HardLinkPolicy $policy, ?WritePolicy $writePolicy = null): HardLinkGuard
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn($policy->value);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $installer = new FileInstaller(
            self::createStub(SidecarFiles::class),
            self::createStub(TrashPathProvider::class),
            self::createStub(VersionTagEditor::class),
            self::createStub(VersionTagStyleFactory::class),
            self::createStub(RunOptions::class),
            $logger,
            $handler,
            FileTransferFactory::sameDevice(),
            OutputTempPaths::under($this->dir . '/.tmp'),
            FixedLongNameConfig::policy(),
            self::createStub(HlsSessionStopper::class),
        );

        return new HardLinkGuard($config, $installer, $writePolicy ?? FixedWritePolicy::readAndWrite(), $logger, $handler);
    }
}
