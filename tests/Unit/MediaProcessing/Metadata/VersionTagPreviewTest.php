<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\Web\Presenters\VersionTagSettingsPresenter;
use PHPUnit\Framework\TestCase;

final class VersionTagPreviewTest extends TestCase
{
    public function testHighlightWrapsAStandaloneBracketedTag(): void
    {
        $html = VersionTagSettingsPresenter::highlightAddition('Movie (2009) [CMv1][Bluray-1080p].mkv', 'CMv1');
        self::assertSame(
            'Movie (2009) <span class="version-tag-preview-stamp">[CMv1]</span>[Bluray-1080p].mkv',
            $html,
        );
    }

    public function testHighlightWrapsAMergedTokenWithoutTheWholeBracket(): void
    {
        $html = VersionTagSettingsPresenter::highlightAddition('Show [Anime CMv1][WEBDL-1080p].mkv', 'CMv1');
        self::assertSame(
            'Show [Anime <span class="version-tag-preview-stamp">CMv1</span>][WEBDL-1080p].mkv',
            $html,
        );
    }

    public function testHighlightWrapsADottedTagOnBothSides(): void
    {
        $html = VersionTagSettingsPresenter::highlightAddition('Movie (2009).CMv1.[Bluray-1080p].mkv', 'CMv1');
        self::assertSame(
            'Movie (2009)<span class="version-tag-preview-stamp">.CMv1.</span>[Bluray-1080p].mkv',
            $html,
        );
    }

    public function testHighlightEscapesTheSurroundingFilename(): void
    {
        $html = VersionTagSettingsPresenter::highlightAddition('Show <name> [CMv1].mkv', 'CMv1');
        self::assertSame(
            'Show &lt;name&gt; <span class="version-tag-preview-stamp">[CMv1]</span>.mkv',
            $html,
        );
    }
}
