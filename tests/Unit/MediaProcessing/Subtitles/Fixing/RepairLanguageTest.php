<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * Repair Text Errors makes the OCR repairs of the language a subtitle's text reads as, as the New
 * Subtitles page reads it, and of the language its name says where the text is too short to tell.
 * A subtitle whose language neither tells gets none, so a French repair never reaches English text
 * and an English one never reaches French.
 */
#[AllowMockObjectsWithoutExpectations]
final class RepairLanguageTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>, string, string}> */
    public static function subtitles(): iterable
    {
        yield 'French text named English gets the French repairs' => ['Movie.en.srt', self::FRENCH, 'll est là, je te le dis.', 'Il est là, je te le dis.'];
        yield 'French text named English gets no English repair' => ['Movie.en.srt', self::FRENCH, "Je I'ai vu, et i'm sure.", "Je l'ai vu, et i'm sure."];
        yield 'English text named French gets the English repairs' => ['Movie.fr.srt', self::ENGLISH, "Wait, l'm coming with you.", "Wait, I'm coming with you."];
        yield 'Swedish text with no name gets the Swedish repairs' => ['Movie.srt', self::SWEDISH, 'SOm du vill, det gör jag.', 'Som du vill, det gör jag.'];
        yield 'a short subtitle named French gets the French repairs' => ['Movie.fr.srt', [], 'Ily a un problème.', 'Il y a un problème.'];
        yield 'a short subtitle named English gets the English repairs' => ['Movie.en.srt', [], "Wait, l'm coming.", "Wait, I'm coming."];
        yield 'a short subtitle with no name gets no repair' => ['Movie.srt', [], "Wait, l'm coming.", "Wait, l'm coming."];
    }

    /** @param list<string> $dialogue */
    #[DataProvider('subtitles')]
    public function testTheRepairsAreThoseOfTheLanguageTheSubtitleReadsAs(string $name, array $dialogue, string $line, string $expected): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));
        $preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        $text = "1\n00:00:01,000 --> 00:00:04,000\n" . $line . "\n\n";
        foreach ($dialogue as $i => $row) {
            $second = 10 + 4 * $i;
            $text .= ($i + 2) . "\n00:00:" . $second . ",000 --> 00:00:" . ($second + 3) . ",000\n" . $row . "\n\n";
        }

        $result = $preview->fromText($text, $name, ['clean_first' => false]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString("\n" . $expected . "\n", $result->getValue()['afterText']);
    }

    /** French dialogue written for this test, long enough for the detector to name the language. */
    private const array FRENCH = [
        'Je ne sais pas ce que je dois faire maintenant.', 'Est-ce que tu peux m\'aider avec tout cela ?', 'C\'est très important pour nous.',
        'Où sont ton frère et ta sœur ?', 'Nous devons partir avant qu\'il soit trop tard.', 'Il ne m\'a jamais dit la vérité.',
        'Pourquoi as-tu si peur d\'eux ?', 'Demain matin nous irons en ville.', 'Tout ira bien, je te le promets.',
        'Je ne veux plus en parler.', 'Elle était ici hier soir avec lui.', 'S\'il te plaît, dis-moi ce qui s\'est passé.',
    ];

    /** Swedish dialogue written for this test, long enough for the detector to name the language. */
    private const array SWEDISH = [
        'Jag vet inte vad jag ska göra nu.', 'Kan du hjälpa mig med allt det här?', 'Det här är mycket viktigt för oss.',
        'Var är din bror och din syster?', 'Vi måste gå innan det är för sent.', 'Han har aldrig berättat sanningen för mig.',
        'Varför är du så rädd för dem?', 'I morgon bitti åker vi till staden.', 'Allt kommer att bli bra, jag lovar.',
        'Jag vill inte prata om det längre.', 'Hon var här i går kväll med honom.', 'Snälla, berätta vad som hände där.',
    ];

    /** English dialogue written for this test, long enough for the detector to name the language. */
    private const array ENGLISH = [
        'I do not know what to do now.', 'Can you help me with all of this?', 'This is very important to us.',
        'Where are your brother and your sister?', 'We have to go before it is too late.', 'He never told me the truth.',
        'Why are you so afraid of them?', 'Tomorrow morning we will drive to the city.', 'Everything will be fine, I promise.',
        'I do not want to talk about it anymore.', 'She was here last night with him.', 'Please tell me what happened there.',
    ];
}
