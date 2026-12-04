<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ExternalSubtitleReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('external-reader');
    }

    public function testReadsTheFingerprintAndCueCount(): void
    {
        $path = $this->folder . '/Show.en.srt';
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:03,000 --> 00:00:04,000\nTwo\n");
        touch($path, 1_700_000_123);
        clearstatcache();

        $result = $this->reader()->describe($this->external($path));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $source = $result->getValue();
        self::assertSame(2, $source->cueCount);
        self::assertTrue($source->fingerprint?->equals(new SourceFingerprint((int) filesize($path), 1_700_000_123)));
        self::assertSame('external:4:' . $path, $source->key());
    }

    public function testAnImageFileHasAFingerprintButNoCueCount(): void
    {
        $path = $this->folder . '/Show.sup';
        file_put_contents($path, 'PG');

        $result = $this->reader()->describe($this->external($path, 'sup'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(SubtitleFormat::Pgs, $result->getValue()->format);
        self::assertNull($result->getValue()->cueCount);
        self::assertSame(2, $result->getValue()->fingerprint?->size);
    }

    public function testATextFileThatDoesNotParseStillHasAFingerprint(): void
    {
        $path = $this->folder . '/Show.ass';
        file_put_contents($path, "[Events]\nDialogue: nonsense\n");

        $result = $this->reader()->describe($this->external($path, 'ass'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($result->getValue()->fingerprint);
    }

    public function testAMissingFileIsAFailure(): void
    {
        $result = $this->reader()->describe($this->external($this->folder . '/gone.srt'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('gone.srt', $result->getMessage());
    }

    public function testAFileOnAnUnreachableRootIsNotTouched(): void
    {
        $path = $this->folder . '/Show.en.srt';
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\nOne\n");

        $result = $this->reader(ProbeGuardFactory::skipping($path))->describe($this->external($path));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not reachable', $result->getMessage());
    }

    public function testAnEmbeddedSourceComesBackAsItWentIn(): void
    {
        $embedded = (new SubtitleInventoryFactory())->embedded(
            4,
            $this->folder . '/nowhere.mkv',
            '1',
            2,
            'English',
            'en',
            'en',
            ['forced' => false, 'hearingImpaired' => false, 'commentary' => false, 'default' => true],
            SubtitleFormat::Srt,
            'UTF-8',
            611,
            new SourceFingerprint(1, 2),
        );

        $result = $this->reader()->describe($embedded);

        self::assertTrue($result->isSuccess());
        self::assertSame($embedded, $result->getValue());
    }

    private function reader(?UnreachableRootGuard $guard = null): ExternalSubtitleReader
    {
        return new ExternalSubtitleReader(
            $guard ?? ProbeGuardFactory::probesEverything(),
            CueListLoaderFactory::real(),
            new SubtitleInventoryFactory(),
            new ResultHandler(FileTransferFactory::silentLogger()),
        );
    }

    private function external(string $path, string $extension = 'srt'): SubtitleSource
    {
        return (new SubtitleInventoryFactory())->external(
            4,
            $path,
            substr(basename($path), 4),
            new SubtitleNameTags($extension, 'en', 'en', false, false, false, false),
            new MatchEvidence(MatchEvidenceKind::ExactStem),
        );
    }
}
