<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Release;

use App\Library\Release\ReleaseFacts;
use PHPUnit\Framework\TestCase;

final class ReleaseFactsTest extends TestCase
{
    public function testWithChangedOverwritesOnlyNamedFields(): void
    {
        $facts = new ReleaseFacts('webdl', 1080, 'WEBDL-1080p', 'dsnp', 'LAZY', null, false, false, 'v2');

        $patched = $facts->withChanged([
            'release_group' => 'FOO',
            'proper' => true,
        ]);

        self::assertSame('webdl', $patched->source);
        self::assertSame(1080, $patched->resolution);
        self::assertSame('FOO', $patched->releaseGroup);
        self::assertTrue($patched->proper);
        self::assertFalse($patched->repack);
        self::assertSame('v2', $patched->version);
    }

    public function testWithChangedClearsAFieldWithNull(): void
    {
        $facts = ReleaseFacts::empty()->withChanged(['release_group' => 'LAZY']);
        $cleared = $facts->withChanged(['release_group' => null]);

        self::assertNull($cleared->releaseGroup);
        self::assertContains('release_group', $cleared->overrides);
    }

    public function testOverridesAndNotesSurviveFilenameChangesIncludingExplicitFalseAndNull(): void
    {
        $parser = new \App\Library\Release\ReleaseFactsParser();
        $old = $parser->parse('Show.720p.WEB-DL-OLD.mkv');
        $stored = $old->withChanged(['release_group' => null, 'proper' => false, 'notes' => 'Keep me']);
        $merged = (new \App\Library\Release\ReleaseFactsMerger())->merge(
            $stored,
            $old,
            $parser->parse('Show.1080p.PROPER.BluRay-NEW.mkv'),
        );
        self::assertNull($merged->releaseGroup);
        self::assertFalse($merged->proper);
        self::assertSame('Keep me', $merged->notes);
        self::assertSame(1080, $merged->resolution);
    }
}
