<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaProcessing\Subtitles\Extraction\ExtractedSubtitlePathPlanner;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\UploadSubtitlesPreflight;
use App\Web\Controllers\SubtitleManagerController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\MixedEditSelectionResolver;
use App\Web\Services\StagedOutputNote;
use App\Web\Services\SubtitleManager\SubtitleCoverStep;
use App\Web\Services\SubtitleManager\SubtitleFileActionStep;
use App\Web\Services\SubtitleManager\SubtitleFixStep;
use App\Web\Services\SubtitleManager\SubtitleStepPresenter;
use App\Web\Services\SubtitleManager\SubtitleUploadStepPresenter;
use App\Web\Services\SubtitleManager\SubtitleViewState;
use App\Web\Templating\ViewRenderer;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\BuildsSubtitleApplyRouter;
use Tests\Support\Subtitles\BuildsSubtitleConvertStep;
use Tests\Support\Subtitles\BuildsSubtitleSyncStep;
use Tests\Support\Subtitles\BuildsSubtitleTree;
use Tests\Support\Subtitles\FixedSubtitleComparisons;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

final class SubtitleManagerControllerTest extends TestCase
{
    use BuildsSubtitleApplyRouter;
    use BuildsSubtitleConvertStep;
    use BuildsSubtitleSyncStep;
    use BuildsSubtitleTree;
    use CreatesTemporaryDirectories;

    private SpyLogger $logger;

    /** The timing comparison Basic Sync's panel asks, or null for one that has nothing to compare with. */
    private ?FixedSubtitleComparisons $comparisons = null;

