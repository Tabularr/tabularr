<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api;

use App\Config\Model\MediaKind;
use App\Core\Utils\LanguageUtils;
use App\Web\Api\BazarrWebhookCall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Bazarr\BazarrWebhookStandIn;

final class BazarrWebhookCallTest extends TestCase
{
    private const string HOOK = 'http://tabularr:7676/hooks/triggers/0123456789abcdef0123456789abcdef/bazarr';

    private const string SUBTITLE = '/tv/Show Name (2024)/Season 01/Show Name - S01E02 - Café & Co. [WEBDL-1080p].en.srt';
    private const string VIDEO = '/tv/Show Name (2024)/Season 01/Show Name - S01E02 - Café & Co. [WEBDL-1080p].mkv';

    private static function standIn(): BazarrWebhookStandIn
    {
        return new BazarrWebhookStandIn(self::HOOK, 'token', 'tbr_secret');
    }

    /** The URL is the one Bazarr 1.6.2's `urlencode()` builds, slashes and spaces escaped as Python escapes them. */
    public function testTheStandInBuildsBazarrsOwnUrl(): void
    {
        self::assertSame(
            self::HOOK . '?path=%2Ftv%2FShow&action_type=add&language=English&media_type=series'
                . '&subtitle_path=%2Ftv%2FShow%2FA+B%2B.en.srt&media_path=%2Ftv%2FShow%2FA+B%2B.mkv',
            self::standIn()->url(BazarrWebhookStandIn::V1_6_2, '/tv/Show/A B+.en.srt', '/tv/Show/A B+.mkv', 'English', 'series', 'add'),
        );
        self::assertSame(
            self::HOOK . '?path=%2Ftv%2FShow',
            self::standIn()->url(BazarrWebhookStandIn::V1_5_6, '/tv/Show/A B+.en.srt', '/tv/Show/A B+.mkv', 'English', 'series', 'add'),
        );
    }

    public function testADownloadFrom162NamesTheSubtitleAndItsVideo(): void
    {
        $call = BazarrWebhookCall::fromRequest(self::standIn()->download(BazarrWebhookStandIn::V1_6_2, self::SUBTITLE, self::VIDEO, 'English'));

        self::assertSame('/tv/Show Name (2024)/Season 01', $call->folder);
        self::assertSame(self::SUBTITLE, $call->subtitlePath);
        self::assertSame(self::VIDEO, $call->mediaPath);
        self::assertSame(BazarrWebhookCall::ADD, $call->action);
        self::assertSame(MediaKind::Series, $call->kind);
        self::assertTrue($call->namesAnAddedSubtitle());
        self::assertFalse($call->isDeletion());
        self::assertFalse($call->isTest());
        self::assertSame('English', $call->languageName(new LanguageUtils()));
    }

    public function testAMovieDownloadSaysItIsAMovie(): void
    {
        $call = BazarrWebhookCall::fromRequest(self::standIn()->download(BazarrWebhookStandIn::V1_6_2, '/movies/Film (1999)/Film.de.srt', '/movies/Film (1999)/Film.mkv', 'German', movie: true));

        self::assertSame(MediaKind::Movie, $call->kind);
        self::assertSame('German', $call->languageName(new LanguageUtils()));
    }

    /** 1.6.2 reports an extracted track with `episode` and a code, where a download says `series` and a name. */
    public function testAnExtractionFrom162ReadsAsAnAddition(): void
    {
        $call = BazarrWebhookCall::fromRequest(self::standIn()->extraction(self::SUBTITLE, self::VIDEO, 'en:forced'));

        self::assertTrue($call->namesAnAddedSubtitle());
        self::assertSame(MediaKind::Series, $call->kind);
        self::assertSame('English', $call->languageName(new LanguageUtils()));
    }

    public function testADeletionFrom162IsADeletionAndNoAddition(): void
    {
        $call = BazarrWebhookCall::fromRequest(self::standIn()->deletion(BazarrWebhookStandIn::V1_6_2, self::SUBTITLE, self::VIDEO, 'en:hi'));

        self::assertTrue($call->isDeletion());
        self::assertFalse($call->namesAnAddedSubtitle());
        self::assertSame('English', $call->languageName(new LanguageUtils()));
    }

    /** @return iterable<string, array{string}> */
    public static function folderOnlyReleases(): iterable
    {
        foreach (BazarrWebhookStandIn::FOLDER_ONLY as $version) {
            yield $version => [$version];
        }
    }

