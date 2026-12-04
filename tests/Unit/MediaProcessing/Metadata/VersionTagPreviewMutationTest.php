<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagPreview;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\Web\Presenters\VersionTagSettingsPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Holds preview escaping and sample output through the public preview API. */
final class VersionTagPreviewMutationTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function highlights(): iterable
    {
        yield 'parentheses' => ['Movie (CMv1).mkv', 'CMv1', 'Movie <span class="version-tag-preview-stamp">(CMv1)</span>.mkv'];
        yield 'regex characters' => ['Movie [A+Bv1].mkv', 'A+Bv1', 'Movie <span class="version-tag-preview-stamp">[A+Bv1]</span>.mkv'];
        yield 'empty stamp' => ['Movie <x> "name".mkv', '', 'Movie &lt;x&gt; &quot;name&quot;.mkv'];
        yield 'absent stamp' => ['Movie <x>.mkv', 'CMv1', 'Movie &lt;x&gt;.mkv'];
        yield 'dotted end' => ['Movie.CMv1', 'CMv1', 'Movie<span class="version-tag-preview-stamp">.CMv1</span>'];
    }

    #[DataProvider('highlights')]
    public function testHighlightEscapesEveryFilenameShape(string $filename, string $stamp, string $expected): void
    {
        self::assertSame($expected, VersionTagSettingsPresenter::highlightAddition($filename, $stamp));
    }

    public function testPreviewReturnsEverySampleWithoutDirectoryNames(): void
    {
        $style = new VersionTagStyle(false, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::End, '', '');
        $lines = (new VersionTagPreview(new VersionTagEditor()))->lines($style);
        self::assertCount(4, $lines);
        foreach (VersionTagPreview::SAMPLES as $index => $sample) {
            self::assertSame(['label' => $sample['label'], 'before' => basename($sample['path']), 'after' => basename($sample['path'])], $lines[$index]);
        }
    }
}
