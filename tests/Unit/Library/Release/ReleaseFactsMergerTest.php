<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Release;

use App\Library\Release\ReleaseFactsMerger;
use App\Library\Release\ReleaseFactsParser;
use PHPUnit\Framework\TestCase;

final class ReleaseFactsMergerTest extends TestCase
{
    public function testChangedSourceWinsAndRemovedFactsStay(): void
    {
        $parser = new ReleaseFactsParser();
        $stored = $parser->parse('Show [WEBDL-1080p] -LAZY.mkv');
        $merged = (new ReleaseFactsMerger())->merge(
            $stored,
            $parser->parse('Show [WEBDL-1080p] -LAZY.mkv'),
            $parser->parse('Show DVD.mkv'),
        );

        self::assertSame('dvd', $merged->source);
        self::assertSame('LAZY', $merged->releaseGroup);
    }

    public function testAnUnchangedFilenameFactDoesNotOverwriteAStoredEdit(): void
    {
        $parser = new ReleaseFactsParser();
        $stored = $parser->parse('Show WEBDL-1080p -FOO.mkv');
        $merged = (new ReleaseFactsMerger())->merge(
            $stored,
            $parser->parse('Show WEBDL-1080p -LAZY.mkv'),
            $parser->parse('Show.WEBDL-1080p-LAZY.mkv'),
        );

        self::assertSame('FOO', $merged->releaseGroup);
    }
}
