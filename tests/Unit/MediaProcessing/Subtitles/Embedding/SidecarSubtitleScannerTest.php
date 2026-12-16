<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding;

use App\Core\Models\ResultSubtype;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Embedding\SidecarSubtitleScanner;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\WindowsReadDeny;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SidecarSubtitleScannerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('sidecar');
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->tmp) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($this->tmp . '/' . $entry);
            }
        }
    }

    private function touch(string $name): void
    {
        file_put_contents($this->tmp . '/' . $name, 'x');
    }

    public function testDiscoversStemSidecarsAndParsesTags(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.srt');
        $this->touch('Movie.en.srt');
        $this->touch('Movie.de.forced.srt');
        $this->touch('Movie.en.sdh.ass');
        $this->touch('Other.en.srt');   // different stem. Ignored
        $this->touch('Movie.nfo');       // wrong extension. Ignored

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt', 'ass', 'sup']);

        $byName = [];
        foreach ($found as $s) {
            $byName[basename($s['path'])] = $s;
        }

        self::assertCount(4, $found);
        self::assertArrayNotHasKey('Other.en.srt', $byName);
        self::assertArrayNotHasKey('Movie.nfo', $byName);

        self::assertSame('en', $byName['Movie.en.srt']['language']);
        self::assertSame('de', $byName['Movie.de.forced.srt']['language']);
        self::assertTrue($byName['Movie.de.forced.srt']['forced']);
        self::assertSame('en', $byName['Movie.en.sdh.ass']['language']);
        self::assertTrue($byName['Movie.en.sdh.ass']['hearing']);
        self::assertSame('ass', $byName['Movie.en.sdh.ass']['extension']);
        // plain Movie.srt has no tag. No language, no flags
        self::assertSame('', $byName['Movie.srt']['language']);
        self::assertFalse($byName['Movie.srt']['forced']);
    }

    /**
     * The stem matches byte for byte, as a rename reads it. `movie.en.srt` does not follow
     * `Movie.mkv` on a rename, so Embed Subtitles does not take it either.
     */
    public function testMatchesStemCaseSensitively(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('movie.en.srt');
        $this->touch('Movie.de.srt');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']);

        self::assertSame(['Movie.de.srt'], array_map(static fn(array $s): string => basename($s['path']), $found));
    }

    /**
     * A video path spelled in another case than the disk still finds its sidecars, and the
     * video's own file does not count as a rival that claims them.
     */
    public function testAVideoPathInAnotherCaseUsesTheFolderSpelling(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.en.srt');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/movie.mkv', ['srt']);

        self::assertCount(1, $found);
        self::assertSame('Movie.en.srt', basename($found[0]['path']));
        self::assertSame('en', $found[0]['language']);
    }

    /**
     * A subtitle that starts with the stem of another video in the folder belongs to that
     * video. Without the rule, embedding into `Movie.mkv` takes `Movie.Extended.en.srt` as
     * an untagged track and trashes the Extended cut's subtitle.
     */
    public function testASubtitleOfALongerRivalVideoIsNotASidecar(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.Extended.mkv');
        $this->touch('Movie.Extended.en.srt');
        $this->touch('Movie.en.srt');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']);
        $extended = $this->scanned($scanner, $this->tmp . '/Movie.Extended.mkv', ['srt']);

        self::assertSame(['Movie.en.srt'], array_map(static fn(array $s): string => basename($s['path']), $found));
        self::assertSame(['Movie.Extended.en.srt'], array_map(static fn(array $s): string => basename($s['path']), $extended));
        self::assertSame('en', $extended[0]['language']);
    }

    /** Every separator a rename accepts after the stem also marks a sidecar here, and the tag follows it. */
    public function testEverySidecarSeparatorIsAccepted(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie-de.srt');
        $this->touch('Movie_fr.srt');
        $this->touch('Movie es.srt');

        $scanner = new SidecarSubtitleScanner();
        $languages = [];
        foreach ($this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']) as $sidecar) {
            $languages[basename($sidecar['path'])] = $sidecar['language'];
        }
        ksort($languages);

        self::assertSame(['Movie es.srt' => 'es', 'Movie-de.srt' => 'de', 'Movie_fr.srt' => 'fr'], $languages);
    }

    /** Videos with equal stems leave an ambiguous subtitle beside both videos. */
    public function testEqualStemRivalVideosClaimNoSidecars(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.mp4');
        $this->touch('Movie.en.srt');

        $scanner = new SidecarSubtitleScanner();

        self::assertSame([], $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']));
        self::assertSame([], $this->scanned($scanner, $this->tmp . '/Movie.mp4', ['srt']));
    }

    public function testOrderSrtLast(): void
    {
        $scanner = new SidecarSubtitleScanner();
        $ordered = $scanner->orderSrtLast([
            ['path' => 'a.srt', 'extension' => 'srt', 'language' => 'en', 'forced' => false, 'hearing' => false],
            ['path' => 'b.ass', 'extension' => 'ass', 'language' => 'de', 'forced' => false, 'hearing' => false],
            ['path' => 'c.sup', 'extension' => 'sup', 'language' => 'fr', 'forced' => false, 'hearing' => false],
        ]);

        self::assertSame(['ass', 'sup', 'srt'], array_map(static fn(array $s): string => $s['extension'], $ordered));
    }

    public function testReturnsEmptyWhenNoSidecars(): void
    {
        $this->touch('Movie.mkv');
        $scanner = new SidecarSubtitleScanner();
        self::assertSame([], $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']));
    }

    /**
     * The extension is matched case-insensitively too, and the reported one is the lowered
     * form. `.SRT` next to a video is an ordinary sidecar, not a stranger. `UnwrapStrToLower`
     * on both the allowlist and the entry escaped because every fixture here was lower-case
     * on both sides, which is the one arrangement the mutant also gets right.
     */
    public function testMatchesAndReportsExtensionsCaseInsensitively(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.en.SRT');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['SrT']);

        self::assertCount(1, $found);
        self::assertSame('srt', $found[0]['extension']);
        self::assertSame($this->tmp . '/Movie.en.SRT', $found[0]['path']);
    }

    /** Surrounding whitespace in the caller's allowlist is trimmed, not taken literally. */
    public function testAllowedExtensionsAreTrimmed(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.srt');

        $scanner = new SidecarSubtitleScanner();

        self::assertCount(1, $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['  srt ']));
    }

    /** An allowlist of nothing but blanks matches nothing. It is not "no filter". */
    public function testAnAllowlistOfBlanksMatchesNothing(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.srt');

        $scanner = new SidecarSubtitleScanner();

        self::assertSame([], $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['', '   ']));
        self::assertSame([], $this->scanned($scanner, $this->tmp . '/Movie.mkv', []));
    }

    /**
     * The stem must be followed by a separator. `MovieTwo.srt` next to `Movie.mkv` is a
     * different film's sidecar, and dropping the separator from the prefix test claims it.
     */
    public function testAStemPrefixWithoutASeparatorIsNotASidecar(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('MovieTwo.srt');
        $this->touch('Movie.en.srt');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']);

        self::assertCount(1, $found);
        self::assertSame('Movie.en.srt', basename($found[0]['path']));
    }

    /**
     * A rejected entry is SKIPPED, not the end of the scan. Both `continue`s in the loop
     * mutate to `break`, and a directory listing is alphabetical: `Movie.aaa.txt` sorts
     * ahead of `Movie.en.srt`, so a `break` returns nothing at all.
     */
    public function testScanningContinuesPastEntriesItRejects(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.aaa.txt');   // wrong extension. Rejected first
        $this->touch('Aardvark.srt');    // wrong stem. Rejected first
        $this->touch('Movie.en.srt');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']);

        self::assertCount(1, $found);
        self::assertSame('en', $found[0]['language']);
    }

    /**
     * The tag is read left to right and every part is examined: the FIRST language-shaped
     * part wins and later ones are ignored, while `forced` and the hearing spellings are
     * picked up wherever they sit. Each `continue` in that loop mutates to `break`, which
     * would stop at the first part it handled.
     */
    public function testEveryTagPartIsReadAndTheFirstLanguageWins(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.forced.en.hi.fr.srt');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']);

        self::assertCount(1, $found);
        self::assertSame('en', $found[0]['language']);
        self::assertTrue($found[0]['forced']);
        self::assertTrue($found[0]['hearing']);
    }

    /** All four hearing-impaired spellings, and only those four. */
    public function testHearingImpairedSpellings(): void
    {
        $this->touch('Movie.mkv');
        foreach (['sdh', 'hi', 'cc', 'hearing'] as $spelling) {
            $this->touch('Movie.en.' . $spelling . '.srt');
        }
        $this->touch('Movie.en.deaf.srt');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']);

        $hearing = [];
        foreach ($found as $sidecar) {
            $hearing[basename($sidecar['path'])] = $sidecar['hearing'];
        }

        self::assertTrue($hearing['Movie.en.sdh.srt']);
        self::assertTrue($hearing['Movie.en.hi.srt']);
        self::assertTrue($hearing['Movie.en.cc.srt']);
        self::assertTrue($hearing['Movie.en.hearing.srt']);
        self::assertFalse($hearing['Movie.en.deaf.srt']);
    }

    /**
     * A language part is two or three letters, anchored at BOTH ends. Without the anchors
     * `english` and `x-en-x` would each donate a language.
     */
    public function testLanguagePartIsAnchoredAtBothEnds(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.english.srt');   // too long
        $this->touch('Movie.e.srt');         // too short
        $this->touch('Movie.eng2.srt');      // not all letters
        $this->touch('Movie.eng.srt');       // the one that is a language

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']);

        $language = [];
        foreach ($found as $sidecar) {
            $language[basename($sidecar['path'])] = $sidecar['language'];
        }

        self::assertSame('', $language['Movie.english.srt']);
        self::assertSame('', $language['Movie.e.srt']);
        self::assertSame('', $language['Movie.eng2.srt']);
        self::assertSame('eng', $language['Movie.eng.srt']);
    }

    /** A regional tag is one language, with a two-letter region in upper case. */
    /** `ice` in a file name is a word of the title, and `isl` beside it still names Icelandic. */
    public function testIceInAFileNameIsNoLanguage(): void
    {
        $this->touch('Black.mkv');
        $this->touch('Black.Ice.srt');
        $this->touch('Black.Ice.isl.srt');

        $found = $this->scanned(new SidecarSubtitleScanner(), $this->tmp . '/Black.mkv', ['srt']);

        self::assertSame(['Black.Ice.isl.srt' => 'isl', 'Black.Ice.srt' => ''], array_column(array_map(
            static fn(array $sidecar): array => [basename($sidecar['path']), $sidecar['language']],
            $found,
        ), 1, 0));
    }

    public function testARegionalTagIsReadAsOneLanguage(): void
    {
        $this->touch('Movie.mkv');
        $this->touch('Movie.pt-br.srt');
        $this->touch('Movie.es-419.forced.srt');

        $scanner = new SidecarSubtitleScanner();
        $found = $this->scanned($scanner, $this->tmp . '/Movie.mkv', ['srt']);

        $language = [];
        foreach ($found as $sidecar) {
            $language[basename($sidecar['path'])] = $sidecar['language'];
        }

        self::assertSame('pt-BR', $language['Movie.pt-br.srt']);
        self::assertSame('es-419', $language['Movie.es-419.forced.srt']);
    }

    /**
     * `orderSrtLast()` returns a LIST, keys renumbered from zero. `array_filter()` preserves
     * keys, so dropping either `array_values()` leaves gaps that `assertSame()` on the array
     * itself catches and a mapped comparison does not.
     */
    public function testOrderSrtLastReturnsAListWithSequentialKeys(): void
    {
        $scanner = new SidecarSubtitleScanner();
        $ordered = $scanner->orderSrtLast([
            ['path' => 'a.srt', 'extension' => 'srt', 'language' => 'en', 'forced' => false, 'hearing' => false],
            ['path' => 'b.ass', 'extension' => 'ass', 'language' => 'de', 'forced' => false, 'hearing' => false],
            ['path' => 'c.srt', 'extension' => 'srt', 'language' => 'fr', 'forced' => false, 'hearing' => false],
            ['path' => 'd.sup', 'extension' => 'sup', 'language' => 'es', 'forced' => false, 'hearing' => false],
        ]);

        self::assertSame([0, 1, 2, 3], array_keys($ordered));
        self::assertSame(['b.ass', 'd.sup', 'a.srt', 'c.srt'], array_column($ordered, 'path'));
    }

    /** A folder that is gone or may not be listed says so, and is not a video without subtitles. */
    public function testAFolderThatCannotBeListedIsAFailureWithTheReason(): void
    {
        $video = $this->tmp . '/gone/Movie.mkv';

        $result = (new SidecarSubtitleScanner())->scan($video, ['srt']);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("The folder could not be listed\n" . PathNormalizer::forDisplay(dirname($video)) . ': ', $result->getMessage());
        self::assertStringNotContainsString('scandir', $result->getMessage());
        self::assertTrue($result->isSubtype(ResultSubtype::FileSystemFailure));
    }

    public function testAFolderThisAccountMayNotListIsAFailureWithTheReason(): void
    {
        $folder = $this->createTemporaryDirectory('sidecar-denied');
        file_put_contents($folder . '/Movie.en.srt', 'x');
        $denial = PHP_OS_FAMILY === 'Windows' ? WindowsReadDeny::deny($folder, 'RD') : null;
        if ($denial === null) {
            chmod($folder, 0111);
        }

        try {
            if (@scandir($folder) !== false) {
                self::markTestSkipped('This account still lists the folder after the denial.');
            }
            $result = (new SidecarSubtitleScanner())->scan($folder . '/Movie.mkv', ['srt']);
        } finally {
            $denial instanceof WindowsReadDeny ? $denial->lift() : chmod($folder, 0777);
        }

        self::assertTrue($result->isFailure());
        // PHP cuts the Windows text short.
        self::assertMatchesRegularExpression('/: (Failed to open directory: Permission denied|Access is deni\w* \(code: 5\))$/', $result->getMessage());
    }


    /**
     * @param list<string> $exts
     * @return list<array{path: string, extension: string, language: string, forced: bool, hearing: bool}>
     */
    private function scanned(SidecarSubtitleScanner $scanner, string $video, array $exts): array
    {
        $result = $scanner->scan($video, $exts);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
