<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one comparison of a file name's episode title with Sonarr's title of its episode, and with
 * the title a media server shows. Two titles disagree whenever their words differ. Letter case,
 * punctuation, colons, and spacing do not count, because Sonarr's own naming writes a colon as a
 * spaced dash or a dash between dots, and a title cut short agrees with the title it starts,
 * with "..." at its end or none, because Tabularr's file name shortener writes "..." and Sonarr's
 * {Episode Title:N} cuts a title where it ends.
 */
final class EpisodeTitleAgreementTest extends TestCase
{
    /** @return array<string, array{string, list<string>}> */
    public static function agreeing(): array
    {
        return [
            'the same title'                      => ['The Quicksand Girlfriend', ['The Quicksand Girlfriend']],
            'letter case'                         => ['the quicksand GIRLFRIEND', ['The Quicksand Girlfriend']],
            'a colon Sonarr writes as a spaced dash' => ['Star Trek - The Cage', ['Star Trek: The Cage']],
            'a colon Sonarr writes as a dash between dots' => ['Star.Trek-The.Cage', ['Star Trek: The Cage']],
            'a colon Sonarr leaves out'           => ['Star Trek The Cage', ['Star Trek: The Cage']],
            'a question mark Sonarr writes as an exclamation mark' => ['Who Is It!', ['Who Is It?']],
            'apostrophes and quotes'              => ['Dont Stop', ["Don't \"Stop\""]],
            'spacing'                             => ['The  Quick sand   Girlfriend', ['The Quicksand Girlfriend']],
            'an ampersand'                        => ['Tom and Jerry', ['Tom & Jerry']],
            'accents'                             => ['Cafe Society', ['Café Society']],
            'a part number in parentheses'        => ['Maris Returns 1', ['Maris Returns (1)']],
            'a part number Sonarr writes as Part' => ['Maris Returns, Part 1', ['Maris Returns (1)']],
            'a title cut with three dots'         => ['The Unbearable Lightness of...', ['The Unbearable Lightness of Being Leonard']],
            'a title cut with an ellipsis'        => ['The Unbearable Lightness of…', ['The Unbearable Lightness of Being Leonard']],
            'a title cut with nothing at its end' => ['The Unbearable Lightness of Be', ['The Unbearable Lightness of Being Leonard']],
            'a file of two episodes, joined'      => ['Pilot (1) + Pilot (2)', ['Pilot (1)', 'Pilot (2)']],
            'a file of two parts, Sonarr\'s one title' => ['Pilot', ['Pilot (1)', 'Pilot (2)']],
            'a file of two episodes, cut'         => ['The First One + The Sec...', ['The First One', 'The Second One']],
            'titles in another script'            => ['東京', ['東京']],
        ];
    }

    /** @param list<string> $titles */
    #[DataProvider('agreeing')]
    public function testTitlesThatDifferOnlyAsSonarrsNamingMakesThemAgree(string $fileTitle, array $titles): void
    {
        self::assertTrue(EpisodeTitleAgreement::agrees($fileTitle, $titles));
        self::assertFalse(EpisodeTitleAgreement::differs($fileTitle, $titles));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function disagreeing(): array
    {
        return [
            'another episode'                    => ['Bo Fight', ['The Quicksand Girlfriend']],
            'one word more'                      => ['The Quicksand Girlfriends', ['The Quicksand Girlfriend']],
            'one word less in the middle'        => ['The Girlfriend', ['The Quicksand Girlfriend']],
            'an article Sonarr does not write'   => ['The Pilot', ['Pilot']],
            'another part'                       => ['Maris Returns 1', ['Maris Returns (2)']],
            'a title longer than Sonarr\'s'      => ['Pilot (1)', ['Pilot']],
            'a generic title of Sonarr\'s'       => ['Pilot', ['Episode 1']],
            'a title Sonarr has as TBA'          => ['Pilot', ['TBA']],
            'a file of two episodes named for the second' => ['The Second One', ['The First One', 'The Second One']],
            'three dots that cut nothing Sonarr starts with' => ['The Second...', ['The First One']],
        ];
    }

    /** @param list<string> $titles */
    #[DataProvider('disagreeing')]
    public function testTitlesWhoseWordsDifferDisagree(string $fileTitle, array $titles): void
    {
        self::assertFalse(EpisodeTitleAgreement::agrees($fileTitle, $titles));
        self::assertTrue(EpisodeTitleAgreement::differs($fileTitle, $titles));
    }

    /**
     * A file name that gives no title, and a title of Sonarr's that is empty, compare nothing, so
     * they neither agree nor disagree: Tabularr offers no rename and no Same chip for them.
     */
    public function testATitleThatIsMissingNeitherAgreesNorDisagrees(): void
    {
        foreach ([['', ['Pilot']], ['...', ['Pilot']], ['Pilot', []], ['Pilot', ['']], ['Pilot', ['Pilot', '']]] as [$fileTitle, $titles]) {
            self::assertFalse(EpisodeTitleAgreement::agrees($fileTitle, $titles), $fileTitle . ' against ' . implode(', ', $titles));
            self::assertFalse(EpisodeTitleAgreement::differs($fileTitle, $titles), $fileTitle . ' against ' . implode(', ', $titles));
        }
    }
}
