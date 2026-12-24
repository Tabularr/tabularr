<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageEvidence;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextLanguageDetectorTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../../../../../Fixtures/LanguageDetection/La Casa del Puerto (2020).fr.srt';

    private const string DIALOGUE = __DIR__ . '/../../../../../Fixtures/LanguageDetection/Dialogue';

    /** Croatian and Bosnian need a longer text to be told from each other. */
    private const array NOT_SURE_AT_TWENTY_LINES = ['bs', 'hr'];

    private TextLanguageDetector $detector;

    protected function setUp(): void
    {
        $this->detector = new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary());
    }

    /**
     * A few lines of dialogue per language, written for this test.
     *
     * Close neighbors sit side by side, because telling them apart is what the word lists
     * are shaped for.
     *
     * @return array<string, array{string, string}>
     */
    public static function dialogueProvider(): array
    {
        return [
            'English' => ['EN', "Where were you last night? I called you three times.\nI was at my sister's place, I told you.\nDon't lie to me. She said she didn't see you."],
            'Spanish' => ['ES', "¿Qué estás haciendo aquí? No lo sé, pero tenemos que irnos ahora.\nMira, yo no quiero problemas con tu hermano.\nEstá bien, vamos a la casa y hablamos con ella."],
            'Portuguese' => ['PT', "O que você está fazendo aqui? Eu não sei, mas temos que ir agora.\nOlha, eu não quero problemas com o seu irmão.\nTá bom, vamos para casa e falamos com ela."],
            'Galician' => ['GL', "Que fas aquí? Non o sei, pero temos que marchar xa.\nMira, eu non quero problemas co teu irmán.\nVale, imos á casa e falamos con ela."],
            'Catalan' => ['CA', "Què fas aquí? No ho sé, però hem de marxar ara.\nMira, jo no vull problemes amb el teu germà.\nD'acord, anem a casa i parlem amb ella."],
            'French' => ['FR', "Qu'est-ce que tu fais ici ? Je ne sais pas, mais on doit partir maintenant.\nÉcoute, je ne veux pas de problèmes avec ton frère.\nBon, on rentre à la maison et on lui parle."],
            'Italian' => ['IT', "Che cosa fai qui? Non lo so, ma dobbiamo andare adesso.\nSenti, io non voglio problemi con tuo fratello.\nVa bene, andiamo a casa e parliamo con lei."],
            'Romanian' => ['RO', "Ce faci aici? Nu știu, dar trebuie să plecăm acum.\nAscultă, eu nu vreau probleme cu fratele tău.\nBine, mergem acasă și vorbim cu ea."],
            'German' => ['DE', "Was machst du hier? Ich weiß es nicht, aber wir müssen jetzt gehen.\nHör zu, ich will keinen Ärger mit deinem Bruder.\nGut, wir fahren nach Hause und reden mit ihr."],
            'Dutch' => ['NL', "Wat doe je hier? Ik weet het niet, maar we moeten nu gaan.\nLuister, ik wil geen problemen met je broer.\nGoed, we gaan naar huis en praten met haar."],
            'Swedish' => ['SV', "Vad gör du här? Jag vet inte, men vi måste gå nu.\nHör här, jag vill inte ha problem med din bror.\nOkej, vi åker hem och pratar med henne."],
            'Danish' => ['DA', "Hvad laver du her? Jeg ved det ikke, men vi skal gå nu.\nHør her, jeg vil ikke have problemer med din bror.\nOkay, vi tager hjem og taler med hende om det."],
            'Norwegian' => ['NB', "Hva gjør du her? Jeg vet ikke, men vi må dra nå.\nHør her, jeg vil ikke ha problemer med broren din.\nGreit, vi drar hjem og snakker med henne om det."],
            'Finnish' => ['FI', "Mitä sinä teet täällä? En tiedä, mutta meidän täytyy lähteä nyt.\nKuuntele, minä en halua ongelmia veljesi kanssa.\nHyvä on, mennään kotiin ja puhutaan hänen kanssaan."],
            'Polish' => ['PL', "Co ty tu robisz? Nie wiem, ale musimy już iść.\nSłuchaj, ja nie chcę problemów z twoim bratem.\nDobrze, jedziemy do domu i porozmawiamy z nią."],
            'Czech' => ['CS', "Co tady děláš? Já nevím, ale musíme už jít.\nPoslouchej, já nechci problémy s tvým bratrem.\nDobře, jedeme domů a promluvíme si s ní."],
            'Slovak' => ['SK', "Čo tu robíš? Ja neviem, ale musíme už ísť.\nPočúvaj, ja nechcem problémy s tvojím bratom.\nDobre, ideme domov a porozprávame sa s ňou."],
            'Hungarian' => ['HU', "Mit csinálsz itt? Nem tudom, de most mennünk kell.\nFigyelj, én nem akarok bajt a bátyáddal.\nJó, hazamegyünk és beszélünk vele."],
            'Turkish' => ['TR', "Burada ne yapıyorsun? Bilmiyorum ama şimdi gitmemiz lazım.\nBak, ben senin kardeşinle sorun istemiyorum.\nTamam, eve gidip onunla konuşalım."],
            'Indonesian' => ['ID', "Kamu sedang apa di sini? Aku tidak tahu, tapi kita harus pergi sekarang.\nDengar, aku tidak mau ada masalah dengan kakakmu.\nBaiklah, kita pulang dan bicara dengan dia."],
            'Malay' => ['MS', "Awak buat apa di sini? Saya tak tahu, tapi kita mesti pergi sekarang.\nDengar, saya tak nak ada masalah dengan abang awak.\nBaiklah, kita balik dan cakap dengan dia."],
            'Vietnamese' => ['VI', "Em đang làm gì ở đây? Anh không biết, nhưng chúng ta phải đi ngay.\nNghe này, anh không muốn có chuyện với anh trai em.\nĐược rồi, chúng ta về nhà và nói chuyện với cô ấy."],
            'Croatian' => ['HR', "Što radiš ovdje? Ne znam, ali moramo ići sada.\nSlušaj, ja ne želim probleme s tvojim bratom.\nDobro, idemo kući i razgovarat ćemo s njom."],
            'Serbian' => ['SR', "Šta radiš ovde? Ne znam, ali moramo da idemo sada.\nSlušaj, ja ne želim probleme sa tvojim bratom.\nDobro, idemo kući i razgovaraćemo sa njom."],
            'Russian' => ['RU', "Что ты здесь делаешь? Я не знаю, но нам надо идти сейчас.\nПослушай, я не хочу проблем с твоим братом.\nХорошо, поедем домой и поговорим с ней."],
            'Ukrainian' => ['UK', "Що ти тут робиш? Я не знаю, але нам треба йти зараз.\nПослухай, я не хочу проблем з твоїм братом.\nДобре, поїдемо додому і поговоримо з нею."],
            'Bulgarian' => ['BG', "Какво правиш тук? Не знам, но трябва да тръгваме сега.\nСлушай, аз не искам проблеми с брат ти.\nДобре, отиваме си вкъщи и ще говорим с нея."],
            'Greek' => ['EL', "Τι κάνεις εδώ; Δεν ξέρω, αλλά πρέπει να φύγουμε τώρα.\nΆκου, δεν θέλω προβλήματα με τον αδερφό σου."],
            'Hebrew' => ['HE', "מה אתה עושה כאן? אני לא יודע, אבל אנחנו חייבים ללכת עכשיו.\nתקשיב, אני לא רוצה בעיות עם אח שלך."],
            'Arabic' => ['AR', "ماذا تفعل هنا؟ لا أعرف، لكن يجب أن نذهب الآن.\nاسمع، أنا لا أريد مشاكل مع أخيك.\nحسنا، هيا إلى البيت لنتحدث معها."],
            'Persian' => ['FA', "اینجا چی کار می‌کنی؟ نمی‌دونم، ولی باید الان بریم.\nگوش کن، من نمی‌خوام با برادرت مشکلی داشته باشم.\nباشه، بریم خونه و با اون حرف بزنیم."],
            'Hindi' => ['HI', "तुम यहाँ क्या कर रहे हो? मुझे नहीं पता, लेकिन हमें अब जाना है।\nसुनो, मैं तुम्हारे भाई से कोई झगड़ा नहीं चाहता।"],
            'Thai' => ['TH', "คุณมาทำอะไรที่นี่ ฉันไม่รู้ แต่เราต้องไปเดี๋ยวนี้\nฟังนะ ฉันไม่อยากมีปัญหากับพี่ชายของคุณ"],
            'Korean' => ['KO', "여기서 뭐 하고 있어? 모르겠어, 하지만 우리 지금 가야 해.\n들어 봐, 나는 네 형이랑 문제 생기고 싶지 않아."],
            'Japanese' => ['JA', "ここで何をしているの？わからないけど、今すぐ行かなきゃ。\nねえ、お兄さんと揉めたくないの。"],
            'Chinese' => ['ZH', "你在这里做什么？我不知道，但是我们现在必须走了。\n听着，我不想和你哥哥有麻烦。"],
        ];
    }

    #[DataProvider('dialogueProvider')]
    public function testReadsTheLanguageOfShortDialogue(string $expected, string $text): void
    {
        $detection = $this->detector->detect($text);

        self::assertSame($expected, $detection->language);
    }

    public function testASpanishFileTaggedFrenchReadsAsSpanishWithHighConfidence(): void
    {
        $claimed = (new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())))->resolve(basename(self::FIXTURE));

        $detection = $this->detector->detect(implode("\n", array_map(static fn($line): string => $line->getText(), $this->subtitleFile(self::FIXTURE)->getLines())));

        self::assertSame('FR', $claimed);
        self::assertSame('ES', $detection->language);
        self::assertTrue($detection->isReliable(), 'confidence ' . $detection->confidence);
        self::assertSame(LanguageEvidence::Sufficient, $detection->evidence);
        self::assertFalse($detection->agreesWith($claimed));
    }

    /**
     * Serbian has a Latin and a Cyrillic list, and Latin text is judged by the Latin tally.
     *
     * Judged by the Cyrillic tally it holds no words and reads as too short at confidence 0. Its
     * spelling tells it from Croatian, as `ovde` and `vreme` do beside `ovdje` and `vrijeme`.
     */
    public function testSerbianInLatinLettersIsJudgedByTheLatinTally(): void
    {
        $text = <<<'TEXT'
            Šta radiš ovde u ovo vreme? Mislio sam da si kod kuće.
            Nisam mogao da spavam, pa sam izašao malo da prošetam.
            Ko ti je rekao da me čekaš ovde? Niko, samo sam znao.
            Gde si bio celu noć? Tražio sam te svuda po gradu.
            Bio sam kod Marka. On uvek zna šta treba da se uradi.
            Ne verujem mu. Nikad mu nisam verovao, znaš to dobro.
            Možda imaš pravo, ali sada nemamo nikog drugog.
            Hoću da idemo odmah. Ne želim da ostanem ovde ni minut.
            Dobro, idemo. Ali prvo moram da nađem ključeve od kola.
            Šta će biti sa decom ako nas uhvate? Ko će da ih čuva?
            Niko nas neće uhvatiti. Obećavam ti, sve će biti u redu.
            Uvek to kažeš, a onda sve bude još gore nego pre.
            Hvala ti što si došao. Nisam znao kome drugom da se javim.
            Nema na čemu. Za tebe bih uradio sve, i ti to znaš.
            TEXT;

        $detection = $this->detector->detect($text);

        self::assertSame('SR', $detection->language);
        self::assertSame('HR', $detection->runnerUp);
        self::assertTrue($detection->isReliable(), 'confidence ' . $detection->confidence);
    }

    /** A listed language, a script-only language and a tag that agrees through a group are readable. */
    public function testCanReadTheLanguagesItAnswersFor(): void
    {
        foreach (['EN', 'es', 'JA', 'ZH', 'EL', 'BS', 'NO', 'NN', 'IW', 'SW', 'UR', 'YI'] as $tag) {
            self::assertTrue($this->detector->canRead($tag), $tag);
        }
        foreach (['ZU', 'SU', 'XX', ''] as $tag) {
            self::assertFalse($this->detector->canRead($tag), $tag);
        }
    }

    public function testAShortTextReportsLowConfidenceRatherThanAGuess(): void
    {
        $detection = $this->detector->detect("Okay.\nNo.");

        self::assertFalse($detection->isReliable());
        self::assertSame(LanguageEvidence::TooShort, $detection->evidence);
    }

    public function testATextWithNoLettersIsUndetermined(): void
    {
        $detection = $this->detector->detect("12:04\n♪ la la la ♪\n[door slams]");

        self::assertNull($detection->language);
        self::assertSame(0.0, $detection->confidence);
    }

    public function testADualLanguageSubtitleReadsAsMixed(): void
    {
        $lines = [];
        foreach (file(self::FIXTURE, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\d+$|-->|^$/', $line) !== 1) {
                $lines[] = $line;
                $lines[] = '我不知道你在说什么，我们明天再谈吧。';
            }
        }

        $detection = $this->detector->detect(implode("\n", $lines));

        self::assertFalse($detection->isReliable());
        self::assertSame(LanguageEvidence::Mixed, $detection->evidence);
        self::assertEqualsCanonicalizing(['ES', 'ZH'], [$detection->language, $detection->runnerUp]);
    }

    public function testEnglishAndSpanishLinesInOneScriptReadAsMixed(): void
    {
        $english = "Where were you last night? I called you three times.\nI was at my sister's place, I told you.\n"
            . "Don't lie to me. She said she didn't see you there.\nFine, I was at the harbor with him.\n";
        $lines = [];
        foreach (file(self::FIXTURE, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\d+$|-->|^$/', $line) !== 1) {
                $lines[] = $line;
            }
        }

        $detection = $this->detector->detect(implode("\n", $lines) . "\n" . str_repeat($english, 12));

        self::assertFalse($detection->isReliable());
        self::assertSame(LanguageEvidence::Mixed, $detection->evidence);
        self::assertEqualsCanonicalizing(['ES', 'EN'], [$detection->language, $detection->runnerUp]);
    }

    public function testTagsSoundDescriptionsAndLyricsDoNotCount(): void
    {
        $plain = $this->detector->detect(file_get_contents(self::FIXTURE) ?: '');
        $decorated = $this->detector->detect(
            "{\\an8}<i>♪ Yeah, baby, tonight we ride ♪</i>\n[DOOR CREAKS]\n(SIRENS WAILING)\n"
            . (file_get_contents(self::FIXTURE) ?: ''),
        );

        self::assertSame('ES', $decorated->language);
        self::assertSame($plain->confidence, $decorated->confidence);
    }

    public function testHanWithKanaReadsAsJapaneseAndHanAloneAsChinese(): void
    {
        self::assertSame('JA', $this->detector->detect('私は学生です。東京に住んでいます。')->language);
        self::assertSame('ZH', $this->detector->detect('我是学生。我住在北京。')->language);
    }

    public function testAnApostropheWordSplitsIntoItsElidedPrefix(): void
    {
        // No whole word here is listed. Only the prefixes `l'`, `d'` and `qu'` are.
        $detection = $this->detector->detect("l'homme d'affaires qu'elle aime, l'ami d'hier");

        self::assertSame('FR', $detection->language);
        self::assertSame('CA', $detection->runnerUp);
    }

    public function testTheWordAfterAnElisionCountsToo(): void
    {
        // Italian lists `il` and neither whole word, so it is the runner-up only through the suffix.
        $detection = $this->detector->detect("lorsqu'il puisqu'il");

        self::assertSame('FR', $detection->language);
        self::assertSame('IT', $detection->runnerUp);
    }

    /**
     * Danish leads on the weighted words, because `av` is Swedish as well as Norwegian.
     * On the words only one of the two lists, Norwegian has four and Danish two.
     */
    public function testTheTwoLeadersOfOneScriptAreDecidedByTheWordsOnlyOneLists(): void
    {
        $detection = $this->detector->detect('hvad noget av av av av ikke');

        self::assertSame('NB', $detection->language);
        self::assertSame('DA', $detection->runnerUp);
        self::assertSame(0.5, $detection->runnerUpRatio);
    }

    public function testTheOrderOfTheLinesDoesNotMatter(): void
    {
        $greek = 'Τι κάνεις εδώ; Δεν ξέρω.';
        $english = "Where were you last night? I called you three times.
I was at my sister's place, I told you.";

        $greekFirst = $this->detector->detect($greek . "
" . $english);
        $englishFirst = $this->detector->detect($english . "
" . $greek);

        self::assertSame('EN', $greekFirst->language);
        self::assertSame($englishFirst->confidence, $greekFirst->confidence);
        self::assertSame($englishFirst->evidence, $greekFirst->evidence);
    }

    public function testTheRunnerUpRatioOfAnotherScriptIsItsShareOfTheText(): void
    {
        $detection = $this->detector->detect("ΑΒΓΔΕΖΗΘΙΚ\nאבגדה");

        self::assertSame('EL', $detection->language);
        self::assertSame('HE', $detection->runnerUp);
        self::assertSame(0.5, $detection->runnerUpRatio);
    }

    public function testUpperCaseTextInAnyScriptReadsLikeLowerCase(): void
    {
        $lower = 'я не знаю, что это такое. ты где был? мне надо идти домой.';

        self::assertSame(
            $this->detector->detect($lower)->confidence,
            $this->detector->detect(mb_strtoupper($lower))->confidence,
        );
        self::assertSame('RU', $this->detector->detect(mb_strtoupper($lower))->language);
    }

    public function testDecomposedLettersReadLikeComposedOnes(): void
    {
        $composed = "Anh không biết, nhưng chúng ta phải đi ngay.\nĐược rồi, về nhà và nói chuyện với cô ấy.";
        $decomposed = \Normalizer::normalize($composed, \Normalizer::FORM_D) ?: '';

        self::assertNotSame($composed, $decomposed);
        self::assertSame(
            $this->detector->detect($composed)->confidence,
            $this->detector->detect($decomposed)->confidence,
        );
    }

    public function testArabicVowelMarksAndHamzaSpellingsReadAlike(): void
    {
        $plain = 'انا لا اعرف ماذا تريد. هل انت هنا الان؟ لكن يجب ان نذهب.';
        $marked = 'أَنَا لَا أَعْرِفُ مَاذَا تُرِيدُ. هَلْ أَنْتَ هُنَا الآنَ؟ لَكِنْ يَجِبُ أَنْ نَذْهَبَ.';

        self::assertSame('AR', $this->detector->detect($marked)->language);
        self::assertSame(
            $this->detector->detect($plain)->confidence,
            $this->detector->detect($marked)->confidence,
        );
    }

    public function testKanaAloneReadAsJapaneseAndAStrayKanaLeavesChineseChinese(): void
    {
        self::assertSame('JA', $this->detector->detect('ひらがなだけのぶんです')->language);
        self::assertSame('ZH', $this->detector->detect('我是学生，我住在北京，我每天坐地铁去学校の')->language);
    }

    public function testAFewRepeatedWordsOfOneListDoNotMakeTheLanguage(): void
    {
        // Samoan repeats `o`, `le`, `a`, `ma`, and `i`, which the Italian list holds.
        $text = str_repeat("O le a lau mea e fai iinei? Ou te le iloa, ae tatau ona tatou o nei.\n"
            . "Faalogo mai, ou te le manao i se faafitauli ma lou uso.\nLelei, tatou o i le fale ma talanoa ma ia.\n", 10);

        $detection = $this->detector->detect($text);

        self::assertSame(LanguageEvidence::Unrecognized, $detection->evidence);
        self::assertSame(0.0, $detection->confidence);
    }

    public function testRomanianReadsTheSameWithCedillaOrCommaLetters(): void
    {
        $comma = "Eu nu știu ce să fac acum, dar trebuie să plecăm.\nȚi-am spus că este bine așa.";
        $cedilla = strtr($comma, ['ș' => 'ş', 'ț' => 'ţ', 'Ț' => 'Ţ']);

        self::assertSame(
            $this->detector->detect($comma)->confidence,
            $this->detector->detect($cedilla)->confidence,
        );
    }

    /** @return iterable<string, array{string, string, bool}> the file, what it reads as, and whether that is sure */
    public static function twentyLineProvider(): iterable
    {
        foreach (glob(self::DIALOGUE . '/*.txt') ?: [] as $path) {
            $name = basename($path, '.txt');
            // Cantonese has no two-letter code of its own, and Tabularr reads its `yue` tag as Chinese.
            yield $name => [$path, $name === 'yue' ? 'ZH' : strtoupper(explode('-', $name)[0]), !in_array($name, self::NOT_SURE_AT_TWENTY_LINES, true)];
        }
    }

    /** One scene of about twenty lines in each language, written for this test and not used to choose words. */
    #[DataProvider('twentyLineProvider')]
    public function testReadsTwentyLinesOfDialogueAndIsSureWhereItCanBe(string $path, string $expected, bool $sure): void
    {
        $detection = $this->detector->detect((string) file_get_contents($path));

        self::assertSame($expected, $detection->language);
        self::assertSame($sure, $detection->isReliable(), 'confidence ' . $detection->confidence . ', ' . $detection->evidence->value);
    }

    public function testEveryListHasADialogueOfItsOwn(): void
    {
        foreach ((new LanguageVocabulary())->lists() as $list) {
            $name = match ($list['key']) {
                'SR_CYRL' => 'sr-cyrl',
                'KU_ARAB' => 'ku-arab',
                'UZ_CYRL' => 'uz-cyrl',
                default => strtolower($list['key']),
            };
            self::assertFileExists(self::DIALOGUE . '/' . $name . '.txt');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unlistedProvider(): iterable
    {
        foreach (glob(self::DIALOGUE . '/Unlisted/*.txt') ?: [] as $path) {
            yield basename($path, '.txt') => [$path];
        }
    }

    /** However long the text is, a language with no list is never surely another one. */
    #[DataProvider('unlistedProvider')]
    public function testALanguageWithoutAListIsNeverSurelyItsNeighbor(string $path): void
    {
        $text = (string) file_get_contents($path);
        foreach ([1, 5, 40] as $times) {
            $detection = $this->detector->detect(str_repeat($text, $times));

            self::assertFalse($detection->isReliable(), "$times times reads as {$detection->language} at {$detection->confidence}");
        }
    }

    /** A subtitle of 200 lines in Bosnian says `šta` and `ko` often enough to be told from Croatian. */
    public function testBosnianIsToldFromCroatianBySpellingAndWords(): void
    {
        $bosnian = (string) file_get_contents(self::DIALOGUE . '/bs.txt');

        $detection = $this->detector->detect(str_repeat($bosnian, 5));

        self::assertSame('BS', $detection->language);
        self::assertTrue($detection->isReliable(), 'confidence ' . $detection->confidence);
        self::assertTrue($detection->agreesWith('SR'), 'Serbian is also written with ije.');
        self::assertFalse($detection->agreesWith('HR'));
    }

    /** Croatian without one word that only Croatian picks could be Bosnian, so it is not sure. */
    public function testTextThatCouldBeCroatianOrBosnianIsNotSure(): void
    {
        $text = str_repeat("Gdje je bilo dijete prije dva dana?\nVidjela sam ga ovdje, ali nemam vremena.\nUvijek je lijepo vrijeme kad smo na moru.\nMorate mi vjerovati, nije tako loše.\n", 15);

        $detection = $this->detector->detect($text);

        self::assertFalse($detection->isReliable());
        self::assertSame(LanguageEvidence::Close, $detection->evidence);
    }

    private function subtitleFile(string $path): SubtitleFile
    {
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());
        $blocks = preg_split('/\n\n+/', trim(file_get_contents($path) ?: '')) ?: [];
        foreach ($blocks as $index => $block) {
            $line = new SubtitleLine(new SubtitleCleanerLineData());
            $line->setIndex($index + 1);
            $line->setText(implode("\n", array_slice(explode("\n", $block), 2)));
            $file->addLine($line);
        }

        return $file;
    }
}
