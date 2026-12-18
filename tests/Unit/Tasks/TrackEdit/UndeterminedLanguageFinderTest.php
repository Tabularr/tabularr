<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\SpokenLanguage\HeardLanguage;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\UndeterminedLanguage;
use App\Tasks\TrackEdit\UndeterminedLanguageFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The language each undetermined audio track can take, which only the title's original language
 * can be, and whether a media manager confirms it, which tells a dub apart where nothing else can.
 */
final class UndeterminedLanguageFinderTest extends TestCase
{
    private static function track(int $order, string $language, string $title = '', bool $visualImpaired = false): TrackSnapshot
    {
        return new TrackSnapshot(null, StreamKind::Audio, $order, $order - 1, $language === '' ? 'und' : $language, $language, $title, 'AC-3', 6, '', '', [
            'visual_impaired' => $visualImpaired ? TrackFlagState::KnownTrue : TrackFlagState::KnownFalse,
        ]);
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @param list<string> $managers
     * @return list<UndeterminedLanguage>
     */
    private static function find(array $tracks, string $original, array $managers = [], string $name = 'Film (2001).mkv'): array
    {
        $utils = new LanguageUtils();
        $normalizer = new TrackLanguageNormalizer($utils);

        return (new UndeterminedLanguageFinder($normalizer, $utils, new TrackRoleDetector()))
            ->find(new TrackFileSnapshot(1, '/library/' . $name, 'mkv', $original, $tracks), $managers, $name);
    }

    /**
     * Each case: the tracks, the original language, what the media manager lists, the file name,
     * the language the first undetermined track takes or null, whether it is confirmed, whether
     * something names another language, and a part of the reason.
     *
     * @return iterable<string, array{list<TrackSnapshot>, string, list<string>, string, ?string, bool, bool, string}>
     */
    public static function cases(): iterable
    {
        yield 'the only track the media manager lists in the original language' => [[self::track(1, 'und')], 'ja', ['Japanese'], 'Film.mkv', 'ja', true, false, ''];
        yield 'Original as the media manager names it' => [[self::track(1, '')], 'ko', ['Original'], 'Film.mkv', 'ko', true, false, ''];
        yield 'the only track no media manager lists' => [[self::track(1, 'und')], 'ja', [], 'Film.mkv', 'ja', false, false, 'no media manager lists'];
        yield 'a media manager that reads no language' => [[self::track(1, 'und')], 'ja', ['Unknown'], 'Film.mkv', 'ja', false, false, 'reads no language'];
        yield 'a dub the media manager names' => [[self::track(1, 'und')], 'en', ['German'], 'Film.mkv', 'en', false, true, 'lists the file in German'];
        yield 'a dub the file name names' => [[self::track(1, 'und')], 'en', ['English'], 'Film.2001.GERMAN.1080p.mkv', 'en', false, true, 'says GERMAN'];
        yield 'a title word in another letter case names nothing' => [[self::track(1, 'und')], 'en', ['English'], 'German Shepherd (2001).mkv', 'en', true, false, ''];
        yield 'MULTI in the file name' => [[self::track(1, 'und')], 'en', ['English'], 'Film.2001.MULTi.1080p.mkv', 'en', false, true, 'names a dub or more than one language'];
        yield 'a track whose title says dub' => [[self::track(1, 'und', 'English Dub')], 'ja', ['Japanese'], 'Film.mkv', 'ja', false, true, 'says it is a dub'];
        yield 'a track whose title names another language' => [[self::track(1, 'und', 'French')], 'en', ['English'], 'Film.mkv', 'en', false, true, 'names French'];
        yield 'a track beside one in another language' => [[self::track(1, 'en'), self::track(2, 'und')], 'ja', ['Japanese'], 'Film.mkv', 'ja', false, false, 'could be a dub'];
        yield 'a track beside one in the original language' => [[self::track(1, 'ja'), self::track(2, 'und')], 'ja', ['Japanese'], 'Film.mkv', null, false, false, 'already in the original language'];
        yield 'two undetermined tracks' => [[self::track(1, 'und'), self::track(2, '')], 'ja', ['Japanese'], 'Film.mkv', null, false, false, '2 audio tracks are undetermined'];
        yield 'a title with no original language' => [[self::track(1, 'und')], 'und', ['English'], 'Film.mkv', null, false, false, 'no original language'];
        yield 'a commentary' => [[self::track(1, 'und', 'Commentary'), self::track(2, 'ja')], 'ja', ['Japanese'], 'Film.mkv', null, false, false, 'a commentary is often'];
        yield 'an audio description' => [[self::track(1, 'und', '', true), self::track(2, 'ja')], 'ja', ['Japanese'], 'Film.mkv', null, false, false, 'an audio description is often'];
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @param list<string> $managers
     */
    #[DataProvider('cases')]
    public function testEachUndeterminedTrackGetsTheAnswerItsSourcesAllow(array $tracks, string $original, array $managers, string $name, ?string $language, bool $confirmed, bool $contradicted, string $why): void
    {
        $answers = self::find($tracks, $original, $managers, $name);

        self::assertNotSame([], $answers);
        $answer = $answers[0];
        self::assertSame($language, $answer->language);
        self::assertSame($confirmed, $answer->confirmed);
        self::assertSame($contradicted, $answer->contradicted);
        self::assertStringContainsString($why, $answer->why);
    }

    public function testATrackWithALanguageHasNoAnswer(): void
    {
        self::assertSame([], self::find([self::track(1, 'en'), self::track(2, 'zxx')], 'en', ['English']));
    }

    public function testOnlyAConfirmedLanguageIsSetUnlessAPersonAsksAndNothingNamesAnother(): void
    {
        [$confirmed] = self::find([self::track(1, 'und')], 'ja', ['Japanese']);
        [$unconfirmed] = self::find([self::track(1, 'und')], 'ja', []);
        [$contradicted] = self::find([self::track(1, 'und')], 'en', ['German']);
        [$unknown] = self::find([self::track(1, 'und'), self::track(2, 'und')], 'ja', []);

        self::assertTrue($confirmed->isSet(false));
        self::assertFalse($unconfirmed->isSet(false));
        self::assertTrue($unconfirmed->isSet(true));
        self::assertFalse($contradicted->isSet(true));
        self::assertFalse($unknown->isSet(true));
    }

    /** @return iterable<string, array{list<TrackSnapshot>, string, list<string>, string, ?string, ?string, bool, bool}> */
    public static function heardCases(): iterable
    {
        yield 'the original the media manager confirms' => [[self::track(1, 'und')], 'ja', ['Japanese'], 'Film.mkv', 'ja', 'ja', true, false];
        yield 'another language than the media manager lists' => [[self::track(1, 'und')], 'ja', ['Japanese'], 'Film.mkv', 'de', 'ja', false, true];
        yield 'the language the media manager names for a dub' => [[self::track(1, 'und')], 'en', ['German'], 'Film.mkv', 'de', 'de', true, false];
        yield 'another language than the file name names' => [[self::track(1, 'und')], 'en', ['English'], 'Film.2001.GERMAN.1080p.mkv', 'fr', 'en', false, true];
        yield 'the original in a file named MULTI' => [[self::track(1, 'und')], 'en', [], 'Film.2001.MULTI.1080p.mkv', 'en', 'en', false, true];
        yield 'another language in a file named MULTI' => [[self::track(1, 'und')], 'en', [], 'Film.2001.MULTI.1080p.mkv', 'fr', 'fr', true, false];
        yield 'a dub nothing lists' => [[self::track(1, 'und')], 'ja', [], 'Film.mkv', 'ko', 'ko', true, false];
        yield 'a commentary' => [[self::track(1, 'en'), self::track(2, 'und', 'Commentary')], 'ja', [], 'Film.mkv', 'en', 'en', true, false];
        yield 'one of two undetermined tracks' => [[self::track(1, 'und'), self::track(2, 'und')], 'ja', [], 'Film.mkv', 'ja', 'ja', true, false];
        yield 'nothing heard' => [[self::track(1, 'und')], 'ja', ['Japanese'], 'Film.mkv', null, 'ja', true, false];
    }

    /**
     * What the speech language model hears confirms the track, unless a source names a different
     * language for it, and a model that hears nothing leaves the library's answer as it was.
     *
     * @param list<TrackSnapshot> $tracks
     * @param list<string> $managers
     */
    #[DataProvider('heardCases')]
    public function testWhatTheModelHearsConfirmsTheTrackUnlessASourceNamesAnother(array $tracks, string $original, array $managers, string $name, ?string $heard, ?string $language, bool $confirmed, bool $contradicted): void
    {
        $utils = new LanguageUtils();
        $finder = new UndeterminedLanguageFinder(new TrackLanguageNormalizer($utils), $utils, new TrackRoleDetector());
        $answers = self::find($tracks, $original, $managers, $name);
        $last = end($answers);
        self::assertInstanceOf(UndeterminedLanguage::class, $last);
        $answer = $finder->withHeard($last, $heard === null ? HeardLanguage::nothing('none of 3 stretches of the track held enough speech') : HeardLanguage::heard($heard, [$heard, $heard]));

        self::assertSame([$language, $confirmed, $contradicted, $heard, true], [$answer->language, $answer->confirmed, $answer->contradicted, $answer->heard, $answer->listened]);
        self::assertSame($heard !== null && $contradicted, $answer->disagrees());
    }
}
