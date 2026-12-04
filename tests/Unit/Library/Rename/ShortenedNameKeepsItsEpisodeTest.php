<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Files\FileNameShortener;
use App\Core\Files\LongNameMode;
use App\Core\Files\TitleCutRules;
use App\Core\Files\WholeWordShortener;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use App\Library\Scanner\AbsoluteEpisodeName;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\MediaPartParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A name {@see WholeWordShortener} cuts reads as the same episode and the same part as the name it
 * came from, in every notation the scan reads: `S01E01` and its ranges, `1x01`, `E01` and `Ep01`,
 * a number after a spaced hyphen, an absolute number, and the part index of a split video. The
 * scan reads no episode from an air date, so a daily episode's name is not among them.
 *
 * The scan's own readers judge each cut, {@see EpisodeParser} with the extended notations,
 * {@see AbsoluteEpisodeName}, and {@see MediaPartParser}, so a notation the shortener does not
 * protect fails here at the first limit that cuts it away. A cut that drops the number leaves a
 * file the next scan can place in no episode.
 */
final class ShortenedNameKeepsItsEpisodeTest extends TestCase
{
    private const string FOLDER = '//nas/media/tv/A Show With A Quite Long Name Here/Season 01';

    private const string RANGE_PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    /**
     * Each name numbers its episode in one notation the scan reads.
     *
     * @return iterable<string, array{string}>
     */
    public static function episodeNames(): iterable
    {
        $show = 'A Show With A Quite Long Name Here';
        $title = 'The Episode Title Goes On For Many Words';
        yield 'S01E01 between spaced hyphens' => ["{$show} - S01E07 - {$title}.mkv"];
        yield 'S01E01 with no hyphen' => ["{$show} S01E07 {$title}.mkv"];
        yield 'a range of two episodes' => ["{$show} - S01E07-E08 - {$title}.mkv"];
        yield 'a scene name' => ['A.Show.With.A.Quite.Long.Name.Here.S01E07.The.Episode.Title.Goes.On.720p.HDTV.x264-GRP.mkv'];
        yield '1x01 with no hyphen' => ["{$show} 1x07 {$title}.mkv"];
        yield '1x01 between spaced hyphens' => ["{$show} - 1x07 - {$title}.mkv"];
        yield 'E01 with no hyphen' => ["{$show} E07 {$title}.mkv"];
        yield 'Ep01' => ["{$show} Ep07 {$title}.mkv"];
        yield 'a number after a spaced hyphen at the end' => ["{$show} - 07.mkv"];
        yield 'a number after a spaced hyphen before a tag' => ["[Group] {$show} - 07 [1080p][HEVC].mkv"];
        yield 'a number between spaced hyphens' => ["{$show} - 07 - {$title}.mkv"];
        yield 'a number after a spaced hyphen before a title' => ["{$show} - 07 {$title}.mkv"];
        yield 'an absolute number at the end' => ["{$show} - 107.mkv"];
        yield 'an absolute number before a title' => ["{$show} - 107 - {$title}.mkv"];
        yield 'a range of absolute numbers' => ["{$show} - 107-108 {$title}.mkv"];
        yield 'an absolute number in four digits' => ["{$show} - 1007 - {$title}.mkv"];
    }

