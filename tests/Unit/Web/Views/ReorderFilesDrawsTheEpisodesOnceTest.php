<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\ReorderFilesDialog;
use App\Web\Presenters\ReorderFilesFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Reorder Files lists every file of a series, each with a list of every episode of it, so a
 * dialog that drew the episodes in each file's list grew with the square of the series, 178 MB
 * for a series of 1,417 files. The episodes are drawn once, and each file's list reads them.
 */
final class ReorderFilesDrawsTheEpisodesOnceTest extends TestCase
{
    public function testTheDialogGrowsWithTheFilesNotWithTheirSquare(): void
    {
        $small = strlen($this->dialog(100));
        $large = strlen($this->dialog(400));

        // Four times the files, each with four times the episodes, is sixteen times the bytes when
        // every list draws every episode, and four times when the list is drawn once.
        self::assertLessThan(6 * $small, $large, sprintf('100 files draw %d bytes and 400 draw %d.', $small, $large));
    }

    public function testEachFileOpensOnItsEpisodeAndReadsTheOneList(): void
    {
        $html = html_entity_decode($this->dialog(3));

        self::assertSame(1, preg_match('~id="reorder-files-episodes"[^>]*data-combo-options="([^"]*)"~', $this->dialog(3), $list));
        $options = json_decode(html_entity_decode($list[1] ?? ''), true);
        self::assertSame([
            ['value' => '1', 'label' => 'S01E001 Episode 1'],
            ['value' => '2', 'label' => 'S01E002 Episode 2'],
            ['value' => '3', 'label' => 'S01E003 Episode 3'],
        ], $options);
        foreach ([1, 2, 3] as $file) {
            self::assertStringContainsString('"name":"choice[' . $file . ']","value":"' . $file . '"', $html, 'the file opens on the episode it is on now');
        }
        self::assertSame(3, substr_count($html, '"optionsFrom":"reorder-files-episodes"'));
        self::assertSame(0, substr_count($html, '"options":['), 'no file draws the episodes again');
        self::assertSame(3, substr_count($html, '"rests":true'), 'each list is built on its first use');
    }

    private function dialog(int $count): string
    {
        $files = [];
        $episodes = [];
        foreach (range(1, $count) as $number) {
            $episodes[] = ['key' => (string) $number, 'label' => sprintf('S01E%03d Episode %d', $number, $number), 'title' => 'Episode ' . $number];
            $files[] = new ReorderFilesFile($number, sprintf('Show - S01E%03d.mkv', $number), (string) $number, (string) $number);
        }

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/reorder-files-modal.php', [
            'titleId' => 18,
            'dialog' => new ReorderFilesDialog(ReorderFilesDialog::TABULARR, $files, $episodes, orderLabel: 'TheTVDB Aired'),
        ]);
    }
}
