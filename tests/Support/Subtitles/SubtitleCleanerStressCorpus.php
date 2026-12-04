<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

/**
 * Builds repeatable dialogue and ad-credit probes across languages and cue timings.
 *
 * The templates are invented. They exercise names, opening cues, casing, domains and
 * release groups without sampling the distribution of real subtitles.
 */
final class SubtitleCleanerStressCorpus
{
    private const array NAMES = [
        'Viki', 'Christiane', 'Thamyris', 'Dora', 'Arikado',
        'Orion', 'Narin', 'Axel', 'Mira', 'Soo-ji',
    ];

    private const array SITES = [
        'titlovi.com', 'podnapisi.net', 'opensubtitles.org', 'Viki.com',
        'YTS.MX', 'subscene.com', 'addic7ed.com', 'dramafever.com',
    ];

    private const array RELEASE_GROUPS = [
        'explosiveskull', 'GoldenBeard', 'srjanapala', 'Fingal61', 'jodix',
    ];

    /** @var array<string, list<string>> */
    private const array NAME_TEMPLATES = [
        'ar' => ['أين {name}؟', 'هل رأيت {name}؟', '{name} في البيت الآن.'],
        'de' => ['Wo ist {name}?', '{name}, warte bitte hier.', 'Ich glaube, {name} ist schon da.'],
        'en' => ['Where is {name}?', '{name}, please wait here.', 'I think {name} is already home.'],
        'es' => ['¿Dónde está {name}?', '{name}, espera aquí.', 'Creo que {name} ya llegó.'],
        'fr' => ['Où est {name} ?', '{name}, attends-moi ici.', 'Je crois que {name} est déjà là.'],
        'hr' => ['Gdje je {name}?', '{name}, čekaj me ovdje.', 'Mislim da je {name} već ovdje.'],
        'hu' => ['Hol van {name}?', '{name}, gyere ide!', 'Szerintem {name} már elment.'],
        'id' => ['Di mana {name}?', '{name}, tunggu di sini.', 'Kurasa {name} sudah pulang.'],
        'it' => ["Dov'è {name}?", '{name}, aspettami qui.', 'Credo che {name} sia già qui.'],
        'ja' => ['{name}はどこ？', '{name}、ここで待って。', '{name}はもう帰ったと思う。'],
        'ko' => ['{name} 어디 있어?', '{name}, 여기서 기다려.', '아마 {name}도 집에 갔어.'],
        'nl' => ['Waar is {name}?', '{name}, wacht hier op mij.', 'Ik denk dat {name} al thuis is.'],
        'pl' => ['Gdzie jest {name}?', '{name}, poczekaj tutaj.', 'Myślę, że {name} jest już tutaj.'],
        'pt' => ['Onde está {name}?', '{name}, espera por mim aqui.', 'Acho que {name} já chegou.'],
        'sl' => ['Kje je {name}?', '{name}, počakaj tukaj.', 'Mislim, da je {name} doma.'],
        'tr' => ['{name} nerede?', '{name}, burada bekle.', 'Sanırım {name} çoktan geldi.'],
        'zh' => ['{name}在哪里？', '{name}，在这里等我。', '我想{name}已经回家了。'],
    ];

    /** @var array<string, list<string>> */
    private const array SITE_TEMPLATES = [
        'ar' => ['المزيد من الترجمة على {site}', 'حمّل الترجمة من {site}'],
        'de' => ['Mehr Untertitel auf {site}', 'Lade Untertitel von {site}'],
        'en' => ['More subtitles at {site}', 'Download subtitles from {site}'],
        'es' => ['Más subtítulos en {site}', 'Descarga subtítulos en {site}'],
        'fr' => ['Plus de sous-titres sur {site}', 'Téléchargez les sous-titres sur {site}'],
        'hr' => ['Više titlova na {site}', 'Preuzmite titlove na {site}'],
        'hu' => ['További feliratok: {site}', 'Feliratok letöltése: {site}'],
        'id' => ['Teks terjemahan lain di {site}', 'Unduh teks terjemahan dari {site}'],
        'it' => ['Altri sottotitoli su {site}', 'Scarica i sottotitoli da {site}'],
        'ja' => ['字幕の続きは{site}で', '字幕は{site}からダウンロード'],
        'ko' => ['더 많은 자막은 {site}에서', '자막을 {site}에서 다운로드하세요'],
        'nl' => ['Meer ondertitels op {site}', 'Download ondertitels van {site}'],
        'pl' => ['Więcej napisów na {site}', 'Pobierz napisy z {site}'],
        'pt' => ['Mais legendas em {site}', 'Baixe legendas em {site}'],
        'sl' => ['Več podnapisov na {site}', 'Prenesite podnapise z {site}'],
        'tr' => ['{site} adresinde daha fazla altyazı', 'Altyazıları {site} adresinden indir'],
        'zh' => ['更多字幕请访问{site}', '从{site}下载字幕'],
    ];

    /** @var array<string, string> */
    private const array GROUP_TEMPLATES = [
        'ar' => 'ترجمة من {group}',
        'de' => 'Untertitel von {group}',
        'en' => 'Subtitles by {group}',
        'es' => 'Subtítulos de {group}',
        'fr' => 'Sous-titres par {group}',
        'hr' => 'Titlovi: {group}',
        'hu' => 'Felirat: {group}',
        'id' => 'Terjemahan oleh {group}',
        'it' => 'Sottotitoli di {group}',
        'ja' => '字幕制作:{group}',
        'ko' => '자막 제작: {group}',
        'nl' => 'Ondertitels door {group}',
        'pl' => 'Napisy od {group}',
        'pt' => 'Legendas por {group}',
        'sl' => 'Podnapisi: {group}',
        'tr' => 'Altyazı: {group}',
        'zh' => '字幕制作:{group}',
    ];

    /** @return iterable<string, array{string, string, float}> */
    public static function dialogue(): iterable
    {
        foreach (self::NAME_TEMPLATES as $language => $templates) {
            foreach ($templates as $templateIndex => $template) {
                foreach (self::NAMES as $name) {
                    $text = str_replace('{name}', $name, $template);
                    foreach ([0.5, 10.0] as $start) {
                        yield "$language name $name template $templateIndex at $start" => [$language, $text, $start];
                    }
                    yield "$language name $name template $templateIndex uppercase" => [$language, mb_strtoupper($text), 10.0];
                }
            }
        }
    }

    /** @return iterable<string, array{string, string, float}> */
    public static function ads(): iterable
    {
        yield from self::siteAds();
        yield from self::releaseGroupAds();
    }

    /** @return iterable<string, array{string, string, float}> */
    public static function siteAds(): iterable
    {
        foreach (self::SITE_TEMPLATES as $language => $templates) {
            foreach ($templates as $templateIndex => $template) {
                foreach (self::SITES as $site) {
                    $text = str_replace('{site}', $site, $template);
                    foreach ([0.5, 10.0] as $start) {
                        yield "$language site $site template $templateIndex at $start" => [$language, $text, $start];
                    }
                }
            }
        }
    }

    /** @return iterable<string, array{string, string, float}> */
    public static function releaseGroupAds(): iterable
    {
        foreach (self::GROUP_TEMPLATES as $language => $template) {
            foreach (self::RELEASE_GROUPS as $group) {
                $text = str_replace('{group}', $group, $template);
                foreach ([0.5, 10.0] as $start) {
                    yield "$language group $group at $start" => [$language, $text, $start];
                }
            }
        }
    }
}