    /** Before 1.6.2 a download and a deletion are the same call, which names the folder and no subtitle. */
    #[DataProvider('folderOnlyReleases')]
    public function testAnOlderReleaseNamesOnlyTheFolder(string $version): void
    {
        foreach ([
            self::standIn()->download($version, self::SUBTITLE, self::VIDEO, 'English'),
            self::standIn()->deletion($version, self::SUBTITLE, self::VIDEO, 'en'),
        ] as $request) {
            $call = BazarrWebhookCall::fromRequest($request);

            self::assertSame('/tv/Show Name (2024)/Season 01', $call->folder);
            self::assertSame('', $call->action);
            self::assertSame('', $call->subtitlePath);
            self::assertNull($call->kind);
            self::assertFalse($call->namesAnAddedSubtitle());
            self::assertFalse($call->isDeletion());
            self::assertSame('', $call->languageName(new LanguageUtils()));
        }
    }

    public function testACallWithNoFolderIsTheConnectionTest(): void
    {
        self::assertTrue(BazarrWebhookCall::fromRequest(new \App\Web\Http\Request('GET', '/hooks/triggers/x'))->isTest());
    }

    /**
     * Every odd character a file name can hold reaches the call whole, through Python's
     * escaping and PHP's reading of the query.
     *
     * @return iterable<string, array{string}>
     */
    public static function oddNames(): iterable
    {
        yield 'plus and ampersand' => ['/tv/A+B & C/S01E01 + extra.en.srt'];
        yield 'percent and hash' => ['/tv/100% Real #1/S01E01.en.srt'];
        yield 'equals and question mark' => ['/tv/Who=What?/S01E01.en.srt'];
        yield 'quotes and brackets' => ["/tv/It's \"Here\" [x] {y}/S01E01.en.srt"];
        yield 'non-Latin letters' => ['/tv/進撃の巨人/S01E01.ja.srt'];
        yield 'a trailing space in a folder' => ['/tv/Show /S01E01.en.srt'];
        yield 'a semicolon' => ['/tv/A;B/S01E01.en.srt'];
    }

    #[DataProvider('oddNames')]
    public function testOddCharactersSurviveTheTrip(string $subtitle): void
    {
        $video = preg_replace('/\.[a-z]{2}\.srt$/', '.mkv', $subtitle) ?? $subtitle;
        $call = BazarrWebhookCall::fromRequest(self::standIn()->download(BazarrWebhookStandIn::V1_6_2, $subtitle, $video, 'English'));

        self::assertSame($subtitle, $call->subtitlePath);
        self::assertSame($video, $call->mediaPath);
        self::assertSame(substr($video, 0, (int) strrpos($video, '/')), $call->folder);
    }

    /** @return iterable<string, array{string, string}> */
    public static function languages(): iterable
    {
        yield 'a name from a download' => ['English', 'English'];
        yield 'a two-letter code' => ['fr', 'French'];
        yield 'a code with hearing impaired' => ['es:hi', 'Spanish'];
        yield 'a regional code' => ['pt-BR', 'Portuguese (Brazil)'];
        yield 'a name Tabularr does not know stays' => ['Klingon', 'Klingon'];
        yield 'a short name stays a name' => ['Ewe', 'Ewe'];
        yield 'a code Tabularr does not know is dropped' => ['qq', ''];
        yield 'nothing' => ['', ''];
        yield 'a control character' => ["En\nglish", ''];
        yield 'far too long' => [str_repeat('x', 49), ''];
    }

    #[DataProvider('languages')]
    public function testTheLanguageReadsAsAName(string $sent, string $name): void
    {
        $call = new BazarrWebhookCall('/tv', 'add', $sent, MediaKind::Series, '/tv/a.srt', '/tv/a.mkv');

        self::assertSame($name, $call->languageName(new LanguageUtils()));
    }

    /** A later release may send another action, which is neither an addition nor a deletion. */
    public function testAnUnknownActionIsNeitherAdditionNorDeletion(): void
    {
        $call = new BazarrWebhookCall('/tv', 'sync', 'English', MediaKind::Series, '/tv/a.srt', '/tv/a.mkv');

        self::assertFalse($call->namesAnAddedSubtitle());
        self::assertFalse($call->isDeletion());
    }
}
