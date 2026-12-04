<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Matching;

use App\MetadataProvider\Matching\MatchQueryForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The other ways the matcher writes a name that found nothing as written. */
final class MatchQueryFormTest extends TestCase
{
    /** @return iterable<string, array{MatchQueryForm, string, ?string}> */
    public static function names(): iterable
    {
        yield 'release tags cut at each end' => [MatchQueryForm::ReleaseTags, '[YTS MX] Angels Egg [1080p]', 'Angels Egg'];
        yield 'two leading release tags' => [MatchQueryForm::ReleaseTags, '[SubsPlease] [Batch] Frieren', 'Frieren'];
        yield 'a bracketed year stays' => [MatchQueryForm::ReleaseTags, 'Angels Egg [1985]', null];
        yield 'a bracket inside the name stays' => [MatchQueryForm::ReleaseTags, 'Mission [Impossible] Rogue Nation', null];
        yield 'a name that is one bracket leaves nothing' => [MatchQueryForm::ReleaseTags, '[REC]', null];
        yield 'the name before AKA' => [MatchQueryForm::AkaBefore, 'Angels Egg AKA Tenshi no Tamago', 'Angels Egg'];
        yield 'the name after AKA' => [MatchQueryForm::AkaAfter, 'Angels Egg AKA Tenshi no Tamago', 'Tenshi no Tamago'];
        yield 'aka in lower case' => [MatchQueryForm::AkaAfter, 'Angels Egg aka Tenshi no Tamago', 'Tenshi no Tamago'];
        yield 'aka inside a word stays' => [MatchQueryForm::AkaBefore, 'Akame ga Kill', null];
        yield 'aka as the first word stays' => [MatchQueryForm::AkaAfter, 'Aka Akasaka', null];
        yield 'country tag cut' => [MatchQueryForm::CountryTag, 'Chosen (CN)', 'Chosen'];
        yield 'no country tag' => [MatchQueryForm::CountryTag, 'Chosen', null];
        yield 'a longer tag stays' => [MatchQueryForm::CountryTag, 'Doctor Who (2005)', null];
        yield 'punctuation as spaces' => [MatchQueryForm::Punctuation, "Healin' Good_PreCure", "Healin' Good PreCure"];
        yield 'no punctuation' => [MatchQueryForm::Punctuation, 'Sembreak', null];
        yield 'dash subtitle cut' => [MatchQueryForm::DashSubtitle, 'Concrete Revolutio - Superhuman Phantasmagoria', 'Concrete Revolutio'];
        yield 'a hyphen is no dash subtitle' => [MatchQueryForm::DashSubtitle, 'Spider-Man', null];
        yield 'as written' => [MatchQueryForm::AsWritten, ' Heat ', 'Heat'];
        yield 'and as ampersand' => [MatchQueryForm::Ampersand, 'Shake Rattle and Roll', 'Shake Rattle & Roll'];
        yield 'ampersand as and' => [MatchQueryForm::Ampersand, 'Tom & Jerry', 'Tom and Jerry'];
        yield 'and inside a word stays' => [MatchQueryForm::Ampersand, 'Andy Andrews', null];
        yield 'first words' => [MatchQueryForm::FirstWords, 'Rascal Does Not Dream of Bunny Girl Senpai', 'Rascal Does Not Dream'];
        yield 'first words leave apostrophe words out' => [MatchQueryForm::FirstWords, "I'm Standing on a Million Lives", 'Standing on a Million'];
        yield 'first words of a short name' => [MatchQueryForm::FirstWords, "E's Otherwise", 'Otherwise'];
        yield 'first words read punctuation as spaces' => [MatchQueryForm::FirstWords, 'Fate/Grand Order - Absolute Demonic Front', 'Fate Grand Order Absolute'];
        yield 'a short name is the punctuation form' => [MatchQueryForm::FirstWords, 'How Heavy, Really?', null];
        yield 'a name of apostrophe words leaves nothing' => [MatchQueryForm::FirstWords, "Ain't Isn't", null];
    }

    #[DataProvider('names')]
    public function testEachFormWritesTheNameOrLeavesItToTheOthers(MatchQueryForm $form, string $name, ?string $expected): void
    {
        self::assertSame($expected, $form->apply($name));
    }

    public function testOnlyTheFormsThatDropWordsAreScoredByTheNameAsWritten(): void
    {
        self::assertFalse(MatchQueryForm::DashSubtitle->scoresAsSearched());
        self::assertFalse(MatchQueryForm::FirstWords->scoresAsSearched());
        self::assertTrue(MatchQueryForm::CountryTag->scoresAsSearched());
        self::assertTrue(MatchQueryForm::ReleaseTags->scoresAsSearched());
        self::assertTrue(MatchQueryForm::AkaBefore->scoresAsSearched());
        self::assertTrue(MatchQueryForm::AkaAfter->scoresAsSearched());
        self::assertTrue(MatchQueryForm::Ampersand->scoresAsSearched());
        self::assertSame([MatchQueryForm::ReleaseTags, MatchQueryForm::AkaBefore, MatchQueryForm::AkaAfter, MatchQueryForm::CountryTag, MatchQueryForm::Punctuation, MatchQueryForm::DashSubtitle, MatchQueryForm::Ampersand], MatchQueryForm::retries());
    }
}
