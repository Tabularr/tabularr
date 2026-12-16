<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MediaManager\SonarrEpisode;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;
use PHPUnit\Framework\TestCase;

/**
 * A copy of an episode's file is judged by the rule the episode's own file is judged by, with no
 * second rule: a copy is named for another episode exactly where the card's warning would count its
 * name on the file Sonarr has on the episode, {@see FileNamedOtherwise::ofRows()}, compared with the
 * episode's title, which is Sonarr's, or the provider's in the order Tabularr numbers the series by
 * where Sonarr gives none. The two exceptions name no other episode: a copy whose name gives no title
 * or a placeholder, and a copy named as the episode's own file, as the 1080p and 720p files of Ted
 * Lasso S04E10 are both named "The Departing Lass" where Sonarr says "Being Alive".
 */
final class CopyNamedOtherwiseTest extends TestCase
{
    /** The titles a copy's name gives after S01E03, each in the forms a release and Sonarr write. */
    private const array COPY_TITLES = [
        'A Quiet Harbor', 'a quiet harbor', 'A Quiet Harbor (2)', 'A Quiet...', 'A Quiet Harbor - part1', 'Paper Lanterns',
        'Paper Lanterns + Landfall', 'The Departing Lass', 'Quiet Harbour', 'Episode 3', 'TBA', '',
    ];

    /** The episode's own file names, Sonarr's titles, and the provider's titles of S01E03. */
    private const array FILE_TITLES = ['A Quiet Harbor', 'The Departing Lass', 'TBA', ''];

    private const array SONARR_TITLES = ['A Quiet Harbor', 'Being Alive', 'TBA', ''];

    private const array PROVIDER_TITLES = ['A Quiet Harbor', 'Paper Lanterns', ''];

    public function testACopyIsNamedOtherwiseExactlyWhereTheWarningWouldCountItsNameOnTheEpisodesFile(): void
    {
        $cases = 0;
        foreach (self::COPY_TITLES as $copyTitle) {
            foreach (['S01E03', 'S01E05', '1x03'] as $number) {
                foreach (['Some Show - %s - %s.mkv', 'Some.Show.%s.%s.1080p.WEB-DL.x264-GRP.mkv'] as $form) {
                    $copyName = sprintf($form, $number, $copyTitle);
                    foreach (self::FILE_TITLES as $fileTitle) {
                        $fileName = 'Some Show - S01E03 - ' . $fileTitle . '.mkv';
                        foreach (self::SONARR_TITLES as $sonarr) {
                            foreach (self::PROVIDER_TITLES as $provider) {
                                $cases++;
                                $episode = new FileEpisode(103, 1, 3, name: $sonarr, fileName: $fileName);
                                self::assertSame(
                                    self::asTheEpisodesFile($copyName, $fileName, $sonarr, $provider),
                                    FileNamedOtherwise::copyNamesOther($copyName, $fileName, $episode, $provider),
                                    sprintf('The copy %s beside %s, where Sonarr says "%s" and the provider "%s".', $copyName, $fileName, $sonarr, $provider),
                                );
                            }
                        }
                    }
                }
            }
        }
        self::assertSame(12 * 3 * 2 * 4 * 4 * 3, $cases);
    }

    /**
     * The slow, simple answer: whether the card's warning counts the copy's name where it is the name
     * of the file Sonarr has on S01E03, whose title is the episode's title, apart from the two
     * exceptions, each read with the words a person would check them by. A name that numbers another
     * episode counts first, whatever its title.
     */
    private static function asTheEpisodesFile(string $copyName, string $fileName, string $sonarr, string $provider): bool
    {
        $title = FileNamedOtherwise::tellsTitle($sonarr) ? $sonarr : $provider;
        $on = [new SonarrEpisode(103, 3, 1, 3, $title, null)];
        if (FileNamedOtherwise::numbersOther($copyName, $on)) {
            return true;
        }
        $copyTitle = EpisodeMatchRun::titleText($copyName);
        if (!FileNamedOtherwise::tellsTitle($copyTitle)) {
            return false;
        }
        $fileTitle = EpisodeMatchRun::titleText($fileName);
        if (FileNamedOtherwise::tellsTitle($fileTitle) && (str_starts_with(self::fold($fileTitle), self::fold(rtrim($copyTitle, '.'))) || str_starts_with(self::fold($copyTitle), self::fold($fileTitle)))) {
            return false;
        }
        $row = ['media_title_id' => 1, 'media_file_id' => 7, 'file_path' => '/tv/' . $copyName, 'filename' => $copyName, 'sonarr_title' => $title];

        return FileNamedOtherwise::ofRows([$row], [7 => $on]) !== [];
    }

    /** Letter case and everything but letters and digits do not count. */
    private static function fold(string $title): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($title)) ?? '';
    }
}
