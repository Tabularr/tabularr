<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The language a subtitle's file name claims.
 *
 * The answer gates the cleaner, so a wrong "not English" silently stops a file being
 * cleaned and a wrong "English" hands a foreign subtitle to the English ad profile. Both
 * directions are pinned here.
 */
final class SubtitleLanguageFromNameTest extends TestCase
{
    private SubtitleLanguageFromName $language;

    protected function setUp(): void
    {
        $this->language = new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils()));
    }

    /** @param list<string> $languages */
    #[DataProvider('selectedLanguages')]
    public function testSelectedLanguagesMatchNamesAndAliases(string $name, array $languages, bool $expected): void
    {
        self::assertSame($expected, $this->language->matchesLanguages($name, $languages));
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function selectedLanguages(): iterable
    {
        yield 'English alias' => ['Show.eng.srt', ['en'], true];
        yield 'Spanish alias' => ['Show.es.srt', ['spa'], true];
        yield 'French alias' => ['Show.fra.srt', ['FR'], true];
        yield 'excluded language' => ['Show.fr.srt', ['en', 'eng', 'und'], false];
        yield 'untagged selected' => ['Show.srt', ['und'], true];
        yield 'untagged excluded' => ['Show.srt', ['en'], false];
        yield 'und track selected' => ['Show_track4_[und].srt', ['und'], true];
        yield 'und track excluded' => ['Show_track4_[und].srt', ['es'], false];
        yield 'embedded Spanish alias' => ['Show_track4_[spa].srt', ['es'], true];
        yield 'blank allows tagged' => ['Show.fr.srt', [], true];
        yield 'blank allows untagged' => ['Show.srt', [], true];
        yield 'unknown selection matches nothing' => ['Show.en.srt', ['invalid'], false];
        yield 'a base code covers a region' => ['Show.pt-BR.srt', ['pt'], true];
        yield 'a region matches itself' => ['Show.pt-BR.srt', ['pt-BR'], true];
        yield 'a region does not cover the base' => ['Show.pt.srt', ['pt-BR'], false];
        yield 'a region does not cover another region' => ['Show.en-GB.srt', ['en-US'], false];
        yield 'a regional track matches its region' => ['Show_track4_[en-US].srt', ['en-US'], true];
        yield 'a regional track is its base language' => ['Show_track4_[en-GB].srt', ['en'], true];
        yield 'a regional track is not another region' => ['Show_track4_[en-GB].srt', ['en-US'], false];
        yield 'a track tagged ice is Icelandic' => ['Show_track4_[ice].srt', ['is'], true];
        yield 'a title that ends in ice claims no language' => ['Black.Ice.srt', ['is'], false];
        yield 'a title that ends in ice is undetermined' => ['Black.Ice.srt', ['und'], true];
        yield 'a Middle English track is not English' => ['Show_track4_[enm].srt', ['en'], false];
        yield 'a Middle English track is not undetermined' => ['Show_track4_[enm].srt', ['en', 'und'], false];
        yield 'a Middle English track is Middle English' => ['Show_track4_[enm].srt', ['en', 'enm', 'und'], true];
        yield 'a Middle English sidecar is Middle English' => ['Show.enm.srt', ['enm'], true];
        yield 'a Middle English sidecar is not English' => ['Show.enm.srt', ['en'], false];
    }

    #[DataProvider('names')]
    public function testTheNameIsReadForItsLanguage(string $baseName, ?string $expected): void
    {
        self::assertSame($expected, $this->language->resolve($baseName));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function names(): iterable
    {
        yield 'an extracted track' => ['.Show S01E01_track4_[eng].srt', 'EN'];
        yield 'an extracted track in another language' => ['.Show S01E01_track5_[hrv].srt', 'HR'];
        yield 'an extracted track with no language' => ['.Show S01E01_track4_[].srt', null];
        yield 'an extracted track marked undetermined' => ['.Show S01E01_track4_[und].srt', null];

        yield 'an extracted track tagged ice' => ['.Show S01E01_track4_[ice].srt', 'IS'];
        yield 'a title that ends in ice' => ['Black.Ice.srt', null];
        yield 'a title that ends in ice before its language' => ['Black.Ice.en.srt', 'EN'];
        yield 'an Icelandic sidecar' => ['Black.Ice.isl.srt', 'IS'];
        yield 'a two-letter sidecar' => ['Show - S01E01.en.srt', 'EN'];
        yield 'a three-letter sidecar' => ['Show - S01E01.eng.srt', 'EN'];
        yield 'a regional sidecar' => ['Movie (2019).pt-BR.srt', 'PT'];
        yield 'a foreign sidecar' => ['Movie (2019).hr.srt', 'HR'];
        yield 'an uppercase tag' => ['Movie (2019).ES.srt', 'ES'];

        yield 'a language behind a sub-label' => ['Movie (2019).en.forced.srt', 'EN'];
        yield 'a language behind two sub-labels' => ['Movie (2019).es.forced.sdh.srt', 'ES'];
        yield 'a foreign language behind a sub-label' => ['Movie (2019).sl.sdh.srt', 'SL'];
        yield 'a language behind the commentary label' => ['Movie (2019).en.commentary.srt', 'EN'];
        yield 'a language behind a descriptor' => ['Show - S01E01.ja.signs.ass', 'JA'];

        // Reading these as languages would judge a file by an accessibility tag.
        yield 'the hearing-impaired tag alone' => ['Movie (2019).hi.srt', null];
        yield 'the closed-captions tag alone' => ['Movie (2019).cc.srt', null];
        yield 'the forced tag alone' => ['Movie (2019).forced.srt', null];

        yield 'no tag at all' => ['Movie (2019).srt', null];
        yield 'a release tag where a language would sit' => ['Movie.2019.1080p.BluRay.srt', null];
        yield 'an episode number' => ['Show.S01E01.srt', null];

        // The normalizer answers any two-letter token, so a volume number would read as
        // a language if the map were not consulted.
        yield 'a volume number' => ['The Godfather.Part.II.srt', null];
        yield 'an unassigned two-letter code' => ['Movie (2019).xx.srt', null];

        // A dotted title keeps its segments, and the language is still the last one.
        yield 'a dotted title' => ['S.W.A.T.S01E01.es.srt', 'ES'];
        yield 'a title with a full stop' => ['Mr. Robot.en.srt', 'EN'];

        // The first segment is the title. A file named for a language is not tagged.
        yield 'a one-segment name' => ['en.srt', null];

        yield 'an ass sidecar' => ['Movie (2019).ja.ass', 'JA'];
    }

    #[DataProvider('claimedLanguageNames')]
    public function testTheClaimedLanguageIsNamedAsAPersonReadsIt(string $baseName, ?string $expected): void
    {
        self::assertSame($expected, $this->language->languageName($baseName));
    }

    /**
     * A file name that claims Middle English names it, because a message that called such a
     * subtitle undetermined would tell a person its name claims no language.
     *
     * @return iterable<string, array{string, string|null}>
     */
    public static function claimedLanguageNames(): iterable
    {
        yield 'a foreign sidecar' => ['Movie (2019).hr.srt', 'Croatian'];
        yield 'an English track' => ['Show_track4_[eng].srt', 'English'];
        yield 'a Middle English sidecar' => ['Movie (2019).enm.srt', 'Middle English'];
        yield 'a Middle English track' => ['Show_track4_[enm].srt', 'Middle English'];
        yield 'an uppercase Middle English sidecar' => ['Movie (2019).ENM.srt', 'Middle English'];
        yield 'no language' => ['Movie (2019).srt', null];
        yield 'an undetermined track' => ['Show_track4_[und].srt', null];
    }
}
