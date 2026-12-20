<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Web\Services\SubtitleManager\SubtitleTree;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The notes of the subtitle pages that report a limit or a person's own choice, which take the
 * info tone, because the warning tone means something is wrong or needs care before acting.
 */
final class SubtitleNotesToneTest extends TestCase
{
    /** Edit Subtitles lists only its first videos, which is a limit of the dialog and not a fault. */
    public function testTheNoteThatOnlyTheFirstVideosAreListedIsInTheInfoTone(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/subtitle-manager-tree.php', [
            'tree' => new SubtitleTree([], [], [], true, 2000, []),
            'viewState' => ['external' => true, 'embedded' => true, 'image_based' => true, 'preview_collapsed' => false, 'auto_scroll' => true, 'language' => '', 'columns' => [], 'video_size' => 'small', 'cover_video_size' => 'small'],
            'outOfBand' => false,
        ]);

        // The text is one flow container, because a callout lays its children out in a row, and a
        // bare text with the option name beside it would stand in three columns.
        self::assertSame(1, preg_match('#<p class="([^"]*)"><span>Only the first 2,000(?:(?!</span>).)*<span class="option-name">Edit Subtitles</span>(?:(?!</span>).)*fewer\.</span></p>#s', $html, $match), 'The note is drawn as one span.');
        $classes = $match[1] ?? '';
        self::assertStringContainsString('callout--info', $classes);
        self::assertStringNotContainsString('callout--warning', $classes);
    }

    /**
     * New Subtitles says that List New Subtitles is off, which is the person's own choice and not
     * a fault. The line shows only above rows, which need a whole listing to draw, so this reads
     * the tone the template gives it, and InlineStatusTest holds what that tone draws.
     */
    public function testTheLineThatListNewSubtitlesIsOffIsInTheInfoTone(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 5) . '/src/Web/Views/partials/new-subtitles-content.php');

        self::assertSame(1, preg_match("#InlineStatus::html\\('List New Subtitles is off in New Subtitles Settings[^']*', StatusTone::(\\w+)\\)#", $source, $match), 'The line is drawn by InlineStatus.');
        self::assertSame('Info', $match[1] ?? '');
    }
}
