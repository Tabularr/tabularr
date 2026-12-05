<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\SiteIdLink;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * An ID that Metadata Matches shows with its site: only the site's name opens the site, so a
 * person can select and copy the ID itself, and the link still tells a screen reader which page it
 * opens.
 *
 * Mirrors: src/Web/Presenters/SiteIdLink.php
 */
final class SiteIdLinkTest extends TestCase
{
    public function testOnlyTheSiteNameIsTheLinkAndTheIdIsPlainText(): void
    {
        self::assertSame(
            '<a class="pm-link" href="https://www.themoviedb.org/tv/120165" target="_blank" rel="noreferrer noopener" aria-label="Open TMDB 120165" data-tooltip="Opens TMDB 120165 in a new tab">TMDB</a> 120165',
            SiteIdLink::html('TMDB', '120165', 'https://www.themoviedb.org/tv/120165'),
        );
    }

    /** Where the site has no page for the ID, the line stays as it was, the site and the ID in text. */
    public function testAnIdWithNoPageIsTextAlone(): void
    {
        self::assertSame('IMDb tt0113277', SiteIdLink::html('IMDb', 'tt0113277', ''));
    }

    /**
     * Every ID Metadata Matches lists carries the copy slot after it, whose button copies the ID
     * alone, in a slot that keeps the button's room so the pointer on that room shows it too.
     */
    public function testAnIdCarriesItsCopyButtonWhichCopiesTheIdAlone(): void
    {
        $html = SiteIdLink::withCopy('TVDB', '475044', 'https://thetvdb.com/dereferrer/series/475044');

        self::assertStringStartsWith('<span class="copy-slot copy-slot--room"><span><a class="pm-link" href="https://thetvdb.com/dereferrer/series/475044"', $html);
        self::assertStringContainsString('</a> 475044</span><button type="button" class="copy-slot__button" data-action="clipboard.copy" data-copy-text="475044" data-tooltip="Copy the TVDB ID" aria-label="Copy the TVDB ID">', $html);
        self::assertStringNotContainsString('No longer exists', $html);
    }

    /** An ID its own provider answered it no longer holds says so right after the ID, with a hover that says why. */
    public function testAnIdThatNoLongerExistsSaysSo(): void
    {
        $html = SiteIdLink::withCopy('TMDB', '139579', 'https://www.themoviedb.org/movie/139579', gone: true);

        self::assertStringContainsString('</a> 139579 <span class="pm-id-gone" data-tooltip="TMDB deleted this record or merged it into the record of another title">No longer exists</span></span><button type="button" class="copy-slot__button"', $html);
    }

    public function testTheTextIsEscaped(): void
    {
        self::assertSame(
            '<a class="pm-link" href="https://example.test/?a=1&amp;b=2" target="_blank" rel="noreferrer noopener" aria-label="Open A&amp;B &lt;7&gt;" data-tooltip="Opens A&amp;B &lt;7&gt; in a new tab">A&amp;B</a> &lt;7&gt;',
            SiteIdLink::html('A&B', '<7>', 'https://example.test/?a=1&b=2'),
        );
    }

    /** The IDs on Other Sites row of a title's Details, of a possible match, and of the comparison. */
    public function testTheIdsOnOtherSitesRowLinksOnlyEachSiteName(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/provider-match-id-lines.php', [
            'idLinks' => [
                ['label' => 'TVDB', 'id' => '73244', 'url' => 'https://thetvdb.com/dereferrer/series/73244'],
                ['label' => 'IMDb', 'id' => 'tt0386676', 'url' => ''],
            ],
            'idText' => '',
        ]);

        self::assertStringContainsString('<span class="pm-id-line"><span class="copy-slot copy-slot--room copy-slot--line"><span><a class="pm-link" href="https://thetvdb.com/dereferrer/series/73244" target="_blank" rel="noreferrer noopener" aria-label="Open TVDB 73244" data-tooltip="Opens TVDB 73244 in a new tab">TVDB</a> 73244</span><button', $html);
        self::assertStringContainsString('<span class="pm-id-line"><span class="copy-slot copy-slot--room copy-slot--line"><span>IMDb tt0386676</span><button', $html);
    }

    /**
     * Where a column's heading names the site, the ID stands alone as text and a small button
     * after it opens the page, and an ID with no page has no button.
     */
    public function testAnIdUnderItsSitesHeadingIsTextWithAButtonAfterIt(): void
    {
        $html = SiteIdLink::idThenButton('TVDB', '475054', 'https://thetvdb.com/dereferrer/series/475054');

        self::assertStringStartsWith('475054 <a class="btn btn--xs btn--quiet btn--icon pm-links-open" href="https://thetvdb.com/dereferrer/series/475054" target="_blank" rel="noreferrer noopener" aria-label="Open TVDB 475054" data-tooltip="Opens TVDB 475054 in a new tab">', $html);
        self::assertStringEndsWith('</i></a>', $html, 'The button holds only its icon.');
        self::assertSame('&lt;7&gt;', SiteIdLink::idThenButton('TMDB', '<7>', ''));
        self::assertStringStartsWith('&lt;7&gt; <a ', SiteIdLink::idThenButton('A&B', '<7>', 'https://example.test/?a=1&b=2'));
        self::assertStringContainsString('aria-label="Open A&amp;B &lt;7&gt;"', SiteIdLink::idThenButton('A&B', '<7>', 'https://example.test/?a=1&b=2'));
    }

    /**
     * Where a row shows only the site's name, as Different Seasons and Episode Matching do, the
     * link still names the ID to a screen reader and in its tooltip, as the other views' links do.
     */
    public function testASiteNameAloneStillNamesItsIdToAScreenReader(): void
    {
        self::assertSame(
            '<a class="pm-link" href="https://www.themoviedb.org/tv/64441" target="_blank" rel="noreferrer noopener" aria-label="Open TMDB 64441" data-tooltip="Opens TMDB 64441 in a new tab">TMDB</a>',
            SiteIdLink::siteOnly('TMDB', '64441', 'https://www.themoviedb.org/tv/64441'),
        );
        self::assertSame('', SiteIdLink::siteOnly('TVDB', '312964', ''), 'A site with no page for the ID shows no link.');
        self::assertStringContainsString('aria-label="Open A&amp;B &lt;7&gt;"', SiteIdLink::siteOnly('A&B', '<7>', 'https://example.test/?a=1&b=2'));
    }
}
