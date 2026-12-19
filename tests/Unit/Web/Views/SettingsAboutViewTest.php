<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\AppVersion;
use App\Core\Utils\NameMark;
use App\Web\About\ProjectCredits;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Guards Settings → About: every credit is a row with its linked name, its role and its
 * license, in the catalog's order, and the Licenses section opens the notices file.
 */
final class SettingsAboutViewTest extends TestCase
{
    /** The SHA-256 of TMDB's square logo for a light ground, from TMDB's Logos & Attribution page. */
    private const string TMDB_SQUARE_SHA256 = 'b5320316eedae63e51eaaf5090640645f864de1bf1e53ff7ae41d673ba2d4155';
    private const string TMDB_ROW = '(//section[@id="data"]//div[@class="settings-row"])[1]';
    private const string TVDB_ROW = '(//section[@id="data"]//div[@class="settings-row"])[2]';
    private const string TMDB_NOTICE = 'This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.';

    public function testEveryThankYouCreditIsARowWithItsLinkRoleAndLicense(): void
    {
        $xpath = $this->xpath($this->render());

        foreach (['thanks' => ProjectCredits::thanks(), 'inspired' => ProjectCredits::inspiredBy()] as $section => $credits) {
            self::assertSame(count($credits), $this->queryCount($xpath, '//section[@id="' . $section . '"]//div[@class="settings-row"]'), "The $section section has a row per credit.");
            foreach ($credits as $i => $credit) {
                $row = '(//section[@id="' . $section . '"]//div[@class="settings-row"])[' . ($i + 1) . ']';
                self::assertSame($credit->name, $this->text($xpath, $row . '//strong/a[@href="' . $credit->url . '"]'));
                self::assertSame('_blank', $this->text($xpath, $row . '//strong/a/@target'));
                self::assertSame(NameMark::plain($credit->role), $this->text($xpath, $row . '//span[@class="settings-row-desc"]'));
                self::assertSame(
                    array_values(array_map(static fn(array $part): string => $part[0], array_filter(NameMark::parts($credit->role), static fn(array $part): bool => $part[1]))),
                    $this->texts($xpath, $row . '//span[@class="settings-row-desc"]/span[@class="option-name"]'),
                    'A name the role marks is drawn as a name.',
                );
                self::assertSame($credit->license, $this->text($xpath, $row . '//div[@class="settings-row-value"]'));
            }
        }
    }

    public function testTheLicensesSectionNamesTheAgplAndOpensTheNoticesFile(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame('GNU AGPL 3.0', $this->text($xpath, '//section[@id="licenses"]//a[@href="' . AppVersion::LICENSE_URL . '"]'));
        self::assertSame(ProjectCredits::NOTICES_FILE, $this->text($xpath, '//section[@id="licenses"]//a[@href="' . ProjectCredits::NOTICES_URL . '"]'));
        self::assertStringContainsString(AppVersion::COPYRIGHT_YEARS . ' ' . AppVersion::AUTHOR, $this->text($xpath, '//section[@id="licenses"]'));
    }

    /**
     * Each metadata source is a row of its own that starts at the left as the page's other rows
     * do: its name, its notice under it, and its mark beside it. No Credits label leads them.
     */
    public function testEachMetadataSourceIsARowOfItsOwn(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(2, $this->queryCount($xpath, '//section[@id="data"]//div[@class="settings-row"]'));
        self::assertSame('TMDB', $this->text($xpath, self::TMDB_ROW . '/div[@class="settings-row-key"]/strong'));
        self::assertSame('TheTVDB', $this->text($xpath, self::TVDB_ROW . '/div[@class="settings-row-key"]/strong'));
        self::assertSame(0, $this->queryCount($xpath, '//section[@id="data"]//dl'));
        self::assertStringNotContainsString('Credits', $this->text($xpath, '//section[@id="data"]'));
    }

    /**
     * TMDB's API Terms of Use require its logo and its notice, so a credit that goes missing or
     * a logo that drifts is a breach nothing else reports. The logo is TMDB's square mark, as
     * TheTVDB's row carries TheTVDB's.
     */
    public function testTmdbIsCreditedWithItsNoticeAndItsSquareLogo(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(self::TMDB_NOTICE, $this->text($xpath, self::TMDB_ROW . '//span[@class="settings-row-desc"]'));
        $mark = self::TMDB_ROW . '/div[@class="settings-row-value"]/span[1]';
        self::assertSame('tmdb', $this->text($xpath, $mark . '/@data-logo'));
        self::assertSame('TMDB', $this->text($xpath, $mark . '/@aria-label'));

        $file = dirname(__DIR__, 4) . '/web/assets/img/logos/tmdb.svg';
        self::assertSame(self::TMDB_SQUARE_SHA256, hash_file('sha256', $file), 'The TMDB logo differs from TMDB\'s square logo, and its terms forbid a modified logo.');
    }

    /** TMDB's notice links to its site, as TheTVDB's credit does, and keeps its wording. */
    public function testTmdbIsCreditedWithALinkToItsSite(): void
    {
        $xpath = $this->xpath($this->render());
        $link = self::TMDB_ROW . '//span[@class="settings-row-desc"]/a[@href="https://www.themoviedb.org"]';

        self::assertSame('TMDB', $this->text($xpath, $link));
        self::assertSame('_blank', $this->text($xpath, $link . '/@target'));
    }

    /** TheTVDB requires a direct link to TheTVDB.com wherever its data reaches users. */
    public function testTheTvdbIsCreditedWithALinkToItsSite(): void
    {
        $xpath = $this->xpath($this->render());
        $notice = self::TVDB_ROW . '//span[@class="settings-row-desc"]';

        self::assertSame('TheTVDB', $this->text($xpath, $notice . '/a[@href="https://thetvdb.com"]'));
        self::assertSame('Metadata provided by TheTVDB.', $this->text($xpath, $notice));
    }

    /** TheTVDB's row carries its mark, named for a screen reader, as TMDB's carries its own. */
    public function testTheTvdbCreditCarriesItsMark(): void
    {
        $xpath = $this->xpath($this->render());
        $mark = self::TVDB_ROW . '/div[@class="settings-row-value"]/span[1]';

        self::assertSame('tvdb', $this->text($xpath, $mark . '/@data-logo'));
        self::assertSame('TheTVDB', $this->text($xpath, $mark . '/@aria-label'));
    }

    public function testThePageIsOnTheShellWithARailAndNoForm(): void
    {
        $html = $this->render();
        $xpath = $this->xpath($html);

        self::assertStringContainsString('class="settings-page"', $html);
        self::assertSame('About', $this->text($xpath, '//header[contains(@class, "settings-action-bar")]//h1'));
        self::assertSame(0, $this->queryCount($xpath, '//form'));
        self::assertSame(4, $this->queryCount($xpath, '//section[contains(@class, "settings-section")]'));
    }

    private function render(): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('pages/settings/about.php', []);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function queryCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    /** @return list<string> The text of each node the expression finds. */
    private function texts(DOMXPath $xpath, string $expression): array
    {
        $texts = [];
        foreach ($xpath->query($expression) ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $texts[] = trim($node->textContent);
            }
        }

        return $texts;
    }

    private function text(DOMXPath $xpath, string $expression): string
    {
        $value = $xpath->evaluate('string(' . $expression . ')');
        self::assertIsString($value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }
}
