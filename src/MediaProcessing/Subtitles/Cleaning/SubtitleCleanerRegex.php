<?php

declare(strict_types=1);

/**
 * The English ad profile the subtitle cleaner scores every cue against.
 *
 * Each section is one category of one kind, named for the kind alone, as `PURGE_REGEX`, or
 * for the kind and a category, as `PURGE_REGEX_NAMES`. The section name lowercased is the
 * task option that turns the category on and off, and `SubtitleRegexCategoryCatalogTest`
 * fails until a new section has its option.
 *
 * - `PURGE_REGEX`: each distinct match adds 3 points, and a cue that reaches the purge
 *   threshold, 3 by default, is removed.
 * - `WARNING_REGEX`: each distinct match adds 1 point. A cue one point short of the
 *   threshold is flagged, and a cue between two removed cues goes with them.
 * - `ALWAYS_WARN_REGEX`: a match flags the cue and never counts toward removal.
 * - `WHITELIST_REGEX`: a match protects the cue, which is never removed.
 *
 * Each value is a whole pattern with its delimiter and flags, as `/pattern/ui`, and runs as
 * written. `u` reads the text as UTF-8 and `i` ignores case, and every shipped pattern carries
 * both. A literal `/` is written `\/`.
 *
 * A pattern reads one line: the cue's rows joined by spaces, with a row ending in `-` joined to
 * the next without one. `^` is the start of the cue, `\n` never matches, and `m` and `s`
 * change nothing, measured on 900,000 cues on 2026-09-28. In an ASS file the `{…}` override
 * tags are removed first. Each value is a single-quoted string, where `\b` and
 * `\.` are written as they are, a literal backslash `\\` is written `\\\\` and a quote is
 * written `\'`. The `// language=RegExp` line above a value lets PhpStorm highlight it.
 *
 * Keys run from `Regex1` in each section. A key names its pattern as `SECTION.key` in a load
 * failure and in `tools/subcleaner-score.php`. It appears once in a section, and PHPStan
 * reports a duplicate. A pattern that does not compile stops the profile from loading.
 *
 * Ported from subcleaner by KBlixt (https://github.com/KBlixt/subcleaner), MIT licensed, whose
 * `regex_profiles/default/english.conf` this profile began as.
 * THIRD-PARTY-NOTICES.txt carries its notice.
 */