    #[DataProvider('episodeNames')]
    public function testACutNameReadsAsTheSameEpisode(string $name): void
    {
        $parser = new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class));
        $read = static function (string $name) use ($parser): array {
            $parsed = $parser->parse($name, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1);

            return [$parsed->getSeason(), $parsed->getEpisodes(), $parsed->getAbsoluteNumbers(), AbsoluteEpisodeName::heldOf($name)];
        };
        $before = $read($name);
        self::assertNotSame([null, [], [], []], $before, 'The scan reads an episode from the name.');

        $cuts = 0;
        foreach (self::cutsAtEveryLimit($name, shortenShowTitle: true) as $limit => $cut) {
            $cuts++;
            self::assertSame($before, $read($cut), sprintf('At a limit of %d the name became "%s".', $limit, $cut));
        }
        // A name whose every word is kept at every limit proves nothing, so each name is cut at least once.
        self::assertGreaterThan(0, $cuts, 'No limit cut the name.');
    }

    /**
     * {@see FileNameShortener}, which every other task fits a name with, cuts the same title by
     * characters, so it keeps the same numbers.
     */
    #[DataProvider('episodeNames')]
    public function testANameCutByCharactersReadsAsTheSameEpisode(string $name): void
    {
        $parser = new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class));
        $read = static function (string $name) use ($parser): array {
            $parsed = $parser->parse($name, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1);

            return [$parsed->getSeason(), $parsed->getEpisodes(), $parsed->getAbsoluteNumbers(), AbsoluteEpisodeName::heldOf($name)];
        };
        $before = $read($name);
        $shortener = new FileNameShortener(HostPlatform::Linux);
        $whole = MountMapResolver::utf16Length(self::FOLDER . '/' . $name);
        $cuts = 0;
        for ($limit = $whole - 1; $limit > MountMapResolver::utf16Length(self::FOLDER) + 8; $limit--) {
            $fit = $shortener->fit(self::FOLDER, $name, LongNameMode::FitWindowsPaths, 'the test', null, $limit);
            if ($fit->isFailure()) {
                break;
            }
            $cuts++;
            self::assertSame($before, $read($fit->getValue()->name), sprintf('At a limit of %d the name became "%s".', $limit, $fit->getValue()->name));
        }
        self::assertGreaterThan(0, $cuts, 'No limit cut the name.');
    }

    /**
     * Each pair is two parts of one split video, which differ by their part index and nothing else.
     *
     * @return iterable<string, array{string, string, MediaKind}>
     */
    public static function splitVideos(): iterable
    {
        $film = 'A Movie With A Quite Long Name Here';
        yield 'cd1 and cd2 at the end' => ["{$film} Directors Cut cd1.mkv", "{$film} Directors Cut cd2.mkv", MediaKind::Movie];
        yield 'Part 1 and Part 2 before the year' => ["{$film} Part 1 (2019).mkv", "{$film} Part 2 (2019).mkv", MediaKind::Movie];
        yield 'pt1 and pt2 after the year' => ["{$film} And Then Some More Words (2019) - pt1.mkv", "{$film} And Then Some More Words (2019) - pt2.mkv", MediaKind::Movie];
        yield 'disc a and disc b' => ["{$film} The Long Version disc a.mkv", "{$film} The Long Version disc b.mkv", MediaKind::Movie];
        yield 'an episode in two parts' => [
            'A Show - S01E07 - The Episode Title Goes On For Many Words Part 1.mkv',
            'A Show - S01E07 - The Episode Title Goes On For Many Words Part 2.mkv',
            MediaKind::Series,
        ];
    }

    #[DataProvider('splitVideos')]
    public function testACutNameIsTheSamePartOfItsSplitVideo(string $first, string $second, MediaKind $kind): void
    {
        $parts = new MediaPartParser();
        self::assertSame([1, 2], [$parts->stackPart($first, [$second], $kind), $parts->stackPart($second, [$first], $kind)], 'The scan reads the two names as parts 1 and 2.');

        $firstCuts = self::cutsAtEveryLimit($first, shortenShowTitle: false);
        $secondCuts = self::cutsAtEveryLimit($second, shortenShowTitle: false);
        self::assertNotSame([], $firstCuts, 'No limit cut the name.');
        foreach ($firstCuts as $limit => $cut) {
            // The two names are as long as each other, so the limit that cuts one cuts the other.
            self::assertArrayHasKey($limit, $secondCuts);
            $other = $secondCuts[$limit];
            self::assertNotSame($cut, $other, sprintf('At a limit of %d both parts became "%s".', $limit, $cut));
            self::assertSame(
                [1, 2],
                [$parts->stackPart($cut, [$other], $kind), $parts->stackPart($other, [$cut], $kind)],
                sprintf('At a limit of %d the parts became "%s" and "%s".', $limit, $cut, $other),
            );
        }
    }

    /**
     * The name `$name` is cut to at each path limit that cuts it, from the limit its whole path
     * needs down to the last limit a cut still fits.
     *
     * @return array<int, string>
     */
    private static function cutsAtEveryLimit(string $name, bool $shortenShowTitle): array
    {
        $shortener = new WholeWordShortener(HostPlatform::Linux);
        $rules = new TitleCutRules(1, $shortenShowTitle, 1);
        $whole = MountMapResolver::utf16Length(self::FOLDER . '/' . $name);
        $cuts = [];
        for ($limit = $whole - 1; $limit > MountMapResolver::utf16Length(self::FOLDER) + 8; $limit--) {
            $fit = $shortener->fit(self::FOLDER, $name, [], false, $limit, '', $rules);
            if ($fit->fittedName === null) {
                break;
            }
            if ($fit->fittedName !== $name) {
                $cuts[$limit] = $fit->fittedName;
            }
        }

        return $cuts;
    }
}
