<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

/**
 * Labeled subtitle cues for checking the shipped cleaning profile.
 *
 * The dialogue is invented and intentionally includes words used by ad credits.
 * Each cue is short enough to resemble one subtitle rather than a paragraph.
 */
final class SubtitleCleanerCorpus
{
    /** @var array<string, list<string>> */
    public const array DIALOGUE = [
        'en' => [
            'Wait for me by the door.',
            'The subtitles disappeared halfway through the film.',
            'The editor corrected the last chapter.',
            'She works as a translator.',
            'Please sync your watch with mine.',
            'There is a rip in your coat.',
            'I need to download the map before we leave.',
            'The caption under the photograph is wrong.',
            'Babel is the name of that tower.',
            'Thamyris sang for the king.',
            'We should check the quality of the water.',
            'I created this drawing for you.',
            'The corrector and the editor disagreed.',
            'Write to me at jane.roe1990@example.com, or call.',
            "It's jane.roe@example.com.",
            'My address... jane.roe@example.com.',
            '♪ Send it to jane@example.com ♪',
            'The haruspex read the omens before the battle.',
            'Ask the haruspex what the birds mean.',
            'Check my mail, I sent the ID this morning.',
        ],
        'hr' => [
            'Gdje su titlovi za ovaj film?',
            'Pogledaj u drugoj ladici.',
            'Ne znam kada se vraća.',
            'Čekaj me ispred kina.',
            'Ovaj prijevod nije potpun.',
        ],
        'sl' => [
            'Podnapisi so izginili sredi filma.',
            'Poglej v nastavitvah.',
            'Danes greva domov peš.',
            'Ne pozabi zapreti vrat.',
            'Kdo je pustil luč prižgano?',
        ],
        'hu' => [
            'Viki, gyere ide!',
            'Viki, siess már!',
            'Egy kis manó lakik az erdőben.',
            'Gyere be, már várunk rád.',
            'Hol hagytad a kulcsot?',
            'A fordító holnap érkezik.',
            'Este még beszélünk róla.',
        ],
        'fr' => [
            'Tu veux un chamallow grillé?',
            'Avec plaisir.',
            'Le traducteur arrive demain.',
            'Je cherche les sous-titres du film.',
            'Le monteur a corrigé la scène.',
            'Attends-moi près de la gare.',
        ],
        'es' => [
            'El editor y el corrector revisaron la copia.',
            'El editor, el corrector y el transcriptor discuten.',
            'No encuentro los subtítulos.',
            'La traducción llegó esta mañana.',
            'Espera un momento, ya vuelvo.',
            'La capitana corrigió el rumbo.',
            '¿Quién dejó la puerta abierta?',
            '¿Recibiste mi invitación a la boda?',
            'Empezamos a recibir invitaciones de todas partes.',
        ],
        'de' => [
            'Die Untertitel fehlen in dieser Szene.',
            'Der Übersetzer kommt morgen.',
            'Warte bitte vor der Tür.',
            'Ich habe den Brief gestern gelesen.',
            'Der Redakteur hat den Text korrigiert.',
        ],
        'it' => [
            'Basta, io me ne vado adesso.',
            'I sottotitoli sono scomparsi.',
            'Il traduttore arriva domani.',
            'Aspetta un momento alla stazione.',
            'Ho corretto il titolo del libro.',
        ],
        'pt' => [
            'As legendas desapareceram.',
            'O tradutor chega amanhã.',
            'Espera por mim na estação.',
            'Ela corrigiu o texto ontem.',
            'Vamos conversar depois do jantar.',
        ],
        'nl' => [
            'De ondertitels zijn verdwenen.',
            'De vertaler komt morgen.',
            'Wacht even bij de deur.',
            'Ik heb de brief al gelezen.',
            'Wie heeft het licht uitgedaan?',
            'Hij snuift aan de bloemen in de tuin.',
        ],
        'pl' => [
            'Gdzie są napisy do tego filmu?',
            'Tłumacz przyjdzie jutro.',
            'Poczekaj na mnie przed domem.',
            'Kto zostawił otwarte okno?',
            'Widziałem go wczoraj wieczorem.',
        ],
        'tr' => [
            'Bu filmin altyazıları nerede?',
            'Çevirmen yarın gelecek.',
            'Kapının önünde beni bekle.',
            'Dün gece ışıkları kim kapattı?',
            'Biraz sonra konuşuruz.',
        ],
        'id' => [
            'Teks terjemahannya hilang.',
            'Penerjemah itu datang besok.',
            'Tunggu aku di depan pintu.',
            'Siapa yang mematikan lampu?',
            'Kita bicarakan setelah makan.',
        ],
        'ja' => [
            '字幕が途中で消えた。',
            '明日は駅で待っていて。',
            '翻訳者はまだ来ていない。',
            'その手紙をもう読んだ？',
        ],
        'ko' => [
            '자막이 중간에 사라졌어.',
            '내일 역에서 기다려 줘.',
            '번역가는 아직 오지 않았어.',
            '그 편지 읽었어?',
        ],
        'zh' => [
            '字幕怎么突然不见了？',
            '明天在车站等我。',
            '翻译还没有来。',
            '你读过那封信吗？',
        ],
        'ar' => [
            'أين اختفت الترجمة؟',
            'انتظرني عند المحطة غدًا.',
            'هل قرأت الرسالة؟',
            'من أغلق الباب؟',
        ],
    ];

