<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Unmanicured;

use App\Config\SettingsRegistry;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;
use UnmanicuredFamily;
use UnmanicuredFixtures;

require_once __DIR__ . '/../../../Support/Unmanicured/unmanicured-fixtures.php';

/**
 * What the Scanning page's suggested exclusion list actually removes, measured over the
 * fixture catalog of `tests/Support/Unmanicured/unmanicured-fixtures.php`.
 *
 * A count written in a document is a claim nobody re-reads. This asks the real policy the
 * real values build, so the claim fails here when either moves.
 *
 * The values are read off the rendered page rather than restated here, because what matters is
 * what a person is offered and can click. Restating them would leave the suggestion free to
 * change while this kept measuring what it used to be, which is how a pinned number goes
 * quietly wrong, and reading the rendered attribute also proves the field carries the value to
 * the browser at all.
 *
 * The lab measures the same thing end to end, by writing the values into the
 * fields and rescanning. This measures the policy those fields build, on any machine, in
 * milliseconds.
 */
final class SuggestedExclusionsTest extends TestCase
{
    /** The library root the fixture tree is generated under, which only has to be absolute. */
    private const string LIBRARY_ROOT = '/media/unmanicured';

    protected function setUp(): void
    {
        $_SESSION['_csrf_token'] = 'suggested-exclusions-test-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    public function testTheRenderedPageOffersTheExclusionSuggestionAndItsButton(): void
    {
        self::assertSame('nfo, txt, db, @text, @image', $this->suggestedFor('exclude-ignore-extensions'));
        self::assertSame("*/Sample/*\n*/Samples/*", $this->suggestedFor('exclude-ignore-patterns'));

        $xpath = $this->scanningPage();
        self::assertSame(1, $this->countIn(
            $xpath,
            '//section[@id="indexing"]//button[@data-apply-suggestions]',
        ));

        // Both fields sit in the same section as the button, because the section is the
        // scope the button fills.
        self::assertSame(2, $this->countIn(
            $xpath,
            '//section[@id="indexing"][.//button[@data-apply-suggestions]]//*[@data-suggested-value]',
        ));
    }

    /**
     * F9 is the junk family, and the extension half of the suggestion is what the lab counted.
     */
    public function testTheSuggestionRemovesSevenOfTheJunkFamilysFiles(): void
    {
        $ignored = $this->ignoredPathsIn('F9');

        self::assertSame([
            '56 Days (2026) {tvdb-443312}/@eaDir/SYNO_thumb.jpg',
            '56 Days (2026) {tvdb-443312}/Proof/proof.jpg',
            '56 Days (2026) {tvdb-443312}/RARBG.txt',
            '56 Days (2026) {tvdb-443312}/Thumbs.db',
            '56 Days (2026) {tvdb-443312}/desktop.ini',
            '56 Days (2026) {tvdb-443312}/folder.jpg',
            '56 Days (2026) {tvdb-443312}/poster.jpg',
        ], $ignored);
    }

    /**
     * The four no group reaches, plus the subtitles, which are not junk and have
     * to survive a list aimed at junk.
     */
    public function testTheSuggestionLeavesTheDownloadLeftoversAndEverySubtitle(): void
    {
        $ignored = $this->ignoredPathsIn('F9');

        foreach ([
            '56 Days (2026) {tvdb-443312}/RARBG_DO_NOT_MIRROR.exe',
            '56 Days (2026) {tvdb-443312}/Season 01/56 Days (2026) - S01E11 - Episode Eleven.mkv.part',
            '56 Days (2026) {tvdb-443312}/Season 01/56 Days (2026) - S01E12 - Episode Twelve.mkv.!qB',
            '56 Days (2026) {tvdb-443312}/Season 01/56 Days (2026) - S01E13 - Episode Thirteen.mkv.crdownload',
            '56 Days (2026) {tvdb-443312}/Season 01/Subs/2_English.srt',
            '56 Days (2026) {tvdb-443312}/Season 01/56 Days (2026) - S01E04 - Episode Four [WEBDL-1080p][EAC3 5.1][h264]-GROUP.idx',
        ] as $survivor) {
            self::assertNotContains($survivor, $ignored, $survivor);
        }
    }

    /**
     * The folder half. F3 keeps its sample in a `Sample/` folder, which the pattern reaches, and F9
     * names its own `sample-…mkv` inside the season folder, which no folder rule reaches. That
     * difference is what the lab's junk row measures, and it is why this suggestion turns half of
     * that row rather than all of it.
     */
    public function testTheFolderRuleReachesASampleFolderAndNotASampleFilename(): void
    {
        self::assertContains(
            '56.Days.S01.1080p.WEB-DL.DDP5.1.H.264-GROUP/Sample/56.Days.S01E01.sample.mkv',
            $this->ignoredPathsIn('F3'),
        );
        self::assertNotContains(
            '56 Days (2026) {tvdb-443312}/Season 01/sample-56.days.s01e01.mkv',
            $this->ignoredPathsIn('F9'),
        );
    }

    /**
     * The control. Nothing the suggestion removes is a media file, in any family, except
     * inside a sample folder, which is the one place it is meant to reach one. A list that can
     * reach a video anywhere else is a list that loses a library.
     */
    public function testTheSuggestionReachesNoMediaFileOutsideASampleFolder(): void
    {
        $mediaExtensions = ['mkv', 'mp4', 'flac', 'mp3'];
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($this->ignoredPathsIn($family->key) as $path) {
                if (str_contains($path, '/Sample/')) {
                    continue;
                }
                $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                self::assertNotContains($extension, $mediaExtensions, $family->key . ' ' . $path);
            }
        }
    }

    /**
     * The paths of one family's files the suggestion would leave out, relative to the family
     * root and sorted, so an assertion reads as a set.
     *
     * @return list<string>
     */
    private function ignoredPathsIn(string $familyKey): array
    {
        $policy = $this->suggestedPolicy();
        $family = $this->family($familyKey);

        $ignored = [];
        foreach ($family->files as $file) {
            $path = self::LIBRARY_ROOT . '/' . $family->root . '/' . $file->path;
            if ($policy->isIgnored($path)) {
                $ignored[] = $file->path;
            }
        }
        sort($ignored);

        return $ignored;
    }

    /** The policy the two suggested values build, with each suggested group resolved. */
    private function suggestedPolicy(): ScanExclusionPolicy
    {
        return ScanExclusionPolicy::fromLists(
            ExtensionListParser::parse(
                $this->suggestedFor('exclude-ignore-extensions'),
                ExtensionGroupDefaults::BUILT_IN_GROUPS,
            ),
            ExtensionListParser::parsePatterns($this->suggestedFor('exclude-ignore-patterns')),
            [],
            [],
        );
    }

    /** The suggested value the rendered Scanning page publishes on one control. */
    private function suggestedFor(string $controlId): string
    {
        $nodes = $this->scanningPage()->query('//*[@id="' . $controlId . '"]/@data-suggested-value');
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, 'no suggested value rendered for ' . $controlId);

        return (string) $nodes->item(0)?->nodeValue;
    }

    private function scanningPage(): DOMXPath
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('pages/settings/scanning.php', [
            'values' => [],
            'defaults' => SettingsRegistry::SETTING_DEFAULTS,
            'showAdvancedSettings' => false,
        ]);

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function countIn(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    private function family(string $key): UnmanicuredFamily
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            if ($family->key === $key) {
                return $family;
            }
        }

        self::fail('no such fixture family: ' . $key);
    }
}
