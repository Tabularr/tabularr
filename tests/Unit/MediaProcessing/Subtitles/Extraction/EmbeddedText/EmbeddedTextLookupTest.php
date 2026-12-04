<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextLookup;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use PHPUnit\Framework\TestCase;

/** Covers {@see EmbeddedTextLookup}: each state carries what a caller needs and nothing else. */
final class EmbeddedTextLookupTest extends TestCase
{
    public function testPendingCarriesTheKeyAndNoManifest(): void
    {
        $key = new EmbeddedTextKey(1, 2, 3);
        $lookup = EmbeddedTextLookup::pending($key);

        self::assertSame(EmbeddedTextState::Pending, $lookup->state);
        self::assertSame($key, $lookup->key);
        self::assertNull($lookup->manifest);
    }

    public function testReadyTakesItsKeyFromTheManifest(): void
    {
        $manifest = EmbeddedTextManifest::fromExtraction(new EmbeddedTextKey(1, 2, 3), [], 4);
        $lookup = EmbeddedTextLookup::ready($manifest);

        self::assertSame(EmbeddedTextState::Ready, $lookup->state);
        self::assertSame($manifest->key, $lookup->key);
        self::assertSame($manifest, $lookup->manifest);
    }

    public function testFailedCarriesItsReason(): void
    {
        $lookup = EmbeddedTextLookup::failed(null, 'The video cannot be read.');

        self::assertSame(EmbeddedTextState::Failed, $lookup->state);
        self::assertNull($lookup->key);
        self::assertSame('The video cannot be read.', $lookup->reason);
    }
}