return [
    'META' => [
        // English default config.

        // Coma delimited list of language codes associated with this regex config.
        // The script will run against all sub-labels like ":force" as long as they match the language code.
        // leave empty to apply to all language codes.
        'language_codes' => '',
        // Usually language profiles are associated with language codes.
        // But because English is such a common language it will run on all subtitles by default unless you override it
        // with a separate english.conf.
    ],

    'WHITELIST_REGEX_COMPANIES' => [
        // language=RegExp
        'Regex1' => '/SBS Entertainment|LIONS GATE ENTERTAINMENT|J\.R\. Media Services, Inc\.|Media Access Group|Red Bee Media|SETTE inc\.|A\+E NETWORKS|CaptionMax|Medialink|Captions, Inc\.|WARNER BROS\.|PARAMOUNT PICTURES CORPORATION|DISNEY ABC CABLE NETWORKS|Scripps Networks|Closed Captioning Services, Inc\./ui',
    ],

    'WHITELIST_REGEX_WEBSITES' => [
        // language=RegExp
        'Regex1' => '/\b(ncicap\.org|captionmax\.com|vitac\.com)\b/ui',
    ],

    'WHITELIST_REGEX_PHRASES' => [
        // language=RegExp
        'Regex1' => '/CLOSED CAPTIONING PROVIDED BY|Captioning sponsored by|Subtitles( are provided)? by KOCOWA|CAPTIONS PAID FOR BY|CAPTIONING MADE POSSIBLE BY/ui',
    ],

    'ALWAYS_WARN_REGEX_CREDITS' => [
        // language=RegExp
        'Regex1' => '/\b(subtitl(es?|e(d|rs?)|ing)|caption(s|e([rd])|ing|ers?|ators?)?)\b/ui',
    ],

    'ALWAYS_WARN_REGEX_PHRASES' => [
        // language=RegExp
        'Regex1' => '/Join my Discord/ui',
    ],

    'WARNING_REGEX_CREDITS' => [
        // language=RegExp
        'Regex1' => '/\b(caption(s|e([rd])|ing|ers?|ators?)?|subs?|subtitl(es?|e(d|rs?)|ing)?|fix(es|ed|ers?)|(re-?)?(tim(ed|ers?|ing)|sync(e([dr])s?|h?ing|hroniz(ed?|ing|([eo])rs?|ations?))?)|rip(s|p(ing|ed|ers?))?|modified|translat(e|([oe])rs?|ers?|ed|ions?|ing)|created|confor(ms?|med|ming)|correct(ions?|ed|ing|er?)|transcri(be(rs?|d)?|bing|pts?|ptions?|pting)|improve(d|ments?)|provide(d|rs?)|encod(es?|ed|ers?|ing)|edit(s|ed|ing)?|download(s|ers?|ed|ing)?|present(s|ing|ed|([eo])rs?)|coordinat(([eo])rs?|ed|ing)|eng(lish)? sub(s|titl(ers?|es?))?|qc|quality (controls?|check(s|ing|e(d|rs?))?))\b/ui',
        // language=RegExp
        'Regex2' => '/\b(caption(s|ed|ing|ers?)?|subtitl(es?|ed|ing|ers?)?|fix(ed|ers?)(?!-)|(re-?)?(tim(ed|ers?|ing)|sync(ed|ers?|ing|hed|hing|hroniz(e|ed|ing|ers?))?)|modified|translat(e|ors?|ers?|ed|ions?|ing)|creat(e|ed|ions?)(?!\sfrom)|confor(m|med|ming)|correct(ions?|ed)|transcri(be|bed|bing|pts?|ptions?|pting)|improve(d|ments?)|sub(?![-:])s?|provid(ed|ers?)|encod(es?|ed|ers?|ing)|edit(s|ed|ers?|ors?|ing)?)\b\W*\b(:|-|ßy|by|from)\b/ui',
        // language=RegExp
        'Regex3' => '/titlovi|podnapisi/ui',
    ],

    'WARNING_REGEX_NAMES' => [
        // language=RegExp
        'Regex1' => '/\b(Hanna LEE|pacoss|perfectgroup|Servarr-nii|KBFD subs|onoturtle|MBC|kfan|KBS|Sean Maclair|Andrew Litvack|JSS|Soo-ji Kim|Rein Croonen|John Grunditz|FlowerCity|aNToK|CHRISTIANE|Soompi|Arikado|chimie|KDA|masaca|💥|✨|soompi|LAZER TEAM|jcdr|Dora Bash|Jayita|Tronar|Babel|DDH|irmar|normita|MrsKorea|Pesholina|Huace TV|VYTO|Safex|IDWS|Thamyris|chamallow|viki)\b/ui',
        // language=RegExp
        'Regex2' => '/r.?o.?g.?a.?r.?d/ui',
    ],

    'WARNING_REGEX_WEBSITES' => [
        // language=RegExp
        'Regex1' => '/\bwww\.|https?|(?<!\{)\\\\(?!n)/ui',
        // language=RegExp
        'Regex2' => '/\.(com|org|net|app)/ui',
        // language=RegExp
        'Regex3' => '/\.blogspot\.com/ui',
    ],

    'WARNING_REGEX_PHRASES' => [
        // language=RegExp
        'Regex1' => '/Thank(s | you )(so much |a lot )?(to our |for watching)|Join my Discord/ui',
    ],

    'WARNING_REGEX_SPAM' => [
        // language=RegExp
        'Regex1' => '/Filthy(\b.\b)?Rich(\b.\b)?Futures|celebrity(\b.\b)?sex|share(\b.\b)?university/ui',
        // language=RegExp
        'Regex2' => '/Americas(\b.\b)?Cardroom|save(\b.\b)?an(\b.\b)?illuminati|Clear(\b.\b)?way(\b.\b)?law/ui',
        // language=RegExp
        'Regex3' => '/Filthy(\b.\b)?Rich(\b.\b)?Futures|celebrity(\b.\b)?sex|share(\b.\b)?university/ui',
        // language=RegExp
        'Regex4' => '/Americas(\b.\b)?Cardroom|save(\b.\b)?an(\b.\b)?illuminati|Clearway(\b.\b)?law/ui',
    ],

    'WARNING_REGEX_RELEASE_TAGS' => [
        // language=RegExp
        'Regex1' => '/\b(SDTV|WEB.?(DL|Rip)|Bluray|HDTV|Remux|(480|576|720|1080|2160)p|Raw-HD|[xh][. \-_]?265|[xh][. \-_]?264|HEVC|[._](19|20)\d\d[._])\b/ui',
    ],

    'WARNING_REGEX_SYMBOLS' => [
        // language=RegExp
        'Regex1' => '/([^Ã]|^)©/ui',
    ],

    'PURGE_REGEX_CREDITS' => [
        // language=RegExp
        'Regex1' => '/\b(subtitle(s|ed)?|fixed|sync(ed)?|correct(ions|ed)|improve(d|ments)|subs|provided|encoded?|edit(ed|s)?) ?(by|from)? ?(:|( -|- )) ?./ui',

        // A role word followed by a name, as fan subbers credit themselves
        // language=RegExp
        'Regex2' => '/\b(Sub(s\b|titl(es?|ed|ers?|ing))|OCR correct(ed|ion)|Encoder|Sync(hronization)?|page designer|Fine([- ])tuning|Raw Provider|Edit(or|ing)|Coordinator|Tim(ed|er|ing)|QC|Q\/C|Quality Check|Transcri(bers?|pts?)|Translat(ed|ion(s)?|or(s)?)|Special thanks to)\b.+\b(meju|mily2|KBFD|iceberri|Starz|Ennie|WroW|dima|Arikado|elaiine|saf|chimie|kazuki|mookie|jann|glo|serenity|lilas|julier|doozy|cfirst|szhoang|karened|Cecilia|square-boxes|miSHKA|Kandi|acemaverick|muniku|Aplepy|ce\.ar|chunu|dmaechan|termi|ray of light|Jeremiah|PsychoWabbit|nchanted|SilverNeko|mangosteen|iluxxx|SnowApple|my immortality|silver sparrow|ayu|Hoshiakari|\*ayu\*|aaa chu|javabeans|soonjap|ai\*|schizoar|alodia|\.\.::Tammy::\.\.|paulyn|mhugh|saturn|invisibelle|Alethia|Suz07|Raspberry Latte|Samsooki|Yuxuan|krayfi|avi14|puela|langdon813|PowerShota|wichitawx|annchong|ltrang|wagws|Nea Vanille|MisterX|serendipity|greenwing|cupcake|koreanpears|Dimples|Quntutz|mEymEey|gleemonex|melica|rambutan|Vicky105|chrissiunni|Falcom92|upikepik|Nic-|RSK|Kay77|squishysushi|omgsun|darynrose|arcticmoonrise|Brigitte|chrysanthemum|awesomeharry|lilli|debbii|kimjyhello|monoceros|tenniscalgal13|PINKmocha|Anarchist|blitzy|starfishy|yoojeong|byeol_176|mineun|liezle|Takiasuu|Crazy Team|Bepina|dimghro|Glowing.+Insane Team|Ken Xyro|joysprite|Chalma|Mark Bixley|gee|songbird|aceyyy|ahsieee|kyrx|rheina07|galen|tofu|kimcl|g!de0n|sayroo|icarus|Beeni|munchinghippo|hitomi83|soluna412|sgwannabe|jlovex637|Kakak|ROXXIEES|QUEER|xingjing|Patagonia|Smarties|PIC|Dizzy|Chloe Chow|April Kwang|Angel Choo|Alex Chu|Intrepid|David Coleman|qba|Revan|AsiaWorld|ay_link|Slushpin|VaVooM|OrioN|dylux|Ldo\.5|Anik|Fud_7|Fidel33|Detson|aneurysm|PotterJ|JeeBs|Physio|Fingersmaster|brunik|ByteShare|vitac|Iyuno|Synchronized|Baskqyer|Pissa|Relicit|jcdr|Jackmack|XQ2|Barel|SoMaK|Yasin|Tomex|Bimski|ALEX KIM|Ahmed A|difuze|VITA|MPS|LoneD|Magiin|Pikawoo)\b/ui',
        // language=RegExp
        'Regex3' => '/(^|\n)(<.+>|.)?((\bsub(?!:)\b|Subtitle([sd])?|Re-?sync(ed)?|synched|Subtitles? Source)(:| by )|Subbers|Translators:|Sincronizarea:|English subbers|synchronize by:)/ui',
        // language=RegExp
        'Regex4' => '/(^|\n)(.{,5}|<.+>)?\b(((Korean|Chinese) to English )?(Timers?|Segment(ors?|ers?|ing)( Team)?|\bCM\b|Transcri(b|pt)(ors?|ers?)|Typesett(ers?|ing)|(Chief|Main|General|Project|Channel).(Managers?|Coordinators?|Editors?|(Spot\/?)?(Lyrics)?.?Trans(cri(b|pt)|lat)(ors?|ers?)|Titlescreen|Segmenters?|Timers?)|Translation Checkers?|(Spot\/?)?(Lyrics).Translators?|Encoders?|Raw Providers?|Subtitl(ers?|ing)|page designer|Coordinators?|QC|Quality (Check|Control)|Uploaders?|Editors?\/QC))((.{,3})?Timers?|Karaoke)?\b( ?:| ?-)/ui',
        // language=RegExp
        'Regex5' => '/(^|\n)(.{,5}|<.+>)?Thank(s | you )(so much |a lot )?to (all (of )?)?our (amazing )?(\n)?(Korean |English |Chinese |Filipino )?\b(Segment(ors?|ers?|ing)( Team)?|\bCM\b|Trans(cri(b|pt)|lat)(ions?|ors?|ers?)|(Chief|Main|General|Project).(Coordinators?|Editors?|(Spot\/?)?(Lyrics)?.?Trans(cri(b|pt)|lat)(ions?|ors?|ers?)|Segmenters?|Timers?)|Translation Checkers?|(Spot\/?)?(Lyrics)?.? Translators?|Encoders?|Raw Providers?|Subtitl(ers?|ing)|Editing Team|page designer|Coordinators?|QC|Quality (Check|Control)|Uploaders?|Editors?(\/QC)?)\b/ui',

        // Credits that a disc, a broadcaster, or a captioning company writes, and the general
        // credit forms they share with fan subtitles, so that turning credits off keeps them all.
        // language=RegExp
        'Regex6' => '/Caption(s|ed)? by deluxe|Subtitle(s)? translation by|Captions by VIT|Captioned by Point\.360|Subtitle([sd])? translat(e|ed|ion|ions):|TRANSLATE(D)? BY :|Subtitle(s)? edited by|Subtitle(s)? Transcribed|translat(e|ed|ion|ions) by:|English Subtitles|Translation(s)? and adaptation:|Captions by Able|Subtitling:|Subtitle([ds])? by:|captioning sponsored by cbs|Subtitled by Clarity|English - US - SDH|English SDH|Subtitles have been created for|Subtitles conformed by|\bEN subtitles|SK Planet|Subtitles by tvN Asia|Caption(s|ed)? by VITAC?|English - SDH|Subtitle Production by|Media Access Group at WGBH|UNE SÉRIE ORIGINALE NETFLIX|Caption(s|ing)? made possible by|Translation(s)? and review by|Captions by CSI Australia|Subtitles are provided by|Subtitle by CJ Entertainment|Subtitle created by|-- Subtitles by|SDI Media Group|\bVITAC\b/ui',

        // The Romanian credit of a translation and its adaptation, which a subber writes above
        // a name or an address, in each spelling of the s with a mark.
        // language=RegExp
        'Regex7' => '/\bTraducerea [şșs]i (adaptarea|sincronizarea)\b/ui',
    ],

    'PURGE_REGEX_NAMES' => [
        // language=RegExp
        'Regex1' => '/bozxphd|sazu489|psagmeno|anoxmous|9unshofl|BLACKdoor|Danishbits|hound\.org|hunddawgs/ui',
        // language=RegExp
        'Regex2' => '/\b(jodix|LESAIGNEUR|HighCode|explosiveskull|GoldenBeard|nessundorma|Fingal61|dawaith|MoSub|srjanapala|HPriest|itfc|Erosek|omgsun|snarry|Any123|zano_v|piqim|tess6|s14950|neolone|michielim|IDDECO|YTS|YIFY)\b/ui',
        // language=RegExp
        'Regex3' => '/KBS.?World|EhLaNa|Paramartha|Heaven(s)? Subbing Squad|DramaFever|@.?Viki\b|Asian Cinema Encoders|IESAIGNEUR|tvsubtitles|opensubtitles|sub(scene|rip)|addic7ed|bozxphd|sazu489|psagmeno|anoxmous|kdwluverz|Aldi Arman|void_spell|LnlyHikikomori|wingyee|McEphie|robster38|dw817|zathras69|Dan4Jem|JustCosmin|moviesnipipay|delsxyz|a\. b\. m\. j\.|Altyazı: Conan|\bSNUIF\b|HaruHaruSubs|@whyuandri|WahyuAndri|TheHeLL|RiKi66|KingJAIN|ADONI@|Jesslataree|Italian Scrubs Addicted|Kevin & Tyno|OrionDeBmk|TheChaosLegion|COLDFUSION & BAARO|riri13|vothaison|@viikii|OnDemandKorea|MBC America|globosapien|YayPonies|subXpacio|Anice ~ Mauriana|GuessWho|Boží Ďábel|>elderman<|ÃÎÊ|iAsia® Division|ALL IN HiTV|<i>L~<\/i>|RNEsub|Eda Mat Yaacob|jadecloud88|sunshinejycc|DramFever|KBS America|KBSAmerica|LeeLeeAing|K B F D|Gone with the Shirt Team|skysoultan|Bun290|MIXNINE|mix9_subs|yestononsense|BabelSub|Taiwan Funan|Rhyzki17|xinnister321_29|lil1508|jayskay8_714|mankchin_139|xoxoluluxoxo|Hua Pi Team|Team at Viki|zenithsubs|LizzyD_2016|dizzybugs|JSS Team|JSS Coordinator|FAST TITES MEDIA|NILNUWAN|TITRAFILM|J\.R\. Media Services|Roy_Neary|FFS-Subtitling|cerejacult|cdemaagd_120|bzbz888|Ashaël|MetaAgatha|Fensi Subs|Forever Young Team|worthyromance|vivi_1485|addictedtobooks|mirjam_465|xialongne|kawaii_2017|d-addicts|jaycee05|-aNToK-|lunalovegood|Farid Casablancas|potatoheart|Kristensgem|Myriam_7|mag11|scarlett0512|Meukowz|aikomidori|my_immortality|oyasumi1|Korean Drama Addicts|Athaclena42|DeFFaiNe|cjdijk|broth3rmax|Xopriscillaxo|Holyokeirish_854|Karenkatd|Lainab11_268|Princessahmad|Avaxxlin|Tony83n_283|Silvaniamps_455|The Almighty.+Team|reluctantbutaddicted|soluna413|lilshinhwafreak|jormangundll|snoopyvkd|Don\'t Hesitate\'s Crazy Team|reaperthedeath|viikii|buffyreg|dbsg1314|doggieusa|xKiMix|lovewls|msau99|strawberrie1210|autuymnrain|asiandreamer117|kalmendarez|onoturtle|purpletiger86|canyayasis|hjkomo|WITHS2|langdon813|charmedjean83|Rakuten Viki|malkite_ve6tici|603dominiquej0815|chemellelott|junie03|Heaven(.)?s Subbing Squad|aaachec|PTTaT|dyane_crl|subbing Team|dkfnadhqtdna|Singndance4life|dramadwarfie|lavender4276|EricZgurl4EricZgurl4|B\.O\.N|gripstar_385|FastDrama|AvistaZ|SamFive|pumpkinattack|tmt2k04|yolswels91|cgwm808|zahra92|SkyBlueBluie_281|Bjohnsonwong|Deadliftdiva_548|Kwieyopta|ppa93|Isabella84|Glowing.+Insane Team|pockiiee|mstoll|Modern New Species Team|cudencuden|xuanvinhsaigon|Segment Timer Team|josselinelino|MühàmmáÐ|Ü§mâñ|jiwonchoi2014_974|ahyoung0724_100|hghervas_571|melanie_delgado5_62|bbgirl03|h@lfb0y|-= Dae Mul =-|angele0487|SRT project|RSG Release Team|falang01|Loveindramas|someofliz|porkypine|gabbyu\'s Subs|S([O0])FT([Il])TLER|Team Sunny Happiness|yuun_yoo514_994|lucky_4leafclover|th3bucch|eMRaN92@TUT|TrollHD|SYS VERSION Rabbit Team|aly3ttia|SimpleFileTranslator|c0ke|Babel Fansub|kcpoplover_mrm_|nicefly09|bunny95|beverlyshen|mh26_530|bbclam5|yechi888|zahavahwin|saeyrin|xypomme|miyuhyoeun|deborah_liao|sukuisubz|khoo59|xchiaki|cindy_yan_3|sabrinafair|livia_mcluz_910|karasu_006|pandali_666|vocaloca02|foreversenshine|grum_ben_444|shaldane168|smilestous|Svenni101|nkssubs|\|\/\|engmeng|xiongzaiK7|ITALIANSHARE|Pil0uFace|ASD Online Movies Club|f0rdi|Korimokosan|fiveofseven|zombiRG|KoushiK DaS|ferneiva|thewildbunch22|kabul891234|KNETZ 22|FudEye_Seven|SceneFZteam|AzaelRO|Fidel33|f1nc0|Nakor38|YoYo English Channel|aviiiiiing|iAsia®|tertiameimei|rabbit_01|jantoniot|Dapitch666|Team Lords of Kobol|Kha-nabis|NikoMagnus|lost0ne|HaraldBluetooth|bELGARi0N|Wally73|MemoryOnSmells|SudTeam.?Romania|XRAiN|Flavius Gomei Subtitrari-Noi|Driv3r|HDCLASSiCS|CtrlHD|Raduk74|Hasan Imam from Bangladesh|Trader & Clarity|FLiCKSiCK|LUIS-SUBS|daiemyllygunnarsen_878|HDLobby|alex87|grupoUtopia|P ?A ?J ?O ?C ?R ?O|rast20_|kinderfarolfi|El-KaBeeR|Dandysubs|danissimo|>Mighty<|mindvnas|RipVanSahul|ZAZKYZAZUKi|gesvay26|enwansix|kismanó|JimmyBG28|SuperBallz|k4n0|flensost|JohnCoffey_09|Peter3hg|engvig|>Capt<|Axel7902|DeadlyBrEaThE|GoldenBeard|URBiN4HD|SIVACHERRY|foxynya|apatty69|planetjieun|The Mailman\'s Team|silentFØX|LUISUBS|300MB UNiTED TEAM|VitoSilans|Matchbox Cinesub|ZooCine|NetHD|D-?Z([0O])N3|looxlike|Feedback Overflow|FAST TITLES MEDIA|Aorion|tokifoki|J1GG4|lhalves|Sailor420|IYUNO-SDI GROUP|Movie4All|RobbieL811|DeliXiosO|Dr\.XJ\b|xCLuMsYx|1337x|DDHRips|thanh2h|M@X|ExYu-Subs|waqas\.zahoor89|BaechuSquad|nightly01|celine_montales|ry_the77|BWCatNYC|SignsofSerendipity|chizzygirl|lupita311|Heavens Subbing Squad|mihaelagh|Narin78|loolboi|iyha_indria|Luzclarita81|polkadot1414_279|andres15_867|Luckylauper|ewilan_79|babyinspiritstar|Glowing Insane Team|belkamaki|xenazath|Chocodla|Kawaiie|Vere95|LeRalouf|Shippothekit|Takara Fansubs|kurousagi621|shining808|shellypurplebts|baekhyunniee|my_happy_place|anna_vos|machadosteff|kookiemarii|shadowhunterrayleeen|mae4ashy|jazmineheart|Kalmendarez|rumble95|denisse_bach|henrri_11|miss_rochester|Tou66|cgwarsaw|mayana88|stlc8tr|furritsub?s?|BOSS subtitles?|zahrahh87|NLumpstud|Manjiknights|NeonToaster|Arksuren|endlesseternity|ssunsett|MinnaP|r3dc1nc1n|GOE;SS|JaejoongSarang|xsoulwindx|viruslove_dbsg|#live-evil|#Gray_Phantom|Denjin Anime Fansub|kindaichi-lovers|DmonhiroX|Nep_Blanc|FMA1394|Wasurenai-subs|SS soompi|dreamingbleu|chinesefantasy|R3V0LV3R|kronik7|Caradecuica|B\[r]3|DimsumDynamite|Anumalik|Crazy4JonFoster|pearlfansub|TL-Skeweds|sadako415|4lex4|Safes & Mitsybon|Projet-SG|nitrogenc|Kujathemas|oakislandtk|Finschken|ConcacSUB|SidBrothers|chamallow35|Don4EveR|FUNNetwork-177222659606018|-TDM-|TheDarkMaster|Mhaellix|TeoBigusDickus|ikeda69|Harfly Zone|luvmichelle|admitme|argenteam|CheapestThrill|chiefsegmenter|kakashiandme|Mysterious Powerpuff team|Lang Ya Bang Team|geoanime_440|yoonmi66|pbjtimeee|kdcraze2_660|wjc912|ES6840|afishtrap|hongzzzz|rchan93_67|fallenangel0112_463|loveanimeever|caonimagongling5_709|yeeanne|nedayaj|ultimatemochi|bbyjewleeyana|MRZXZ|Junkboy77|InCyphe/ui',
        // language=RegExp
        'Regex4' => '/(?:<[^>]+>)*S(?:<[^>]+>)*T(?:<[^>]+>)*@(?:<[^>]+>)*R/ui',

        // A subtitler's name that is also an English word for a soothsayer, so it counts only as
        // a whole word beside a credit word, as in "Subs by Haruspex", and dialogue keeps it.
        // language=RegExp
        'Regex5' => '/\b(?:subs?|subbed|subtitle[sd]?|translat(?:ed|ions?|ors?)|sync(?:ed|hronized)?|tim(?:ed|ing)|edit(?:ed|ing)?|correct(?:ed|ions))\b(?:\W+by)?\W{1,3}Haruspex\b|\bHaruspex\W{1,3}(?:subs?|subtitles?|team)\b/ui',
    ],

    'PURGE_REGEX_WEBSITES' => [
        // language=RegExp
        'Regex1' => '/tvsubtitle|\b(YTS|YIFY)\b|titlovi\.com|podnapisi\.net|Viki\.com|YTS\.MX|opensub|sub(scene|rip)|addic7ed|Camikaze/ui',
        // language=RegExp
        'Regex2' => '/(?<!\.)\.(tv|tk|xyz|io|sex|porn|xxx|link)\b|https?[:.\/ ]/ui',
        // language=RegExp
        'Regex3' => '/\b(ancientmexicanwisdom\.com|MSMOVIESBD\.COM|SweSUB\.nu|fightingfansubs\.blogspot\.com|DLAznMovies\.com.com|Viki\.com|cookcountysheriff\.org|dramafever\.com|GlowGaze\.Com|seriessub\.com|MovieFull-HD\.com|300mbmovie\.com|www\.telegram|extremesubs\.org|wgbh\.org|KoreanDramax\.me|d-addicts\.com|NAPiSY\.info|chebinhdan\.com|3gpBluray\.Net|cinetyp\.ch|lauzabo\.blogspot\.com|Laozhabor\.blogspot\.com|prijevodi-online\.org|MARIO\.MK|torrentgalaxy\.to|Dramatorrent\.com|torrent\.com|HQCINEMAS\.COM|captionmax\.com|firebit\.org|popbitch\.com|swsub\.com|italiansubs\.net|sous-titres\.eu|forom\.com|1000fr\.com|Forom\. Com|Csi-teams\. Fr\. St|GreggBraden\.com|WANNATALKABAUTIT\.COM|1TamilMV\.us|inmymelody\.wordpress\.com|@viikii\.net|HDFREE\.SE|FlixTor\.to|swclonewars\.1allo\.com|silu\.info|N-Viral\.com|NapiProjekt\.pl|Vodeon\.pl|addic7ed\.com|rizon\.net|entermedia\.co|DramaCrazy\.Net|entermedia\.co\.cc|idws\.id|withs2\.com|myvideolinks\.net|hdvnbits\.org|oompi\.com|KoreanDramaX\.co|viikii\.net|trakteer\.id|animerg\.la|@vik\.com|YTS\.MX|nicolascanni\.com|ydy\.com|legendaz\.com\.br|TUSUBTITULO\.com|swclonewars\.net|lionzcafe\.com|subtitletools\.com|tv4user\.de|UKsubtitles\.ru|IPTV\.CAT|hiqve\.com|playships\.eu|nethd\.org|SharePirate\.Com|subtitrari-filme\.com|italianshare\.net|asd\.com\.vn|ordiovision\.com|niftyteam\.ro|clan-sudamerica\.com\.ar|grupoutopia\.cjb\.net|subs\.ro|filelist\.ro|torentcrestin\.net|titrari\.com|Sub titRa ri|undertext\.com|subtitrari-noi\.ro|RegieLive\.ro|fmsubs\.com|btistudios\.com|RUNZU\.com|hollymoviehd\.com|myasiantv\.se|seriestele\.net|sadgeezer\.com|cutiapandorei\.com|scenefz\.net|thepiratebay\.org|mvgroup\.org|grupoUtopia\. ?com|moviesubtitles\.org|Deepseamovies\.com|Berdesup\.com|subtitlesource\.com|napisy\.org|AllSubs\.org|Subtranslate\.com|ri-Noi\. ?Ro|titrãri\.ro|clan-sudamerica\.com|rapidpremium\.net|300mbunited\.com|Psagmeno\.com|captionfiles\.com|\bpnop\.com|PSArips\.com|trabaho4juan\.com|\bnae\.tv|onlinesubtitles\.org|O2tvseries\.ga|All-about-Subs\.fr|akamaihd\.netTinyM\.eu|firstlightmedia\.com|irc\.rizon\.net|hokutonogun\.com|kindaichi-lovers\.net|zoom\.lk|mpv\.io|dbxdb\.com|histenikija\.org|ydy\. ?com|projet-sg\.net|AsiaTorrents\.com|MY-SUBS\.COM|Mkvking\.com|ilovedrama\.site|mastitorrents\.com|massuki\.com|moviesnipipay\.co|AeZone\.net)\b/ui',

        // Remnants of a split http:// link
        // 'Regex14' => '/^(h|ht|htt|http)$/ui',
    ],

    'PURGE_REGEX_EMAIL' => [
        // language=RegExp
        'Regex1' => '/divxculture@gmail\.com|empiremedia@yahoo\.com|koreansubguy@gmail\.com|tiobetonh@gmail\.com|m_fouda97@yahoo\.com|chuanloon90@gmail\.com|designer_pc@hotmail\.com|preacher@www\.silu\.info|Team21@duasatu\.com|StarTak\.Iv@Gmail\.com|waqas\.zahoor89@gmail\.com|CONTACT@soOmpi Forum|dramaok@soompi|cafelattte@hotmail\.com|dreamimage@nate\.com|koushik@moviefan\.com|hice\.cristian@yahoo\.com|blitzard43@yahoo\.com|werewulf@mail\.ru|imdtime@gmail\.com|islam_ashiq@yahoo\.co|truk2000@korea\.com/ui',

        // Any email address in a cue that also holds two decoration marks in a row, as a
        // subber frames a signature, such as ".::Name::." or "*** name@example.com ***". An
        // address alone is not enough, because dialogue spells one out, as in "It's
        // name@example.com.", and a single colon, as in "Email: name@example.com", is no frame.
        // language=RegExp
        'Regex2' => '/(?=.*[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+)(?=.*[|*=~#•★☆♪♫:][.\s]?[|*=~#•★☆♪♫:]).+/ui',
    ],

    'PURGE_REGEX_PHRASES' => [
        // Short strings
        // language=RegExp
        'Regex1' => '/translated by KKB|rate this subtitle|Subtitle(s)? extracted by|go to www\.|Sync & Clean(ed)?|Subtitle(s)? typed in|Subtitle by anana|subbed by Sartre|become VIP member|Subtitle([ds])? by Team|UNiTED TEAM - sunmenghao|Subtitles by Bambula|Subs OCR|Subtitle(s)? re-synched|Subtitle(s)? resynched|the best subtitle(s)?|Timing and Subtitle(s)?|Free Online Movie(s)?|Ripped from DVD by|Improved Subtitle(s)? by|Re-Sync &|Translated by: cRosKy|subbed by Aramis|Subtitle improved by|Subtitle Rip|Engsub By|Subtitles brought by|Subtitle Rip;|SUB CORRECTION BY|Readjustment by misshu|® Arun\'s collections ®|Translation . Subtitles|Sync & corrections|Sub edit LeToan|Brought to you by JSS|QC & Spot Translation|For subtitling services|Sub synch from foreign subtitle|English editing team|English subtitles are available|HD and Lossless sharing community|Timer: CHRISTIANE|co helper: QUEER|Coordinated & Qc|Support Korean Dramas|Respect Fan work|Respect Freedom!|upload(er|ers|ed)? (and|&) (re-?)?seed(er|ers|ed)?|English Subtitlers|Editor\/QC|QC\/Editor|Spot Translat(or|ion)|Translators Continued|Timing QC|Translation Editor|Watch and Download App|Transcriber.Timer|Final QC|(Subber|Segmenter).+cont|Sub(s)? brought to you|JOINNOW|Timing & subtitles|ISubs Movies|RIP-FIXES-SYNC|Ripped & Corrected|Transcript by Synchronized|Retail-Resync by|Encode by ByteShare|Translated by-|Sub by Barel|x264 By Chuck|Subtitles synced by|Edited by Naki|Muxed Mkv|>sync<|Resynced and corrected by|Subtitles ripped by|SRT softsub|Ripped from MKV|Tvseries For Free|This is a free fansub|sync by daejang/ui',

        // Long strings
        // language=RegExp
        'Regex2' => '/This is a free sub|Custom subtitle by|For more new Episodes visit|Watch Movies and Series|Easy Subtitle(s)? Synchronizer|Watch more movies for free|Brought to you by MrsKorea and mily2|Subtitles brought to you by|Brought to you by iRiS|Support us and become a VIP member|Advertise your product or brand here|Visit Our Movie Site|Open Subtitle(s)? MKV Player|Spell-?Check and Error-Correction|Subtitles are brought to you|Translation\. Review by Angel\.|Timing and Subs by|Subtitles by The World\'s Finest Team|Watch and Download free|PLEASE DO NOT UPLOAD ANY OF OUR SUBS|Subtitles made by Balu|sync, corrected by|edited 4 u by|Subtitles Resynced by|A BAARO RELEASE|More Dramas and Movies With Multi-language Subs|Google translate version for your reference|Many thanks to the Chinese-English subtitlers|Chinese-English subtitlers continued|Please SHARE with all your friends to support us|(Thank you|Thanks|thx) (for|4) watching.+(with us|KBS|episode)|Credit to all who upload and reseed|DO NOT upload our work|We hope you enjoy this episode of|Download the Best High Quality Films|Thank(s to| you).+(English Editor|Segmenters|Subbers|Translation editors|language.+translators|Uploader|Subtitler|Editing Staff|Channel Manager|moderators|this episode|mhugh)|Please do not.+subtitle|See you at our next (release|project)|Please don\'t sell this for money!|Credit to .+upload(er|ed)?|Subtitles sync and correct by|English subtitles are available|Thanks? to English Translators|\(We sincerely thank you for watching.+\)|([(\[])Thank you for watching.+([])])|A special thanks? to our editors|Resync, OCR corrected|Subtitles corrected by|Thanks for using my subtiitle|Easy Subtitles Synchronizer|Open Subtitles MKV Player|Please dont make hard subbed video with these subtitles|do not (resale|sell) these subtitles|Subtitles.+funny man/ui',

        // Not English
        // language=RegExp
        'Regex3' => '/Terjemahan subtitle olehmangosteen/ui',

        // A subber's sign-off that gives an address after a label, as in "My Mail ID : name@example.com".
        // language=RegExp
        'Regex4' => '/\bMy (E-?)?Mail ID ?:/ui',
    ],

    'PURGE_REGEX_SPAM' => [
        // language=RegExp
        'Regex1' => '/FilthyRichFutures|celebritysex|shareuniversity|AmericasCardroom|saveanilluminati|MCH2022/ui',
        // language=RegExp
        'Regex2' => '/(Someone(\b.\b)?needs(\b.\b)?to(\b.\b)?stop(\b.\b)?Clearway(\b.\b)?Law)|(Public(\b.\b)?shouldn\'t(\b.\b)?leave(\b.\b)?reviews(\b.\b)?for(\b.\b)?lawyers)/ui',
    ],

    'PURGE_REGEX_RELEASE_TAGS' => [
        // language=RegExp
        'Regex1' => '/Fan ?subs?(?! Block)|Hardsub(s)?|F u n S u b( s)?|H a r d S u b( s)?|Sub ?Rip ?(:|by)|VO\+STFR&EN|Sub2srt|subittlers|WEBRip|web-?dl|BDRip|whisperAI/ui',

        // Subtitle colors
        // Regex9: 00FFFF|00FF00|FFFF00
    ],
];
