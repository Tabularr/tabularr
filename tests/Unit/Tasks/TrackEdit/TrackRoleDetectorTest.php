<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every title below is a real track title from the live library copy of 2026-10-02.
 */
final class TrackRoleDetectorTest extends TestCase
{
    public function testDialogueAndSongsRemainIndependentRoles(): void
    {
        $detector = new TrackRoleDetector();
        self::assertTrue($detector->isFullDialogueByTitle($this->track(StreamKind::Text, '  DIALOGUE  ')));
        self::assertTrue($detector->isSongsOnly($this->track(StreamKind::Text, 'Karaoke')));
        self::assertFalse($detector->isSongsOnly($this->track(StreamKind::Text, 'Songs with Dialogue')));
        self::assertFalse($detector->isSongsOnly($this->track(StreamKind::Text, 'Full Songs')));
        self::assertSame('commentary+forced+sdh+songs', $detector->selectionSignature($this->track(StreamKind::Text, 'Commentary Forced SDH Songs')));
        self::assertSame('regular', $detector->selectionSignature($this->track(StreamKind::Text, 'Audio Description')));
        self::assertSame('descriptive', $detector->selectionSignature($this->track(StreamKind::Audio, 'Audio Description')));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function commentaryTitles(): iterable
    {
        yield 'Commentary' => ['Commentary', true];
        yield 'lowercase' => ['commentary', true];
        yield 'possessive' => ["Director's Commentary", true];
        yield 'numbered' => ['Commentary 2', true];
        yield 'with codec' => ['Japanese Commentary Opus 2.0 [JPNBD]', true];
        yield 'joined to a word' => ['EnglishCommentary by director David Feiss and screenwriter Carlos Kotkin', true];
        yield 'joined after a word' => ['SecondCommentary', true];
        yield 'plural' => ['Commentaries AC3 2.0 @ 192 Kbps ->From BD', false];
        yield 'language' => ['English', false];
        yield 'channels' => ['5.1 Surround Mix', false];
        yield 'blank' => ['', false];
    }

    #[DataProvider('commentaryTitles')]
    public function testCommentaryIsReadFromTheTitle(string $title, bool $expected): void
    {
        self::assertSame($expected, (new TrackRoleDetector())->isCommentary($this->track(StreamKind::Audio, $title)));
    }

    public function testTheCommentaryFlagAloneMarksCommentary(): void
    {
        $detector = new TrackRoleDetector();

        self::assertTrue($detector->isCommentary($this->track(StreamKind::Audio, 'English', commentary: TrackFlagState::KnownTrue)));
        self::assertFalse($detector->isCommentary($this->track(StreamKind::Audio, 'English', commentary: TrackFlagState::KnownFalse)));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function sdhTitles(): iterable
    {
        yield 'SDH' => ['SDH', true];
        yield 'in parentheses' => ['English (SDH)', true];
        yield 'piped' => ['Original | English (United States) | (SDH)', true];
        yield 'CC in brackets' => ['English [CC]', true];
        yield 'CC touching a word' => ['English[CC]', true];
        yield 'CC and SDH' => ['English [CC][SDH]', true];
        yield 'CC with underscore' => ['CC_DSNP', true];
        yield 'lowercase CC' => ['English (cc) (CC)', true];
        yield 'HoH' => ['sup HoH', true];
        yield 'HOH' => ['English HOH', true];
        yield 'cc inside a word' => ['Commentary by acctor Bill Hader and directors/writers Christopher Miller and Phil Lord', false];
        yield 'cc inside a name' => ['Commentary with director/producer David Leitch and producer Kelly McCormick', false];
        yield 'SDH joined to a word' => ['vSDH', false];
        yield 'plain language' => ['English', false];
        yield 'full' => ['Full', false];
        yield 'blank' => ['', false];
    }

    #[DataProvider('sdhTitles')]
    public function testSdhIsReadFromTheTitle(string $title, bool $expected): void
    {
        self::assertSame($expected, (new TrackRoleDetector())->isSdh($this->track(StreamKind::Text, $title)));
    }

    public function testTheHearingImpairedFlagAloneMarksSdh(): void
    {
        $track = $this->track(StreamKind::Text, 'English', hearingImpaired: TrackFlagState::KnownTrue);

        self::assertTrue((new TrackRoleDetector())->isSdh($track));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function forcedTitles(): iterable
    {
        yield 'Forced' => ['Forced', true];
        yield 'lowercase in parentheses' => ['English (forced)', true];
        yield 'hyphenated' => ['English-Forced', true];
        yield 'piped' => ['Dubtitle | Forced', true];
        yield 'signs only' => ['Forced (Signs only)', true];
        yield 'Signs' => ['Signs', true];
        yield 'Signs & Songs' => ['Signs & Songs', true];
        yield 'singular sign' => ['English Sign & Songs', true];
        yield 'signs in brackets' => ['English [Signs/Songs] (PGS)', true];
        yield 'signs with a group' => ['Signs [Funimation]', true];
        yield 'dialogue and signs' => ['Dialogue & Signs', false];
        yield 'dialogue, signs and songs' => ['Dialogue/Signs/Songs', false];
        yield 'dialogue in brackets' => ['English [Dialogue, Signs & Song (geckyzz)]', false];
        yield 'songs alone' => ['Songs [Elysium]', true];
        yield 'songs in brackets' => ['English[Songs]', true];
        yield 'a misspelled sign' => ['Sing & Songs AMZN', true];
        yield 'SDH songs' => ['Songs (SDH)', true];
        yield 'S&S' => ['S&S', true];
        yield 'S&S with a group' => ['English S&S [Group]', true];
        yield 'S & S with spaces' => ['S & S', true];
        yield 'full with songs' => ['Full [with songs]', false];
        yield 'full subtitles' => ['Full Subtitles [FFF]', false];
        yield 'full signs and songs' => ['Full Subtitles (Signs & Songs)', false];
        yield 'dialogue and songs' => ['Dialogue & Songs', false];
        yield 'dialogues and songs' => ['English Subtitles (Dialogues + Songs) | Marshall ~ AnimeKayo', false];
        yield 'with songs' => ['With song lyrics', false];
        yield 'abbreviated with songs' => ['w. songs', false];
        yield 'without songs' => ['Without song lyrics', false];
        yield 'no songs' => ['Subtitles (No Songs)', false];
        yield 'a person named Song' => ['Commentary by Song Kang-ho', false];
        yield 'karaoke left out' => ['AOGM (No karaoke)', false];
        yield 'two initials' => ['S&SS', false];
        yield 'force without d' => ['English Force', false];
        yield 'dialogue' => ['Dialogue', false];
        yield 'SDH' => ['SDH', false];
        yield 'language' => ['English', false];
        yield 'blank' => ['', false];
    }

    #[DataProvider('forcedTitles')]
    public function testForcedIsReadFromTheTitle(string $title, bool $expected): void
    {
        self::assertSame($expected, (new TrackRoleDetector())->isForcedByTitle($this->track(StreamKind::Text, $title)));
    }

    /** An audio track that sings is a full track, so a songs word marks subtitles alone. */
    public function testASongsWordDoesNotMarkAudioForced(): void
    {
        self::assertFalse((new TrackRoleDetector())->isForcedByTitle($this->track(StreamKind::Audio, 'Songs')));
    }

    public function testATitleThatIsNotUtf8IsStillMatched(): void
    {
        $detector = new TrackRoleDetector();
        $dialogue = "English [Dialogue & Signs (OceanVeil; Official, slightly modified\x97surrendered halfway)]";

        self::assertFalse($detector->isForcedByTitle($this->track(StreamKind::Text, $dialogue)));
        self::assertTrue($detector->isForcedByTitle($this->track(StreamKind::Text, "Signs \xff")));
        self::assertTrue($detector->isSdh($this->track(StreamKind::Text, "English \xff (SDH)")));
    }

    public function testForcedCombinesTheFlagWithTheTitle(): void
    {
        $detector = new TrackRoleDetector();

        self::assertTrue($detector->isForced($this->track(StreamKind::Text, 'English', forced: TrackFlagState::KnownTrue)));
        self::assertTrue($detector->isForced($this->track(StreamKind::Text, 'Signs', forced: TrackFlagState::KnownFalse)));
        self::assertFalse($detector->isForced($this->track(StreamKind::Text, 'English', forced: TrackFlagState::KnownFalse)));
        self::assertFalse($detector->isForcedByTitle($this->track(StreamKind::Text, 'English', forced: TrackFlagState::KnownTrue)));
    }

    private function track(
        StreamKind $kind,
        string $title,
        TrackFlagState $forced = TrackFlagState::Unknown,
        TrackFlagState $hearingImpaired = TrackFlagState::Unknown,
        TrackFlagState $commentary = TrackFlagState::Unknown,
    ): TrackSnapshot {
        return TrackSnapshotFactory::create(
            null,
            $kind,
            1,
            0,
            'en',
            'en',
            $title,
            $kind === StreamKind::Audio ? 'AAC' : 'UTF-8',
            $kind === StreamKind::Audio ? 2 : null,
            '',
            '',
            ['forced' => $forced, 'hearing_impaired' => $hearingImpaired, 'commentary' => $commentary],
        );
    }
}
