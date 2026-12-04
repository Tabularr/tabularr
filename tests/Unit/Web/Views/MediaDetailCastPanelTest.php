<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Tmdb\TmdbModule;
use App\Web\Presenters\MediaDetailCastPanel;
use App\Web\Repositories\TitleCast;
use App\Web\Repositories\TitleCastMember;
use PHPUnit\Framework\TestCase;

/** The cast partial escapes names and characters and links actors through temporary filters. */
final class MediaDetailCastPanelTest extends TestCase
{
    public function testNamesLinkToAnExactActorFilterAndPhotosHaveAnInitialsFallback(): void
    {
        $name = 'Zoë <Lead> & "Actor"';
        $html = $this->render(new TitleCast([
            new TitleCastMember(7, $name, '<Hero>', true),
            new TitleCastMember(8, 'Ada Lovelace', '', false),
        ], 5));

        self::assertStringContainsString('>Cast</span>', $html);
        self::assertStringContainsString('>5 actors</span>', $html);
        self::assertStringContainsString('>3 more stored</div>', $html);
        self::assertStringContainsString('Zoë &lt;Lead&gt; &amp; &quot;Actor&quot;', $html);
        self::assertStringContainsString('&lt;Hero&gt;', $html);
        self::assertStringNotContainsString('<Hero>', $html);
        self::assertStringContainsString('src="/people/7/photo" loading="lazy" alt=""', $html);
        self::assertStringContainsString('data-action-error="detail-panel.cast-photo-fallback"', $html);
        self::assertStringNotContainsString('/people/8/photo', $html);
        self::assertStringContainsString('>AL</span>', $html);
        self::assertStringContainsString('<div class="chip-tooltip-title-row">', $html);
        self::assertSame(1, substr_count($html, 'class="detail-cast-character"'), 'an actor with no character draws no character line');

        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $link = $dom->getElementsByTagName('a')->item(0);
        self::assertInstanceOf(\DOMElement::class, $link);
        parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
        self::assertSame('__none__', $query['filter_preset_id']);
        self::assertSame('__all__', $query['library_ids']);
        self::assertIsString($query['temp_filters']);
        self::assertSame([[
            'source' => 'title', 'field' => 'actors', 'operator' => 'eq', 'values' => [$name],
            'connector' => 'and', 'enabled' => true,
        ]], json_decode($query['temp_filters'], true));
    }

    /** A photo only a metadata provider has comes from the provider's route, with no credit of its own. */
    public function testAProvidersPhotoTakesItsRouteWithNoCredit(): void
    {
        $html = $this->render(new TitleCast([
            new TitleCastMember(7, 'Plex Actor', '', true),
            new TitleCastMember(8, 'Provider Actor', '', true, TmdbModule::TYPE),
            new TitleCastMember(9, 'Second Provider Actor', '', true, TmdbModule::TYPE),
        ], 3));

        self::assertStringContainsString('src="/people/7/photo" loading', $html);
        self::assertStringContainsString('src="/people/8/photo?source=provider" loading', $html);
        self::assertStringNotContainsString('provider-credit', $html);
    }

    /**
     * A photo's address names the photo's version, so a browser keeps it for a day and asks again
     * once the photo comes from another address.
     */
    public function testAPhotosAddressNamesItsVersion(): void
    {
        $html = $this->render(new TitleCast([
            new TitleCastMember(7, 'Plex Actor', '', true, '', '0123456789abcdef'),
            new TitleCastMember(8, 'Provider Actor', '', true, TmdbModule::TYPE, 'fedcba9876543210'),
        ], 2));

        self::assertStringContainsString('src="/people/7/photo?v=0123456789abcdef" loading', $html);
        self::assertStringContainsString('src="/people/8/photo?source=provider&amp;v=fedcba9876543210" loading', $html);
    }

    public function testEmptyCastAndFullyShownCastHaveNoRemainder(): void
    {
        self::assertStringContainsString('No cast stored.', $this->render(new TitleCast([], 0)));
        $html = $this->render(new TitleCast([new TitleCastMember(1, 'Cher', 'Self', false)], 1));
        self::assertStringContainsString('>1 actor</span>', $html);
        self::assertStringNotContainsString('more stored', $html);
    }

    public function testInitialsSupportUnicodeWhitespaceAndSingleNames(): void
    {
        self::assertSame('ÉZ', MediaDetailCastPanel::initials('  Élodie   van Zandt  '));
        self::assertSame('C', MediaDetailCastPanel::initials('Cher'));
        self::assertSame('?', MediaDetailCastPanel::initials(' '));
    }

    private function render(TitleCast $cast): string
    {
        ob_start();
        require __DIR__ . '/../../../../src/Web/Views/partials/media-detail-cast-panel.php';
        return (string) ob_get_clean();
    }
}