    protected function setUp(): void
    {
        $this->seedSubtitleSeason($this->createTemporaryDirectory('subtitle-manager-controller'));
        $this->logger = new SpyLogger();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testTheModalRendersTheTreeForAFolderAndCarriesTheScope(): void
    {
        $response = $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season]));
        $html = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Edit Subtitles', $html);
        self::assertStringContainsString('2 files, 2 subtitles', $html);
        self::assertStringContainsString('data-scope="folder_path=', $html);
        self::assertStringContainsString('data-on-mount="subtitles.mount"', $html);
        self::assertStringContainsString('data-on-mount="subtitles.mount-tree"', $html);
        self::assertSame(2, substr_count($html, 'data-video-block'));
        self::assertSame(2, substr_count($html, 'sm-video is-open'));
        self::assertStringContainsString('data-subtitle-select-hint', $html);
        self::assertStringContainsString('fa-closed-captioning sm-origin sm-origin--embedded', $html);
        // A subtitle file's chip is a file icon as wide as a track's number, so the rows line up.
        self::assertSame(1, preg_match('/<span class="sm-tn sm-tn--file" data-tooltip="Subtitle file"><i class="[^"]*fa-file-lines[^"]*"[^>]*><\/i><\/span>/', $html), 'The file chip is a file icon.');
        self::assertStringNotContainsString('title="File">F</span>', $html);
        self::assertStringContainsString('<span class="sm-lg" data-col="language" title="English" data-title-value>English</span>', $html);
        self::assertStringNotContainsString('sm-lc sm-lc--plain', $html);
        self::assertStringContainsString('data-subtitle-action="clean"', $html);
        self::assertStringContainsString('data-refuse="spelling:0 convert:1 cover:2 embed:3"', $html, 'The embedded SRT track has no images beside it and cannot be converted, covered, or embedded again, and the Edit step edits it.');
        self::assertStringContainsString('data-refuse="spelling:0 extract:1"', $html, 'The external file has no images in its video and cannot be extracted.');
        self::assertStringContainsString('data-subtitle-action="convert"', $html);
        self::assertStringContainsString('data-subtitle-action="extract"', $html);
        self::assertStringContainsString('data-subtitle-action="embed"', $html);
        self::assertStringContainsString('data-subtitle-action="trash"', $html);
        self::assertStringContainsString('<span class="menu-item-label">Move to Trash</span>', $html);
        // Red marks every destructive action, so the More menu's Move to Trash is red though the trash gives the files back.
        self::assertMatchesRegularExpression('/class="menu-item menu-item--danger"[^>]*data-subtitle-action="trash"/', $html);
        self::assertStringNotContainsString('menu-item--warning', $html);
        self::assertStringContainsString('id="subtitle-preview"', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    /**
     * The hint names the key a command is held with on the computer the browser runs on, and writes
     * a key and a click with a plus sign, as the media table's tooltip does.
     */
    public function testTheSelectHintNamesTheKeyOfTheBrowsersComputer(): void
    {
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        try {
            foreach (['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/27.3 Safari/605.1.15' => 'Cmd', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)' => 'Ctrl'] as $userAgent => $key) {
                $_SERVER['HTTP_USER_AGENT'] = $userAgent;
                $html = $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season]))->getBody();

                self::assertStringContainsString($key . '+click a track row to select it.', $html, $key);
            }
        } finally {
            if ($agent === null) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $agent;
            }
        }
    }

    /**
     * A dialog opened from a New Subtitles row draws that row's strip: why it waits again as a
     * sentence, what asks for a look as the row's short labels with each whole sentence in its
     * tooltip, and below the callout a row of buttons with Back to New Subtitles first, then
     * Ignore, then Checked last.
     */
    public function testADialogOpenedFromNewSubtitlesDrawsTheRowsStrip(): void
    {
        $strip = self::createStub(\App\Web\Services\NewSubtitleStrip::class);
        $alert = new \App\Web\Presenters\NewSubtitleAlert('Ads <found>', 'The cleaner would remove 1 cue, such as "Buy <now>".', \App\Web\Presenters\BadgeTone::Info);
        $strip->method('fields')->willReturn(['newSubtitleId' => 7, 'alerts' => [$alert], 'reason' => 'The video <changed> since you checked this subtitle.', 'state' => '', 'waiting' => true, 'stillInSync' => false, 'done' => '', 'syncSpeed' => '', 'syncOffset' => null, 'manager' => '', 'offersReject' => false, 'offersResync' => false, 'request' => '', 'refusal' => '']);

        $html = $this->controller(strip: $strip)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'new_subtitle' => '7']))->getBody();

        self::assertStringContainsString('id="new-subtitles-strip"', $html);
        self::assertStringContainsString('The video &lt;changed&gt; since you checked this subtitle.', $html);
        self::assertStringContainsString('Ads &lt;found&gt;</span>', $html, 'The alert is the label the row shows.');
        self::assertStringContainsString('data-tooltip="The cleaner would remove 1 cue, such as &quot;Buy &lt;now&gt;&quot;."', $html, 'The whole sentence is the label\'s tooltip.');
        self::assertStringNotContainsString('Mark as Checked', $html);
        self::assertStringNotContainsString('subtitles.open-sync', $html, 'A row whose comparison found no change offers no Basic Sync.');
        self::assertStringNotContainsString('subtitles.open-clean', $html, 'The strip has no Clean button, because the action bar above has Clean.');
        // The strip is the dialog's footer, where its action buttons sit, and the X at the top closes the dialog.
        $footer = self::footer($html);
        self::assertStringContainsString('id="new-subtitles-strip"', $footer);
        self::assertSame(
            1,
            preg_match('/class="callout[^"]*ns-strip-callout".*?<div class="ns-strip-actions">\s*<a [^>]*data-action="new-subtitles.back"[^>]*>.*?Back to New Subtitles<\/a>\s*<span class="ns-strip-end"><button[^>]*\/ui\/new-subtitles\/ignore[^>]*>.*?Ignore<\/button><button[^>]*btn--primary[^>]*\/ui\/new-subtitles\/check[^>]*>.*? Checked<\/button><\/span>/s', $footer),
            'The buttons take a row below the callout: Back to New Subtitles first, then Ignore, and Checked last.',
        );
        self::assertStringNotContainsString('data-action="ctx.dismiss"', $footer, 'The footer has no Close button beside the strip.');
        self::assertStringContainsString('data-subtitle-note hidden', $footer, 'The note is hidden until an action says something.');
        self::assertGreaterThan(strpos($html, 'id="subtitle-preview"'), strpos($html, 'id="new-subtitles-strip"'), 'The strip sits below the cue list.');
        $plain = self::footer($this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season]))->getBody());
        self::assertStringContainsString('data-action="ctx.dismiss"', $plain, 'A dialog opened elsewhere keeps its Close button.');
        self::assertStringNotContainsString('id="new-subtitles-strip"', $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season]))->getBody());
    }

    /**
     * Review opens Edit Subtitles on a walk through the subtitles it shows that wait, which a
     * Review of a selection names in `new_subtitles[]`: the dialog opens on the walk's first
     * subtitle, draws that row's strip with the walk, and keeps the walk and the Checked label in
     * its footer, so Checked moves on and labels each row it checks.
     */
    public function testReviewOpensTheDialogOnItsWalkAndKeepsTheWalkAndTheCheckedLabel(): void
    {
        $asked = [];
        $strip = self::createStub(\App\Web\Services\NewSubtitleStrip::class);
        $strip->method('walk')->willReturnCallback(static function (\App\Web\Services\SubtitleManager\SubtitleTree $tree, array $ids) use (&$asked): \App\Web\Services\NewSubtitleWalk {
            $asked = $ids;

            return new \App\Web\Services\NewSubtitleWalk([8, 7], [7 => 'row-seven', 8 => 'row-eight', 9 => 'row-nine'], [9]);
        });
        $fields = [];
        $strip->method('fields')->willReturnCallback(static function (int $id, string $done = '', bool $readMissing = false, array $walk = []) use (&$fields): array {
            $fields = [$id, $walk];

            return ['newSubtitleId' => $id, 'alerts' => [], 'reason' => '', 'state' => '', 'waiting' => true, 'stillInSync' => false, 'done' => '', 'syncSpeed' => '', 'syncOffset' => null, 'manager' => '', 'offersReject' => false, 'offersResync' => false, 'request' => '', 'refusal' => '', 'walk' => $walk, 'walkAlerts' => [['id' => 7, 'steps' => ['fix' => ['Text errors']]]], 'left' => 2, 'total' => 2];
        });

        $html = $this->controller(strip: $strip)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'new_subtitles' => ['7', '8']]))->getBody();

        self::assertSame([7, 8], $asked, 'The selection is the walk\'s rows to start from.');
        self::assertSame([8, [8, 7]], $fields, 'The strip is the first subtitle of the walk, carrying the walk.');
        self::assertStringContainsString('data-opened="row-eight row-seven"', $html, 'The tree selects every subtitle Review named, the first subtitle of the walk first, which the preview opens on.');
        self::assertStringContainsString('2 of 2 still wait', $html);
        self::assertStringContainsString('data-walk-alerts="' . htmlspecialchars('[{"id":7,"steps":{"fix":["Text errors"]}}]', ENT_QUOTES) . '"', $html, 'The strip names the steps of every subtitle of the walk, which the bar marks for each selected one.');
        $footer = self::footer($html);
        self::assertStringContainsString('data-new-subtitle-walk="' . htmlspecialchars('{"steps":[8,7],"sources":{"7":"row-seven","8":"row-eight","9":"row-nine"},"checked":["row-nine"]}', ENT_QUOTES) . '"', $footer);
        self::assertSame(1, preg_match('/<template data-checked-label><span class="badge[^"]*badge--success[^"]*"[^>]*>Checked<\/span><\/template>/', $footer), 'The footer holds the Checked label the page\'s own checked rows show.');
    }

    /** A strip of a row that nothing asks a look for has no callout, and keeps its buttons. */
    public function testAStripWithNothingToSayHasNoCallout(): void
    {
        $strip = self::createStub(\App\Web\Services\NewSubtitleStrip::class);
        $strip->method('fields')->willReturn(['newSubtitleId' => 7, 'alerts' => [], 'reason' => '', 'state' => '', 'waiting' => true, 'stillInSync' => false, 'done' => '', 'syncSpeed' => '', 'syncOffset' => null, 'manager' => '', 'offersReject' => false, 'offersResync' => false, 'request' => '', 'refusal' => '']);

        $footer = self::footer($this->controller(strip: $strip)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'new_subtitle' => '7']))->getBody());

        self::assertStringNotContainsString('class="callout', $footer);
        self::assertStringContainsString(' Checked</button>', $footer);
        self::assertStringContainsString('Back to New Subtitles', $footer);
    }

    /** After an action the strip says what was done, and a row that is checked says so, each without the alerts. */
    public function testAStripSaysWhatWasDoneOrWhatTheRowIs(): void
    {
        $alert = new \App\Web\Presenters\NewSubtitleAlert('Ads found', 'The cleaner would remove 1 cue.', \App\Web\Presenters\BadgeTone::Info);
        $fields = ['newSubtitleId' => 7, 'alerts' => [$alert], 'reason' => '', 'state' => '', 'waiting' => false, 'stillInSync' => false, 'done' => 'This subtitle is marked as checked.', 'syncSpeed' => '', 'syncOffset' => null, 'manager' => '', 'offersReject' => false, 'offersResync' => false, 'request' => '', 'refusal' => ''];
        $done = self::createStub(\App\Web\Services\NewSubtitleStrip::class);
        $done->method('fields')->willReturn($fields);
        $footer = self::footer($this->controller(strip: $done)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'new_subtitle' => '7']))->getBody());
        self::assertStringContainsString('This subtitle is marked as checked.', $footer);
        self::assertStringNotContainsString('Ads found', $footer);
        self::assertStringNotContainsString('/ui/new-subtitles/check', $footer, 'A row that does not wait offers no Checked.');

        $state = self::createStub(\App\Web\Services\NewSubtitleStrip::class);
        $state->method('fields')->willReturn([...$fields, 'alerts' => [], 'done' => '', 'state' => 'This subtitle is ignored on the New Subtitles page.']);
        $footer = self::footer($this->controller(strip: $state)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'new_subtitle' => '7']))->getBody());
        self::assertStringContainsString('This subtitle is ignored on the New Subtitles page.', $footer);
    }

    /** A strip whose row's timing comparison found a change offers Basic Sync with that change. */
    public function testAStripOffersBasicSyncWithTheChangeTheComparisonFound(): void
    {
        $strip = self::createStub(\App\Web\Services\NewSubtitleStrip::class);
        $strip->method('fields')->willReturn(['newSubtitleId' => 7, 'alerts' => [], 'reason' => '', 'state' => '', 'waiting' => true, 'stillInSync' => false, 'done' => '', 'syncSpeed' => 'none', 'syncOffset' => -1400, 'manager' => '', 'offersReject' => false, 'offersResync' => false, 'request' => '', 'refusal' => '']);

        $html = $this->controller(strip: $strip)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'new_subtitle' => '7']))->getBody();

        self::assertSame(1, preg_match('/<button[^>]*data-action="subtitles.open-sync"[^>]*>/', $html, $button), 'The strip draws a Basic Sync button.');
        self::assertStringContainsString('data-speed="none"', $button[0] ?? '');
        self::assertStringContainsString('data-offset="-1400"', $button[0] ?? '');
    }

    /**
     * A strip of a subtitle Bazarr downloaded, opened through Review, offers Ask Bazarr to Sync and
     * Delete and Blacklist, and says what the row's request to Bazarr is doing.
     */
    public function testAStripOfABazarrDownloadOffersTheRequestsToBazarr(): void
    {
        $strip = self::createStub(\App\Web\Services\NewSubtitleStrip::class);
        $strip->method('fields')->willReturn(['newSubtitleId' => 7, 'alerts' => [], 'reason' => '', 'state' => '', 'waiting' => true, 'stillInSync' => false, 'done' => '', 'syncSpeed' => '', 'syncOffset' => null, 'manager' => 'Bazarr', 'offersReject' => true, 'offersResync' => true, 'request' => 'Bazarr\'s sync moved it 1.3 seconds later.', 'refusal' => '']);

        $response = $this->controller(strip: $strip)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'new_subtitle' => '7']));
        $html = html_entity_decode($response->getBody(), ENT_QUOTES);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Ask Bazarr to Sync', $html);
        self::assertStringContainsString('Delete and Blacklist This Subtitle?', $html);
        self::assertStringContainsString("Bazarr's sync moved it 1.3\u{00A0}seconds later.", $html, 'The strip keeps a number with its unit.');
    }

    /**
     * Library Access set to Read Only turns the strip's requests to Bazarr off and says why, as
     * `aria-disabled` buttons the keyboard still reaches, as the off buttons of a row are.
     */
    public function testAStripUnderReadOnlyLibraryAccessTurnsTheRequestsOff(): void
    {
        $strip = self::createStub(\App\Web\Services\NewSubtitleStrip::class);
        $strip->method('fields')->willReturn(['newSubtitleId' => 7, 'alerts' => [], 'reason' => '', 'state' => '', 'waiting' => true, 'stillInSync' => false, 'done' => '', 'syncSpeed' => '', 'syncOffset' => null, 'manager' => 'Bazarr', 'offersReject' => true, 'offersResync' => true, 'request' => '', 'refusal' => 'Library Access is read only.']);

        $response = $this->controller(strip: $strip)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'new_subtitle' => '7']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, substr_count($response->getBody(), ' aria-disabled="true" data-tooltip="Library Access is read only."'), 'Ask Bazarr to Sync and Delete and Blacklist are off and say why.');
        self::assertStringNotContainsString(' disabled data-tooltip="Library Access is read only."', $response->getBody(), 'Neither is disabled, which the keyboard skips.');
        self::assertStringNotContainsString('/ui/new-subtitles/ask', $response->getBody());
    }

    /** The markup of the dialog's first footer, from its opening tag to the footer of the steps. */
    private static function footer(string $html): string
    {
        self::assertSame(1, preg_match('/<div class="modal-footer[^"]*" data-step1>.*?(?=<div class="modal-footer modal-footer--split" data-step-slot="footer")/s', $html, $match), 'The dialog draws its footer.');

        return $match[0] ?? '';
    }

    /** An offset in the address opens Basic Sync with it, with No Change as the speed when none is named, and an offset Basic Sync refuses is dropped. */
    public function testAnOffsetInTheAddressOpensBasicSyncWithIt(): void
    {
        $html = $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'offset' => '-1400']))->getBody();
        self::assertStringContainsString('data-open-speed="none"', $html);
        self::assertStringContainsString('data-open-offset="-1400"', $html);

        $tooFar = $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, 'offset' => '36000001']))->getBody();
        self::assertStringNotContainsString('data-open-offset', $tooFar);
        self::assertStringNotContainsString('data-open-speed', $tooFar);
    }

    public function testTheFilterBarCountsEachKindAndOffersShowAll(): void
    {
        $html = $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season]))->getBody();
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $counts = [];
        $quiet = [];
        foreach (['external', 'embedded', 'image_based'] as $kind) {
            $counts[$kind] = $xpath->evaluate('string(//button[@data-kind="' . $kind . '"]/b[@class="chip__count"])');
            $quiet[$kind] = $xpath->evaluate('contains(//button[@data-kind="' . $kind . '"]/@class, "chip--muted")');
        }

        self::assertSame(['external' => '1', 'embedded' => '1', 'image_based' => '0'], $counts);
        self::assertSame(['external' => false, 'embedded' => false, 'image_based' => true], $quiet);
        self::assertSame('including', $xpath->evaluate('normalize-space(//span[contains(@class, "sm-kind")][button/@data-kind="image_based"]/span)'));
        self::assertSame('Show All', $xpath->evaluate('normalize-space(//*[@data-subtitle-hidden][@hidden]//button[@data-action="subtitles.show-all"])'));
        self::assertStringNotContainsString('data-opened', $html, 'A folder opens on no subtitle.');
    }

    public function testASubtitleFileOpensOnItsRowAndARefreshDoesNot(): void
    {
        $subtitle = $this->seedFile($this->libraryDatabase($this->treeRoot . '/db')->getDb(), $this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt');
        $query = ['folder_path' => $this->season, 'opened_ids' => [(string) $subtitle]];

        $html = $this->controller()->dialog(new Request('GET', '/partials/subtitles', $query))->getBody();

        self::assertSame(1, preg_match('/data-opened="([^" ]+)"/', $html, $opened));
        self::assertStringContainsString('data-source="' . ($opened[1] ?? '') . '" data-key="external:' . $this->episodes[1] . ':', $html);
        self::assertStringNotContainsString('opened_ids', $html, 'The scope a refresh sends names no opened file.');
    }

    /**
     * A selection of the whole Media table starts with music, and Edit Subtitles read the first
     * 1,000 files of a selection, so it opened with no video. It reads the first videos of the
     * selection now.
     */
    public function testASelectionThatStartsWithMoreMusicThanTheTreeListsOpensOnItsVideos(): void
    {
        $db = $this->libraryDatabase($this->treeRoot . '/db')->getDb();
        $db->exec('BEGIN');
        $music = [];
        for ($n = 1; $n <= 1200; $n++) {
            $music[] = (string) $this->seedFile($db, $this->treeRoot . '/Music/Track ' . $n . '.mp3');
        }
        $db->exec('COMMIT');

        $html = $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['file_ids' => [...$music, (string) $this->episodes[1]]]))->getBody();

        self::assertStringNotContainsString('None of these files is a video in the library.', $html);
        self::assertStringContainsString('data-video-id="' . $this->episodes[1] . '"', $html);
    }

    public function testOneFileOpensItsRowAndSaysDroppedFilesMatchIt(): void
    {
        $html = $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['file_ids' => [(string) $this->episodes[1]]]))->getBody();

        self::assertStringContainsString('sm-video is-open', $html);
        self::assertStringContainsString('They are matched to this video.', $html);
    }

    public function testNoLanguageIsAvailableAndStaysSelectedWithoutUntaggedSubtitles(): void
    {
        $html = $this->controller(language: '??')->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season]))->getBody();
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $nodes = $xpath->query('//*[@data-action-change="subtitles.language"]');
        self::assertNotFalse($nodes);
        $combo = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $combo);
        $config = json_decode($combo->getAttribute('data-combo'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);

        self::assertSame('??', $config['value']);
        self::assertSame([
            ['value' => '', 'label' => 'All Languages'],
            ['value' => '??', 'label' => 'No Language'],
            ['value' => 'en', 'label' => 'English'],
        ], $config['options']);
        self::assertStringContainsString('data-language="??"', $html);
    }

    public function testNoScopeAndAFolderAboveATitleShowAReasonInsteadOfTheModal(): void
    {
        $empty = $this->controller()->dialog(new Request('GET', '/partials/subtitles'))->getBody();
        $above = $this->controller(false)->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->treeRoot]))->getBody();

        self::assertStringContainsString('No files selected.', $empty);
        self::assertStringContainsString('opens on a title folder', $above);
        self::assertStringNotContainsString('subtitle-manager', $above);
    }

    public function testTheTreeRefreshSwapsTheHeaderCountOutOfBand(): void
    {
        $html = $this->controller()->tree(new Request('GET', '/partials/subtitles/tree', ['folder_path' => $this->season]))->getBody();

        self::assertStringContainsString('id="subtitle-manager-count" hx-swap-oob="true"', $html);
        self::assertStringContainsString('data-subtitle-tree', $html);
        self::assertStringNotContainsString('modal-backdrop', $html);
    }

    public function testOneFileRowComesBackWithItsTextRead(): void
    {
        $html = $this->controller()->video(new Request('GET', '/partials/subtitles/video', ['video_id' => (string) $this->episodes[1], 'open' => '1']))->getBody();

        self::assertStringContainsString('data-details="read"', $html);
        self::assertStringContainsString('sm-video is-open', $html);
        self::assertStringContainsString('<span class="sm-cu" data-col="cues">2</span>', $html);
    }

    public function testAFileRowWithoutAnIdOrForAGoneVideoAnswersWithAnError(): void
    {
        self::assertSame(400, $this->controller()->video(new Request('GET', '/partials/subtitles/video'))->getStatusCode());
        self::assertSame(404, $this->controller()->video(new Request('GET', '/partials/subtitles/video', ['video_id' => '987654']))->getStatusCode());
    }

    /**
     * A language alert opens Label with the row's language set, and May be forced with the row's
     * role set to Forced, so the dialog carries those values. A value that is not a two-letter
     * code or the Forced role, or another step, carries none.
     */
    public function testALabelAlertOpensLabelWithTheValuesItNames(): void
    {
        self::assertStringContainsString('data-open-label-values="{&quot;language&quot;:&quot;en&quot;}"', $this->dialogOn(['step' => 'name', 'label_language' => 'en']));
        self::assertStringContainsString('data-open-label-values="{&quot;role&quot;:&quot;forced&quot;}"', $this->dialogOn(['step' => 'name', 'label_role' => 'forced']));
        self::assertStringNotContainsString('data-open-label-values', $this->dialogOn(['step' => 'name', 'label_language' => 'english', 'label_role' => 'default']));
        self::assertStringNotContainsString('data-open-label-values', $this->dialogOn(['step' => 'fix', 'label_language' => 'en']));
    }

    /**
     * Label lists the cues of its first row under the rows, and of the row a person picked once one
     * is picked, each with its number, start, and text, and nothing in the list changes anything.
     */
    public function testLabelListsTheCuesOfTheFirstRowOrOfThePickedRow(): void
    {
        $embedded = 'embedded:' . $this->episodes[2] . ':uid:333';
        $one = $this->step('name', ['sources' => [['key' => $this->externalKey(), 'name' => ['sdh' => 'keep']]]])->getBody();
        $picked = $this->step('name', ['focus' => $this->externalKey(), 'sources' => [
            ['key' => $embedded, 'name' => ['sdh' => 'keep']],
            ['key' => $this->externalKey(), 'name' => ['sdh' => 'keep']],
        ]])->getBody();
        $first = $this->step('name', ['sources' => [
            ['key' => $embedded, 'name' => ['sdh' => 'keep']],
            ['key' => $this->externalKey(), 'name' => ['sdh' => 'keep']],
        ]])->getBody();

        $cues = self::section($one, 'Cues');
        self::assertStringContainsString('<span class="sm-fname"><bdi>Harbor Lights - S01E01 - Pilot Light.en.srt</bdi></span>', $cues);
        self::assertStringContainsString('2 cues', $cues);
        self::assertStringContainsString('<td class="data-table__num">1</td><td class="data-table__num">00:00:01,000</td><td class="sm-sync-text "><span class="sm-sync-line" dir="auto">One</span></td>', $cues);
        self::assertStringContainsString('<td class="data-table__num">2</td><td class="data-table__num">00:00:03,000</td><td class="sm-sync-text "><span class="sm-sync-line" dir="auto">Two</span></td>', $cues);
        self::assertStringNotContainsString('Click a row to show its cues.', $cues);
        self::assertDoesNotMatchRegularExpression('/<(input|button|select|textarea)\b/', $cues);
        self::assertStringContainsString('data-step-focus="' . htmlspecialchars($this->externalKey()) . '"', self::section($picked, 'Cues'));
        self::assertStringContainsString('<span class="sm-sync-line" dir="auto">One</span>', self::section($picked, 'Cues'));
        self::assertStringContainsString('Click a row to show its cues.', self::section($picked, 'Cues'));
        self::assertStringContainsString('data-step-focus="' . $embedded . '"', self::section($first, 'Cues'));
    }

    /**
     * The dialog opened on the season with the query's values.
     *
     * @param array<string, string> $query
     */
    private function dialogOn(array $query): string
    {
        return $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_path' => $this->season, ...$query]))->getBody();
    }

    /**
     * Label's language list writes each language as the Edit Tracks picker does: its code, a
     * space, and its name.
     */
    public function testLabelsLanguageListWritesTheCodeThenTheNameAsThePickerDoes(): void
    {
        $html = $this->step('name', ['sources' => [['key' => $this->externalKey(), 'name' => ['sdh' => 'keep']]]])->getBody();

        self::assertStringContainsString('<button type="button" class="menu-item lang-field-opt" data-value="en">en English</button>', $html);
        self::assertStringContainsString('<button type="button" class="menu-item lang-field-opt" data-value="yi">yi Yiddish</button>', $html);
        self::assertStringNotContainsString('EN (English)', $html);
    }

    /** The part of `$html` from the section labeled `$label` to its end. */
    private static function section(string $html, string $label): string
    {
        $start = strpos($html, '<section class="sm-label-cues" aria-label="' . $label . '">');
        self::assertNotFalse($start, 'The ' . $label . ' section is drawn.');
        $end = strpos($html, '</section>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    public function testNamesStepTwoListsTheSubtitlesTheirChangeAndTheTasksItRuns(): void
    {
        $response = $this->step('name', ['sources' => [
            ['key' => $this->externalKey(), 'name' => ['sdh' => 'on']],
            ['key' => 'embedded:' . $this->episodes[2] . ':uid:333', 'name' => ['language' => 'fr']],
        ]]);
        $html = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        foreach (['header', 'body', 'footer'] as $part) {
            self::assertStringContainsString('data-step-part="' . $part . '"', $html);
        }
        self::assertStringContainsString('2 subtitles in 2 files', $html);
        self::assertStringContainsString('Runs two tasks: Rename Subtitle Files on 1 file and Edit Tracks on 1 video.', $html);
        self::assertStringContainsString('Apply to 2 files', $html);
        self::assertMatchesRegularExpression('/data-after-options-toggle[^>]*>\s*Run Options/', $html);
        self::assertStringContainsString('Harbor Lights - S01E01 - Pilot Light<wbr><span class="text-nowrap">.en</span><span class="sm-c"><span class="text-nowrap">.sdh</span></span><span class="text-nowrap">.srt</span>', $html);
        self::assertStringContainsString('<span class="lang-field is-modified">', $html);
        self::assertStringContainsString('<span class="lang-field-name" aria-hidden="true"><bdi>French</bdi></span>', $html);
        self::assertSame(2, substr_count($html, '<span class="badge badge--sm badge--accent-highlight">Modified</span>'));
        self::assertStringContainsString('data-action="subtitles.back"', $html);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*type="application\/json")/', $html, 'A swapped response runs no script, and carries data only as JSON.');
    }

    public function testAnUncheckedSubtitleStaysOnTheLeftAndLeavesTheTableAndTheApply(): void
    {
        $html = $this->step('name', [
            'sources' => [
                ['key' => $this->externalKey(), 'name' => ['sdh' => 'on']],
                ['key' => 'embedded:' . $this->episodes[2] . ':uid:333', 'name' => ['language' => 'fr']],
            ],
            'excluded' => [$this->externalKey()],
        ])->getBody();

        self::assertStringContainsString('sm-si is-excluded', $html);
        self::assertSame(1, substr_count($html, 'data-step-row='));
        self::assertStringContainsString('Runs Edit Tracks on 1 video.', $html);
        self::assertStringContainsString('Apply to 1 file', $html);
    }

    public function testCleansStepTwoPreviewsTheFocusedSubtitleAndNamesBothTasks(): void
    {
        $response = $this->step('clean', ['sources' => [
            ['key' => $this->externalKey()],
            ['key' => 'embedded:' . $this->episodes[2] . ':uid:333'],
        ]]);
        $html = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Clean Subtitles', $html);
        self::assertStringContainsString('data-step-focus="' . htmlspecialchars($this->externalKey(), ENT_QUOTES) . '"', $html);
        self::assertStringContainsString('Runs two tasks: Clean Subtitle Files on 1 file and Clean Embedded Subtitles on 1 video.', $html);
        self::assertStringContainsString('Clean 2 files', $html);
        self::assertStringContainsString('No Change', $html, 'The row of the focused file shows what its preview found.');
        self::assertStringContainsString('data-step-changed="0"', $html);
        self::assertStringContainsString('data-step-analysis-status', $html);
        self::assertStringContainsString('data-action="subtitles.step-analyze-all"', $html);
        self::assertStringContainsString('type="application/json" data-step-options-schema', $html);
        self::assertStringContainsString('Nothing to clean. This subtitle is clean.', $html);
        self::assertSame(2, substr_count($html, 'class="diff-view__row '), 'Both cues of the file are in the diff.');
        self::assertStringContainsString('data-action="subtitles.step-focus"', $html);
    }

    /**
     * A click anywhere on a subtitle's card in the list opens it, the line of its result chips
     * included, so the card itself carries the action and the subtitle's key, beside the button
     * of its name that the keyboard reaches.
     */
    public function testEachPickableCardOfTheListOpensItsSubtitleWhereverItIsClicked(): void
    {
        $embedded = 'embedded:' . $this->episodes[2] . ':uid:333';
        $html = $this->step('clean', ['sources' => [['key' => $this->externalKey()], ['key' => $embedded]]])->getBody();

        foreach ([$this->externalKey(), $embedded] as $key) {
            $escaped = htmlspecialchars($key, ENT_QUOTES);
            self::assertMatchesRegularExpression(
                '~<div class="sm-si is-pickable[^"]*"\s+data-action="subtitles\.step-pick-row" data-step-source="' . preg_quote($escaped, '~') . '"~',
                $html,
            );
            self::assertStringContainsString('class="sm-si-pick" data-action="subtitles.step-focus" data-key="' . $escaped . '"', $html);
        }
    }

    public function testConvertsStepTwoPreviewsTheFocusedSubtitleWithTheTargetDrawnApart(): void
    {
        file_put_contents($this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt', "1\n00:00:01,000 --> 00:00:02,000\n<i>One</i>\n");
        $response = $this->step('convert', [
            'sources' => [
                ['key' => $this->externalKey()],
                ['key' => 'embedded:' . $this->episodes[2] . ':uid:333'],
            ],
            'options' => ['target_format' => 'ass'],
        ]);
        $html = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Convert Subtitle Files', $html);
        self::assertStringContainsString('data-convert-panel', $html);
        self::assertStringContainsString('Runs Convert Subtitle Files on 1 file.', $html);
        self::assertStringContainsString('Convert 1 file', $html);
        self::assertStringContainsString('Embedded tracks cannot be converted to ASS.', $html);
        self::assertStringContainsString('data-target="ass" data-default="srt"', $html);
        self::assertStringContainsString('type="application/json" data-step-after-text', $html);
        self::assertStringContainsString('id="sm-convert-options"', $html);
        self::assertStringContainsString('data-step-options hidden', $html);
        self::assertStringContainsString('<span class="cue-diff__tag" dir="ltr">&lt;i&gt;</span>One<span class="cue-diff__tag" dir="ltr">&lt;/i&gt;</span>', $html, 'A markup cue sets its tags apart.');
    }

    /** The switch ends the title row and the options sit in the video's column. */
    #[DataProvider('actionsWithAVideo')]
    public function testEachActionWithAVideoDrawsTheSizeSwitchInItsTitleRowAndTheOptionsInTheSide(string $action, bool $options): void
    {
        $html = $this->step($action, ['sources' => [['key' => $this->externalKey()]]])->getBody();
        $title = strpos($html, 'sm-act-title');
        $size = strpos($html, 'data-action="subtitles.video-size" data-size="hidden"');
        $layout = strpos($html, 'data-step-layout');
        $side = strpos($html, 'sm-vl-side');

        self::assertIsInt($title);
        self::assertIsInt($size);
        self::assertIsInt($layout);
        self::assertIsInt($side);
        self::assertTrue($title < $size && $size < $layout && $layout < $side);
        self::assertSame(3, substr_count($html, 'data-action="subtitles.video-size"'));
        self::assertStringNotContainsString('data-diff-view="video"', $html);
        self::assertStringNotContainsString('-video-toggle', $html);
        if ($options) {
            self::assertGreaterThan($side, (int) strpos($html, 'data-step-options '));
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function actionsWithAVideo(): iterable
    {
        yield 'Clean' => ['clean', true];
        yield 'Basic Sync' => ['sync', false];
        yield 'Convert' => ['convert', true];
    }

    /** Fix and Cover draw the same frame, read from their partials because this test builds no step of theirs. */
    public function testFixAndCoverShareTheFrameOfThePanelsWithAVideo(): void
    {
        $partials = [
            'fix' => dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-fix.php',
            'cover' => dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-cover.php',
        ];
        foreach ($partials as $action => $path) {
            $partial = (string) file_get_contents($path);

            self::assertSame(1, substr_count($partial, "include __DIR__ . '/_subtitle-step-video-size.php'"), $action);
            self::assertMatchesRegularExpression('/data-step-layout.*sm-vl-side.*sm-vl-slot.*data-step-player.*_subtitle-step-options-panel\.php/s', $partial, $action);
        }
    }

    public function testEveryStepListFoldsToARailAndAnActionWithNoVideoDrawsNoSizeSwitch(): void
    {
        $html = $this->step('trash', ['sources' => [['key' => $this->externalKey()]]])->getBody();

        self::assertStringContainsString('data-action="subtitles.step-list" data-fold="0"', $html);
        self::assertStringContainsString('data-action="subtitles.step-list" data-fold="1"', $html);
        self::assertStringNotContainsString('subtitles.video-size', $html);
    }

    public function testTheTrashStepAppliesInRedBecauseRedMarksEveryDestructiveAction(): void
    {
        $html = $this->step('trash', ['sources' => [['key' => $this->externalKey()]]])->getBody();

        self::assertMatchesRegularExpression('/<button type="button" class="btn btn--danger" data-action="subtitles\.apply"/', $html);
        self::assertStringNotContainsString('btn--primary-warning', $html);
        // The step's own icon, in the stepper and over its list, is red too, as the More menu's row is.
        self::assertStringContainsString('<span class="sm-stepper-now sm-stepper-now--danger">', $html);
        self::assertStringContainsString('<div class="sm-act-head sm-act-head--danger">', $html);
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/subtitle-step.css');
        self::assertMatchesRegularExpression('/\.sm-stepper-now--danger > i,\s*\.sm-act-head--danger h3 > i \{\s*color: var\(--danger-icon\);/', $css);
    }

    public function testBasicSyncPreviewsEveryCueBeforeAndAfterAndNamesBothTasks(): void
    {
        file_put_contents($this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt', "1\n00:00:01,000 --> 00:00:02,000\nCredits\n\n2\n00:00:05,000 --> 00:00:07,000\nHello.\n");
        $response = $this->step('sync', [
            'sources' => [
                ['key' => $this->externalKey()],
                ['key' => 'embedded:' . $this->episodes[2] . ':uid:333'],
            ],
            'options' => ['offset_ms' => -2500],
        ]);
        $html = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Basic Sync', $html);
        self::assertStringContainsString('data-sync-panel', $html);
        self::assertStringContainsString('Runs two tasks: Retime Subtitle Files on 1 file and Retime Embedded Subtitles on 1 video.', $html);
        self::assertStringContainsString('Sync 2 files', $html);
        self::assertStringContainsString('Earlier by 2.5 s', $html);
        self::assertStringContainsString('data-step-keep="sync-controls:-2500:none:1"', $html, 'The controls carry the key app/subtitle-step-sync gives them for these values.');
        self::assertStringContainsString('data-start="5000" data-end="7000"', $html, 'A row carries its source times for the live retime.');
        self::assertStringContainsString('<span class="sm-sync-new" data-sync-new="start">00:00:02,500</span></td><td class="data-table__num"><span class="sm-sync-new" data-sync-new="end">00:00:04,500</span>', $html);
        self::assertStringContainsString('<tr class="sm-sync-row is-removed" data-start="1000" data-end="2000"', $html, 'A cue that ends before zero is removed.');
        self::assertStringContainsString('1 cue moved', $html, 'The row of the focused file shows what its preview found.');
        self::assertStringContainsString('type="application/json" data-sync-source', $html);
        self::assertStringContainsString('type="application/json" data-sync-after', $html);
        // The offset's field, its unit, and the two buttons that nudge it are one group that never
        // breaks apart, so a narrow panel moves them under the label together.
        self::assertMatchesRegularExpression('~<span class="sm-sync-offset">\s*<button[^>]+data-direction="-1".*?<input[^>]+data-sync-field="offset_ms".*?<span class="sm-muted">ms</span>\s*<button[^>]+data-direction="1".*?</button>\s*</span>~s', $html);
        self::assertStringContainsString('data-step-player', $html);
    }

    /**
     * Basic Sync opened in Edit Subtitles on a subtitle that New Subtitles never listed still
     * compares its timing, says what it found, and offers the change for the panel to fill in.
     */
    public function testBasicSyncOnOneSubtitleOffersWhatTheTimingComparisonFound(): void
    {
        $this->comparisons = new FixedSubtitleComparisons(self::comparison(-1400, SubtitleSpeed::None));

        $html = $this->step('sync', ['sources' => [['key' => $this->externalKey()]]])->getBody();

        self::assertStringContainsString('This subtitle is about 1.4 seconds late against the English subtitle inside the video. Moved 1.4 seconds earlier, 412 of its 450 spoken lines start within half a second of the same line there.', str_replace('&nbsp;', ' ', $html));
        self::assertStringNotContainsString('Basic Sync opens with', $html, 'Basic Sync is already open.');
        self::assertSame(1, preg_match('/data-sync-suggest="([^"]*)"/', $html, $suggest), 'The panel carries the change for app/subtitle-step-sync to fill in.');
        self::assertSame(['offset_ms' => -1400, 'speed' => 'none'], json_decode(html_entity_decode($suggest[1] ?? ''), true));
        self::assertCount(1, $this->comparisons->compared);
        self::assertSame('en', $this->comparisons->compared[0]->languageCode, 'The subtitle is compared in its own language first.');
        self::assertNotNull($this->comparisons->compared[0]->filePath, 'A subtitle file is compared as the file it is.');
    }

    /** A comparison that is not sure, or that had nothing to compare with, says nothing and fills in nothing. */
    public function testBasicSyncSaysNothingWhenTheComparisonIsNotSure(): void
    {
        $this->comparisons = new FixedSubtitleComparisons(SubtitleComparison::of(
            new SubtitleTimingMatch(false, SubtitleTimingMethod::Timing, 0, SubtitleSpeed::None, 8, 450, 460, 0.2),
            'the English subtitle inside the video',
            'track:text:order:2',
            1,
        ));

        $html = $this->step('sync', ['sources' => [['key' => $this->externalKey()]]])->getBody();

        self::assertStringNotContainsString('data-sync-suggest', $html);
        self::assertStringNotContainsString('data-sync-comparison', $html);
        self::assertStringNotContainsString('the English subtitle inside the video', $html);
    }

    /** One offset applies to every checked subtitle, so with two checked the panel says what it found for the one shown and fills in nothing. */
    public function testBasicSyncOnTwoSubtitlesSaysButFillsInNothing(): void
    {
        $this->comparisons = new FixedSubtitleComparisons(self::comparison(-1400, SubtitleSpeed::None));

        $html = $this->step('sync', ['sources' => [['key' => $this->externalKey()], ['key' => 'embedded:' . $this->episodes[2] . ':uid:333']]])->getBody();

        self::assertStringContainsString('data-sync-comparison', $html);
        self::assertStringNotContainsString('data-sync-suggest', $html);
    }

    /** A comparison that waits for a track to be extracted says so and draws the panel again when the extraction ends. */
    public function testBasicSyncWaitsForTheReferenceToBeExtracted(): void
    {
        $this->comparisons = new FixedSubtitleComparisons(SubtitleComparison::waiting('the English subtitle inside the video'));

        $html = $this->step('sync', ['sources' => [['key' => $this->externalKey()]]])->getBody();

        self::assertStringContainsString('Tabularr is extracting the English subtitle inside the video to compare the timing of this subtitle with it, and fills in the offset and speed it finds when that is done.', $html);
        self::assertSame(1, preg_match('/<[^>]*data-sync-comparison[^>]*>/', $html, $note));
        self::assertStringContainsString('data-step-pending', $note[0] ?? '');
        self::assertStringContainsString('data-mercure-url=', $note[0] ?? '');
        self::assertStringNotContainsString('data-sync-suggest', $html);
    }

    private static function comparison(int $offsetMs, SubtitleSpeed $speed): SubtitleComparison
    {
        return SubtitleComparison::of(
            new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, $offsetMs, $speed, 412, 450, 460, 0.9),
            'the English subtitle inside the video',
            'track:text:order:2',
            1,
        );
    }

    public function testBasicSyncWithNoOffsetAndNoSpeedOffersNothingToApply(): void
    {
        $html = $this->step('sync', ['sources' => [['key' => $this->externalKey()]]])->getBody();

        self::assertStringContainsString('Nothing changes. Set an offset or a speed.', $html);
        self::assertStringContainsString('data-apply-count="0" disabled', $html);
        self::assertStringContainsString('No timing change', $html);
    }

    public function testBasicSyncNamesAValueOutOfRangeAndAppliesNothing(): void
    {
        $html = $this->step('sync', ['sources' => [['key' => $this->externalKey()]], 'options' => ['speed' => 'custom', 'speed_factor' => 4]])->getBody();

        self::assertStringContainsString('The custom speed factor is outside 0.5&nbsp;to 2. Nothing is synced until this is corrected.', $html);
        self::assertStringContainsString('data-apply-count="0" disabled', $html);
    }

    public function testAStepTwoThatDoesNotExistAnswersNotFound(): void
    {
        $body = ['sources' => [['key' => $this->externalKey()]]];

        self::assertSame(404, $this->step('unknown', $body)->getStatusCode());
        self::assertSame(400, $this->step('upload', $body)->getStatusCode());
        self::assertSame(400, $this->step('name', ['sources' => []])->getStatusCode());
    }

    public function testRemembersAFieldAndRefusesAnUnknownOneWithALoggedReason(): void
    {
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::once())->method('upsertRaw')->with('subtitle_manager.show_image_based', '1')->willReturn(Result::successWithBool(true));
        $controller = $this->controller(true, $settings);

        $saved = $controller->saveView(new Request('POST', '/ui/subtitles/view', [], [], ['field' => 'image_based', 'value' => '1']));
        $refused = $controller->saveView(new Request('POST', '/ui/subtitles/view', [], [], ['field' => 'theme', 'value' => 'dark']));

        self::assertSame(200, $saved->getStatusCode());
        self::assertSame(400, $refused->getStatusCode());
        self::assertStringContainsString('"ok":false', $refused->getBody());
        self::assertStringContainsString('could not remember theme', implode("
", $this->logger->messagesAt(LogLevel::Notice)));
    }

    private function controller(bool $titleScope = true, ?AppSettingsRepository $settings = null, string $language = '', ?MixedEditSelectionResolver $mixed = null, ?ViewRenderer $renderer = null, ?\App\Web\Services\NewSubtitleStrip $strip = null): SubtitleManagerController
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key !== 'subtitle_manager.show_image_based' && $key !== 'subtitle_manager.preview_collapsed');
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === 'subtitle_manager.columns' ? 'language,flags,format,cues,status' : $language);
        $inventory = $this->inventoryService();
        $mediaServers = self::createStub(MediaServerNotifyOptionsResolver::class);
        $mediaServers->method('resolve')->willReturn(['names' => [], 'reason' => 'No media server can be updated about this selection.']);

        return new SubtitleManagerController(
            $this->treeService($titleScope),
            new SubtitleViewState($config, $settings ?? self::createStub(AppSettingsRepository::class), new ResultHandler($this->logger)),
            $inventory,
            $this->subtitleApplyRouter($inventory, null, [
                $this->episodes[2] => self::mkvRecord($this->episodes[2], [['stream_order' => 2, 'unique_id' => '333', 'format' => 'UTF-8', 'language' => 'en']]),
            ]),
            new SubtitleStepPresenter(new LanguageUtils(), new LanguageCatalog(new LanguageUtils())),
            $this->cleanStep($this->externalOnlyPreviewReader($this->treeRoot . '/embedded-text'), $this->treeRoot),
            (new \ReflectionClass(SubtitleFixStep::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(\App\Web\Services\SubtitleManager\SubtitleEditStep::class))->newInstanceWithoutConstructor(),
            $this->syncStep($this->externalOnlyPreviewReader($this->treeRoot . '/embedded-text'), $this->treeRoot, comparisons: $this->comparisons),
            (new \ReflectionClass(\App\Web\Services\SubtitleManager\SubtitleSpeechSyncStep::class))->newInstanceWithoutConstructor(),
            $this->convertStep($this->externalOnlyPreviewReader($this->treeRoot . '/embedded-text'), $this->treeRoot . '/embedded-text'),
            (new \ReflectionClass(SubtitleCoverStep::class))->newInstanceWithoutConstructor(),
            new SubtitleFileActionStep($this->subtitleStepOptions(), new ExtractedSubtitlePathPlanner(new LanguageUtils(), policy: \Tests\Support\Config\FixedLongNameConfig::policy(), resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class)), new LanguageUtils()),
            new SubtitleUploadStepPresenter($inventory, (new \ReflectionClass(UploadSubtitlesPreflight::class))->newInstanceWithoutConstructor(), new LanguageCatalog(new LanguageUtils()), new ResultHandler($this->logger)),
            new AskConnectionsOptionsResolver(
                new MediaManagerUpdateOptionsResolver(self::createStub(MediaManagerPathContexts::class), self::createStub(TitlePathResolver::class), new MediaManagerFileRenamers([])),
                $mediaServers,
            ),
            $config,
            $renderer ?? new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new ResultHandler($this->logger),
            $this->logger,
            $mixed ?? new MixedEditSelectionResolver(self::createStub(MediaFileScopeRepository::class), self::createStub(TitlePathResolver::class)),
            new StagedOutputNote($config, new TaskRegistry()),
            $strip ?? self::createStub(\App\Web\Services\NewSubtitleStrip::class),
            $this->labelCues($this->externalOnlyPreviewReader($this->treeRoot . '/embedded-text'), $this->treeRoot),
            self::createStub(\App\Tasks\Execution\EditorAdjustment::class),
            new \App\Web\Services\SubtitleManager\SubtitleEditFit($this->stepTextReader($this->externalOnlyPreviewReader($this->treeRoot . '/embedded-text'), $this->treeRoot), new \App\Web\Services\SubtitleManager\SubtitleStepPresenter(new \App\Core\Utils\LanguageUtils(), new \App\Web\ValueCatalogs\LanguageCatalog(new \App\Core\Utils\LanguageUtils()))),
            (new \ReflectionClass(\App\Web\Services\SubtitleManager\SubtitleSpellingStep::class))->newInstanceWithoutConstructor(),
        );
    }

    /** The key of S01E01's `.en.srt`, as the inventory spells it. */
    private function externalKey(): string
    {
        $inventory = $this->inventoryService()->forVideos([$this->episodes[1]]);
        self::assertTrue($inventory->isSuccess(), $inventory->getMessage());

        return $inventory->getValue()->videos[0]->sources[0]->key();
    }

    /** @param array<string, mixed> $body */
    private function step(string $action, array $body): Response
    {
        return $this->controller()->step(new Request('POST', '/partials/subtitles/step/' . $action, [], [], $body, ['action' => $action]));
    }

    /** Mixed selections keep the resolved file ids in the modal's scope. */
    public function testMixedSelectionResolvesTheFolderBeforeRendering(): void
    {
        $files = self::createStub(MediaFileScopeRepository::class);
        $id = $this->episodes[1];
        $files->method('streamLiveFilesByFolderPaths')->willReturnCallback(static function (array $paths, callable $visit) use ($id): bool {
            $visit($id, '/media/Harbor Lights/Season 01/episode.mkv');
            return true;
        });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);
        $response = $this->controller(mixed: new MixedEditSelectionResolver($files, $titles))->dialog(new Request('GET', '/partials/subtitles', ['folder_paths' => [$this->season]]));

        self::assertSame(
            [200, ['Content-Type' => 'text/html; charset=UTF-8'], true],
            [$response->getStatusCode(), $response->getHeaders(), str_contains($response->getBody(), 'data-scope="file_ids%5B0%5D=' . $id . '"')],
        );
    }

    /** A subtitle file of a mixed selection is opened, as one chosen alone is. */
    public function testMixedSelectionOpensOnItsSubtitleFile(): void
    {
        $path = $this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt';
        $subtitle = $this->seedFile($this->libraryDatabase($this->treeRoot . '/db')->getDb(), $path);
        $files = self::createStub(MediaFileScopeRepository::class);
        $files->method('streamLiveFilesByIds')->willReturnCallback(static function (array $ids, callable $visit) use ($subtitle, $path): bool {
            $visit($subtitle, $path);
            return true;
        });
        $id = $this->episodes[1];
        $files->method('streamLiveFilesByFolderPaths')->willReturnCallback(static function (array $paths, callable $visit) use ($id): bool {
            $visit($id, '/media/Harbor Lights/Season 01/episode.mkv');
            return true;
        });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('isTitleOrBelowPath')->willReturn(true);

        $html = $this->controller(mixed: new MixedEditSelectionResolver($files, $titles))
            ->dialog(new Request('GET', '/partials/subtitles', ['folder_paths' => [$this->season], 'file_ids' => [(string) $subtitle]]))->getBody();

        self::assertStringContainsString('data-opened="' . $id . '-', $html);
        self::assertStringContainsString('data-scope="file_ids%5B0%5D=' . $id . '"', $html);
    }

    /** A mixed selection outside a title folder returns the resolver's reason. */
    public function testMixedSelectionOutsideATitleFolderHasACompleteError(): void
    {
        $response = $this->controller()->dialog(new Request('GET', '/partials/subtitles', ['folder_paths' => [$this->treeRoot]]));

        self::assertSame(
            [200, ['Content-Type' => 'text/html; charset=UTF-8'],
                '<div class="inline-status inline-status--error" role="alert"><i class="fa-solid fa-circle-exclamation inline-status__icon" aria-hidden="true"></i><span class="inline-status__text">Edit Subtitles is only available for title folders or folders within them.</span></div>'],
            [$response->getStatusCode(), $response->getHeaders(), $response->getBody()],
        );
    }

    /** Refreshing a folder outside the title scope returns an alert. */
    public function testTreeFailureHasACompleteHtmlResponse(): void
    {
        $response = $this->controller(false)->tree(new Request('GET', '/partials/subtitles/tree', ['folder_path' => $this->treeRoot]));

        self::assertSame(
            [400, ['Content-Type' => 'text/html; charset=UTF-8'],
                '<p class="callout callout--danger callout--sm sm-note" role="alert">Edit Subtitles opens on a title folder or a folder inside one.</p>'],
            [$response->getStatusCode(), $response->getHeaders(), $response->getBody()],
        );
    }

    /** @return array<string, array{int, int}> */
    public static function unavailableVideos(): array
    {
        return ['invalid id' => [0, 400], 'missing video' => [987654, 404], 'deleted video' => [-1, 404]];
    }

    /** Missing and deleted video rows return an empty HTML response. */
    #[DataProvider('unavailableVideos')]
    public function testUnavailableVideoRowsReturnEmptyHtml(int $id, int $status): void
    {
        if ($id === -1) {
            $this->openLibraryDatabase()->getDb()->exec("UPDATE media_files SET deleted_at = '2026-01-01'");
            $id = $this->episodes[1];
        }
        $response = $this->controller()->video(new Request('GET', '/partials/subtitles/video', ['video_id' => $id]));

        self::assertSame(
            [$status, ['Content-Type' => 'text/html; charset=UTF-8'], ''],
            [$response->getStatusCode(), $response->getHeaders(), $response->getBody()],
        );
    }

    /** View writes pin both JSON outcomes and their content type. */
    public function testViewWritesReturnCompleteJsonResponses(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('upsertRaw')->willReturn(Result::successWithBool(true));
        $controller = $this->controller(settings: $settings);
        $saved = $controller->saveView(new Request('POST', '/view', [], [], ['field' => 'external', 'value' => '1']));
        $refused = $controller->saveView(new Request('POST', '/view', [], [], ['field' => 'theme', 'value' => 'dark']));

        self::assertSame(
            [200, ['Content-Type' => 'application/json; charset=UTF-8'], '{"ok":true}',
                400, ['Content-Type' => 'application/json; charset=UTF-8'], NameMark::fromStars('{"ok":false,"error":"*Edit Subtitles* remembers no field named theme."}')],
            [$saved->getStatusCode(), $saved->getHeaders(), $saved->getBody(), $refused->getStatusCode(), $refused->getHeaders(), $refused->getBody()],
        );
    }

    /** HTML actions return their renderer's bytes from the matching partial. */
    public function testHtmlActionsReturnTheMatchingPartialAndCompleteResponse(): void
    {
        $views = [];
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(static function (string $view) use (&$views): string {
            $views[] = $view;
            return '<article>rendered</article>';
        });
        $controller = $this->controller(renderer: $renderer);
        $responses = [
            $controller->dialog(new Request('GET', '/dialog', ['file_ids' => [$this->episodes[1]]])),
            $controller->tree(new Request('GET', '/tree', ['file_ids' => [$this->episodes[1]]])),
            $controller->video(new Request('GET', '/video', ['video_id' => $this->episodes[1]])),
            $controller->step(new Request('POST', '/step', [], [], ['sources' => [['key' => $this->externalKey()]]], ['action' => 'name'])),
        ];
        $expected = [200, ['Content-Type' => 'text/html; charset=UTF-8'], '<article>rendered</article>'];

        self::assertSame([[$expected, $expected, $expected, $expected], [
            'partials/subtitle-manager.php', 'partials/subtitle-manager-tree.php', 'partials/_subtitle-manager-video.php', 'partials/subtitle-step.php',
        ]], [array_map(static fn(Response $response): array => [$response->getStatusCode(), $response->getHeaders(), $response->getBody()], $responses), $views]);
    }
}