    /** @var array<string, list<string>> */
    public const array ADS = [
        'en' => [
            'www.opensubtitles.org',
            'Subtitles by explosiveskull',
            'Support us and become a VIP member',
            'Sync and corrections by srjanapala',
            'Watch any video online with Open-SUBTITLES Free Browser extension: osdb.link/ext',
            'Watch more movies for free',
            'Subtitles by YIFY',
            'Subtitles by @Viki',
            'Subtitles by Rakuten Viki',
            ".::Jane Roe::.
roe.subs1990@gmail.com",
            '|| Roe Translations || roe.subs@example.com',
            '*** roe.subs@example.com ***',
            "Traducerea şi adaptarea
roe.subs@example.com",
            'Traducerea și adaptarea: Jane Roe',
            "How was it? Let me know if there is any problem
My Mail ID : roe.subs@example.com",
            'Subs by Haruspex',
            'Haruspex Subs',
        ],
        'hr' => [
            'Još titlova na titlovi.com',
        ],
        'sl' => [
            'Več podnapisov na podnapisi.net',
        ],
        'fr' => [
            'Plus de sous-titres sur www.opensubtitles.org',
        ],
        'es' => [
            'Más subtítulos en www.opensubtitles.org',
        ],
    ];

    /**
     * Plausible local-language credits expose gaps without requiring every one to purge.
     *
     * These are invented, so they stay in the manual audit until a specific rule is
     * tested against surrounding dialogue and promoted to `ADS`.
     *
     * @var array<string, list<string>>
     */
    public const array CANDIDATE_ADS = [
        'ar' => ['ترجمة وإعداد: فريق الفجر'],
        'de' => ['Untertitel: Team Morgen'],
        'en' => ['Subtitles: Aurora Team'],
        'es' => ['Subtítulos: Equipo Aurora'],
        'fr' => ['Sous-titres : Équipe Aurore'],
        'hr' => ['Titlovi: Tim Aurora'],
        'hu' => ['Felirat: Aurora csapat'],
        'id' => ['Terjemahan: Tim Aurora'],
        'it' => ['Sottotitoli: Squadra Alba'],
        'ja' => ['字幕制作：青空チーム'],
        'ko' => ['자막 제작: 하늘 팀'],
        'nl' => ['Ondertitels: Team Morgen'],
        'pl' => ['Napisy: Zespół Aurora'],
        'pt' => ['Legendas: Equipe Aurora'],
        'sl' => ['Podnapisi: Ekipa Aurora'],
        'tr' => ['Altyazı: Aurora Ekibi'],
        'zh' => ['字幕制作：晨光字幕组'],
    ];

    /**
     * Timed exchanges expose opening grace and deletion of nearby cues.
     *
     * @var array<string, array{language: string, start: float, cues: list<array{string, bool}>}>
     */
    public const array SCENES = [
        'Hungarian dialogue' => ['language' => 'hu', 'start' => 10.0, 'cues' => [
            ['Viki, gyere ide!', false],
            ['Mit akarsz?', false],
            ['Viki, siess már!', false],
        ]],
        'Croatian dialogue' => ['language' => 'hr', 'start' => 20.0, 'cues' => [
            ['Gdje su titlovi za ovaj film?', false],
            ['Nemam pojma.', false],
        ]],
        'Slovenian dialogue' => ['language' => 'sl', 'start' => 20.0, 'cues' => [
            ['Podnapisi so izginili sredi filma.', false],
            ['Poglej v nastavitvah.', false],
        ]],
        'French dialogue' => ['language' => 'fr', 'start' => 20.0, 'cues' => [
            ['Tu veux un chamallow grillé?', false],
            ['Avec plaisir.', false],
        ]],
        'Spanish opening dialogue' => ['language' => 'es', 'start' => 0.5, 'cues' => [
            ['El editor y el corrector revisaron la copia.', false],
            ['Buenos días a todos.', false],
        ]],
    ];
}
