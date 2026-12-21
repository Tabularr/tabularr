<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Web\Presenters\ReorderFilesDialog;
use App\Web\Presenters\ReorderFilesFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A request that sends a field or two for each row it lists stays under PHP's limit of 1,000
 * fields a form, because PHP drops the fields past it and the kernel then refuses the whole form
 * as cut short. Such a request either goes as a JSON body, which `app/htmx-json-body` sends and
 * which has no limit of fields, or sends only the fields of one list whose rows a page caps well
 * under 1,000.
 */
final class FieldPerRowRequestsTest extends TestCase
{
    /**
     * Reorder Files lists every file of a series and sends two fields for each, the episode the
     * person set and what the dialog showed of the file, so a series of 500 files reached the
     * limit and every press of the dialog was refused.
     */
    public function testReorderFilesSendsTheFieldsOfEveryFileOfALongSeriesAsJson(): void
    {
        $files = [];
        $episodes = [];
        foreach (range(1, 600) as $number) {
            $episodes[] = ['key' => (string) $number, 'label' => sprintf('S01E%03d Episode %d', $number, $number), 'title' => 'Episode ' . $number];
            $files[] = new ReorderFilesFile($number, sprintf('Show - S01E%03d.mkv', $number), (string) $number, (string) $number);
        }
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/reorder-files-modal.php', [
            'titleId' => 18,
            'dialog' => new ReorderFilesDialog(ReorderFilesDialog::TABULARR, $files, $episodes, orderLabel: 'TheTVDB Aired'),
        ]);

        self::assertGreaterThan(1000, preg_match_all('~name(?:=\\\\?"|&quot;:&quot;)(?:seen|choice)\[~', $html), 'the dialog sends more than 1,000 fields for a series of 600 files');
        self::assertSame(1, preg_match('~<div class="modal-backdrop" id="reorder-files-modal"[^>]*>~', $html, $root));
        self::assertStringContainsString('hx-ext="json-body"', $root[0] ?? '', 'every request of the dialog inherits the JSON body from its root');
    }

    /**
     * A row of a connection's Imported list holds two boxes, its link's and its tag's, and a page
     * lists up to 500 rows, so a bar action that sent every checked box sent 1,000 values with
     * all of them checked. Each action sends the boxes of the one list it reads, at most 500.
     */
    public function testEachSelectionBarActionSendsOnlyTheBoxesItReads(): void
    {
        $html = html_entity_decode((new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/_selection-bar.php', [
            'summary' => null,
            'linkConnection' => new TagSyncConnection(1, 'Radarr', 'radarr', TagSyncSettings::defaults(1)),
        ]), ENT_QUOTES | ENT_HTML5);

        self::assertGreaterThan(0, preg_match_all('~<button [^>]*hx-(?:get|post)="([^"]+)"[^>]*>~', $html, $buttons, PREG_SET_ORDER));
        foreach ($buttons as [$tag, $url]) {
            self::assertSame(1, preg_match('~hx-include="([^"]+)"~', $tag, $include), $url);
            $reads = $url === '/ui/tags/links/direction-many' ? 'mapping_ids[]' : 'tag_ids[]';
            self::assertStringContainsString("[data-ttag-select][name='" . $reads . "']:checked", $include[1] ?? '', $url);
            self::assertSame(1, substr_count($include[1] ?? '', '[data-ttag-select]'), $url . ' sends one list of boxes');
        }
    }
}
