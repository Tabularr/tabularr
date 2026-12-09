<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v312 to v313: a column or filter preset saved from a template and never changed takes the fixes that
 * template took in this version.
 *
 * Movie Browser and TV Episode Browser showed the Width column under the label Resolution, so they show
 * the Video section's Resolution column, and nineteen column templates write their headers in title
 * case, with a word they cut written out, such as Season Average Size. Sixteen column templates widen a
 * column that cut its header to an ellipsis, so the whole header shows, and Metadata Compare and Release
 * Dates Compare name TVDB in their headers where they named TheTVDB. Large Audio Tracks compares 200 MB
 * where it compared 200 MiB, Mono or Stereo Only on 4K and Low Bitrate 1080p read the width or the
 * resolution on the same video track as their other rules, so a cover image no longer counts as 4K or as
 * 1080p video, DTS-HD Audio finds DTS-HD High Resolution Audio too, Lossless Audio finds every track
 * MediaInfo calls lossless, DTS-HD Master Audio among them, Sidecar Subtitles finds SUP files, and the
 * descriptions of five of them, and of Plex Title Mismatch, say what they show or find.
 *
 * A template becomes an ordinary preset when a new install saves it or a person adds it from Templates,
 * so this step rewrites a preset only when it has a template's name, the name of any version of it, and
 * its config is one an install saved from a version of that template, because any other preset is one a
 * person made or changed, and a person's preset is theirs. Its description changes only when it is one
 * the template shipped with. A starter preset that holds a starter record is left to
 * {@see \App\Web\Services\StarterPresetFollow}, which gives it the template's present form on the next
 * boot, because a change here would make it stop following its template.
 *
 * A column preset takes only the changed keys, labels, and widths, so a copy of an earlier version keeps
 * the columns it has. A filter preset takes the template's present rules. A config is compared by its
 * canonical text, which leaves out a column's format, because earlier updates rewrote the format of a
 * saved column, and a rule's ID, which a save makes up.
 */
final class V313TemplateCopiesTakeTheirFixes implements MigrationStep
{
    /** The key in a stored source of the record a starter preset keeps. */
    private const string STARTER_KEY = 'starter';

    /**
     * The SHA-256 of {@see canonical()} of every config an install could hold from a version of a fixed
     * template, by the kind and the name the template had then, each with the template's ID. A form the
     * template has now is left out, because a preset that holds it holds the fixes.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const array SHIPPED_FORMS = [
        'column|Audio Review' => [
            'column/audio-review',
            [
                '96000b0cc5382dd09f6a0d0d6e57ea03a29d6d3781b8a91dbe4e964060b7f702',
                'e05cf03cdddd3896e1ae94659e0a408d6232b6cedac97ca1b37abffe567b0e6f',
            ],
        ],
        'column|Audio review' => [
            'column/audio-review',
            [
                '96000b0cc5382dd09f6a0d0d6e57ea03a29d6d3781b8a91dbe4e964060b7f702',
                'e05cf03cdddd3896e1ae94659e0a408d6232b6cedac97ca1b37abffe567b0e6f',
            ],
        ],
        'column|Encoding Details' => [
            'column/encoding-details',
            [
                '5e39ba2fd4f8b0de32d245e1fb2c99cface9adc95d3b512a1bb0c48936fb29d0',
                '72b3eaec54c571009fe20525ed41da5179d7f1fa562d1605765b6c7928b66d9f',
                'a8b8fb256572ce2f789be0f59e4f5f4ee905cea8db679e16db9be96541c51d38',
            ],
        ],
        'column|Encoding details' => [
            'column/encoding-details',
            [
                '72b3eaec54c571009fe20525ed41da5179d7f1fa562d1605765b6c7928b66d9f',
                'a8b8fb256572ce2f789be0f59e4f5f4ee905cea8db679e16db9be96541c51d38',
            ],
        ],
        'column|Episode Anomalies' => [
            'column/episode-anomalies',
            [
                '9180c9d7293126941a9bfce3d25b8f912cf65b38a41e0a762332803cd2bee728',
                'aac71ad12ff3cb535da8583f205e6088d7240d8da8936bdbf2a5d908c7fc0a49',
                'd5c6eaf57f0139b33c4e789b110822abb9279315e93592dd471bd10b57db08b4',
            ],
        ],
        'column|Episode anomalies' => [
            'column/episode-anomalies',
            [
                '9180c9d7293126941a9bfce3d25b8f912cf65b38a41e0a762332803cd2bee728',
                'd5c6eaf57f0139b33c4e789b110822abb9279315e93592dd471bd10b57db08b4',
            ],
        ],
        'column|External IDs' => [
            'column/external-ids',
            [
                '79410a47d48ac33e10a3763dbf03df110f04098fd2615e4daf119aae523b50b7',
                '8dc9348e27c2744682e89b042313cbddff2f13077e2caaf4ba7d267a4ccd4997',
                'fa851e65eec97860a7ea611af7236ed1d2099a52daffd6d09aa2ba6756af43fc',
            ],
        ],
        'column|External ids' => [
            'column/external-ids',
            [
                '79410a47d48ac33e10a3763dbf03df110f04098fd2615e4daf119aae523b50b7',
                '8dc9348e27c2744682e89b042313cbddff2f13077e2caaf4ba7d267a4ccd4997',
            ],
        ],
        'column|Folder Review' => [
            'column/folder-review',
            [
                '41136ccd4b6db0c7d797c894691ac0de2b98e1e24799d17bd0b05d8e44ad197e',
                '4726bc2dfeb5889212ce11fca0a8544f66aa1e7247c397239fb86c03b6cc95a2',
            ],
        ],
        'column|Folder review' => ['column/folder-review', ['4726bc2dfeb5889212ce11fca0a8544f66aa1e7247c397239fb86c03b6cc95a2']],
        'column|HDR and Color' => [
            'column/hdr-and-color',
            [
                '5a2675b901845a7232641627732cfbc43de924c766bcccace812ea4ffaaef2e6',
                'c5a326018706798cb764dfad3ad5e7f7c6b3c3409492fcf5d0fca638b5d83b5e',
                'f00c32f079794cce72aa9a1fc759ad2a6acdfff65011064cdea0a826d7963189',
            ],
        ],
        'column|HDR and color' => [
            'column/hdr-and-color',
            [
                '5a2675b901845a7232641627732cfbc43de924c766bcccace812ea4ffaaef2e6',
                'c5a326018706798cb764dfad3ad5e7f7c6b3c3409492fcf5d0fca638b5d83b5e',
            ],
        ],
        'column|Languages Overview' => [
            'column/languages-overview',
            [
                '66aea4a84d4cc32ca6385c5d7e616990361d65f8c69cb2f48e479b1007837a4c',
                'f5cae8758885444405e92930cf988f23b6f225f2831d3286a0316914b0958797',
            ],
        ],
        'column|Library Links' => [
            'column/library-links',
            [
                '304f2cdf964931780fe09a5e6ebd76d26775f597f777826d56891ed6d96b706c',
                '31c7b103ba21dc56d6071dbe194549305a0b21bee3af8491089c6ef8410712e5',
                '3817332925b32295c95f2ee7327dd01c25d40dd2a57ab262a652db5a9bce4374',
                'b26c5a44d81f84a4e0b2bce3ca4e33383b833cc692082c6777b2b24455489ba5',
                'c694b02f10c61f5fec0d05664f675c240ef259d9209bc48223951ece0f4f6896',
                'ef0ae56da7bc615ff4d0e10dabb1713b9c33a3be13c877e2c7ef327b1aad32e0',
            ],
        ],
        'column|Library links' => [
            'column/library-links',
            [
                'b26c5a44d81f84a4e0b2bce3ca4e33383b833cc692082c6777b2b24455489ba5',
                'ef0ae56da7bc615ff4d0e10dabb1713b9c33a3be13c877e2c7ef327b1aad32e0',
            ],
        ],
        'column|Metadata Compare' => ['column/metadata-compare', ['97eab52f0721f58c7aa6129e3b6f15f8293a84a226cbdaead518550f724b712b']],
        'column|Movie Browser' => [
            'column/movie-browser',
            [
                '0850db002877a805491d16c9a677f01019cbd069a5052db0a12f28bce40f4a06',
                '3a19a881b1f70c34739004d0bff65341e31708b59469841302dd8333168cd621',
                '690729d04c3ea79ba5d05f1381b7b6239bb8f5f6c24cc4611f0f6b85e8998b5c',
                'b7427c7988b4ed7c921e32916f418139ed38871872fe86bfaa9115ff5bb89615',
                'c0fdb0e949a5aaeecd77e879b5a1e2166951eafd83a573490acdadb6d570a736',
                'e98661e3c136cd198a5233e3105f2277fd956a104b8d04756d357df7441dbf1b',
            ],
        ],
        'column|Music Browser' => [
            'column/music-browser',
            [
                '60e843ec1fa1d8befda965307e3fe6c370cfdfa74559f1509393e527752cd696',
                'c604932312df3f3bb100b330eeacfa97b43fac3f5a20f182f2e2aa2947559d2a',
                'f4fb0687ebcf54e1cc20dcdf681567fd58833ddb0145ea037dce1b3d6b7981e3',
            ],
        ],
        'column|Music browser' => ['column/music-browser', ['60e843ec1fa1d8befda965307e3fe6c370cfdfa74559f1509393e527752cd696']],
        'column|People and Ratings' => [
            'column/people-and-ratings',
            [
                '335647cbecea91fccf23f70c9e2e7850240b9295327038a5abb8331bbeb117fa',
                '3a0173c4c8008af2962aa69efaacc80b28a716461b826ee3f98e2aef76bc80c3',
                '726238c754d6e552f48fb679283b3fe5cc2bdf376d1c5e268bf37acc92a4a9e3',
                '88f91875d4ba07fa5892dd7f499d27490c70bfd7013d3f7ebccfeb966c0233cf',
                '8fd56c64436d8a40343b344562d998299dfdbb01b7a33c687528b7860ba9098d',
                'a1b8a40f0d2e24d0759b97f2f6dd9232bd586b49e9f9f9fccf09436362514ac0',
            ],
        ],
        'column|People and ratings' => [
            'column/people-and-ratings',
            [
                '3a0173c4c8008af2962aa69efaacc80b28a716461b826ee3f98e2aef76bc80c3',
                '8fd56c64436d8a40343b344562d998299dfdbb01b7a33c687528b7860ba9098d',
            ],
        ],
        'column|Playback Summary' => [
            'column/playback-summary',
            [
                '0cde6bf624cf3273d2066876b22687fec623d93a4a0bbcdd5fffb18dff8729db',
                '1c102f118595595d2acdfaf66f7c2ea5ac87e77c7de4e029c74be31d52928451',
                '2522bbc84730f21429ac0e3108195fcc3b3f3a7e7dcaed2fc4da323a71761b28',
                '27a92558d48fab01457dcb18da0014bfa9759798381a1588fd051ba367f3cc72',
            ],
        ],
        'column|Playback summary' => [
            'column/playback-summary',
            [
                '1c102f118595595d2acdfaf66f7c2ea5ac87e77c7de4e029c74be31d52928451',
                '2522bbc84730f21429ac0e3108195fcc3b3f3a7e7dcaed2fc4da323a71761b28',
            ],
        ],
        'column|Plex Collections and Labels' => [
            'column/plex-collections-and-labels',
            [
                '75e08411641baf943af87d8aaeeaa6fdc5043827b2de3d3aebfd1bdafe203a3c',
                'd0d9790836f6d201f4a959c36e97affae5f6b11eb1c1e49f1dc0fca261502221',
            ],
        ],
        'column|Plex Details' => ['column/plex-details', ['cc0b532e574e2ebede2f5105216376f761afbb6d3d48dcfe87161fa290f3437b']],
        'column|Plex Metadata Provider' => [
            'column/plex-metadata-provider',
            [
                '085d02911ea079ab9195025fe63f45af058a5e94cb9817ebefa65054e8608f01',
                '392617b0e9e71a2d5e2f40413e699b50b3243c604a244786ba0d7fbea1b50722',
                '652f6756c621ad7807218b19d3d60e6bf8a0860f42fbc1af7d3a6a170dc3bfb1',
                '8117f02e6fadc7b59e01a4a964aeed7222b4014b51b75919bf2a562a2d29a786',
                '838b92f640626ee42be47e3ae9574d284f29cab3b072af336c25353108631194',
                'fc9a86e05fef0cd490171101e7f4eca38148535e9afa1b21ec8209a5b24eed87',
            ],
        ],
        'column|Plex details' => ['column/plex-details', ['cc0b532e574e2ebede2f5105216376f761afbb6d3d48dcfe87161fa290f3437b']],
        'column|Quality Review' => [
            'column/quality-review',
            [
                '6f19426351fa4544818d1f43d1311f3015028b0c714c39381ebef0e3d7beda54',
                '955e85fdb7c6f1425f3fdb43b6a7a536ddf381aa883dec60a16c73a0a4160375',
                'cb207e2725b9d975b88cbcbea394abedc351e7b312862d7537658609e69a07e5',
                'f9fdc41787eae9c3509c7f22694d595e15c397f6120b78968b9c578be4ae77b3',
            ],
        ],
        'column|Quality review' => [
            'column/quality-review',
            [
                '6f19426351fa4544818d1f43d1311f3015028b0c714c39381ebef0e3d7beda54',
                'f9fdc41787eae9c3509c7f22694d595e15c397f6120b78968b9c578be4ae77b3',
            ],
        ],
        'column|Release Dates Compare' => [
            'column/release-dates-compare',
            [
                '4783d1928f04d320c08b71a6f97af3e7a9bbc94daa1725e0d27e73d53c939540',
                '87472c59e516c92988b5ce9bbf1680573e7e7bd3400f89c04778c52d33e67a14',
            ],
        ],
        'column|Release Details' => [
            'column/release-details',
            [
                '0a5bf06d237d70d1a4d80ae1e3202f4e70d02a50c61e44a36a0142c378613e3e',
                '372a2a877d35360449cc80aaf699838afccc35ca7fa1dbada81b883fb0b9d5a0',
                '3ae2822394225acd41c674066453cb8d39c6aa8d921b52eedc8e2c7af0b0b3d1',
                '440a3f65301cefcf070fe3b45d89d533ef7977a296b7e2a53f05ade1a8c85d88',
                '662e9aed837311fe7bcad8a2c0a8df928b3f068429f599b6cb2e5b94470ffa67',
                '83b990a3dd768338b469512ac6e16f03a17152a36c332293a822137ee7838ff1',
            ],
        ],
        'column|Release details' => [
            'column/release-details',
            [
                '3ae2822394225acd41c674066453cb8d39c6aa8d921b52eedc8e2c7af0b0b3d1',
                '662e9aed837311fe7bcad8a2c0a8df928b3f068429f599b6cb2e5b94470ffa67',
            ],
        ],
        'column|Season Consistency' => [
            'column/season-consistency',
            [
                '32a1fcd11af6863d570511b87ee23ef1d4cc17bfb76bf395336f8788d24a0a7b',
                '8cc1ba3bc8d5ec44f9c1916379bd3009c1506b5e81a1504f730e8c147e46d6a9',
                'd48dcfb829c1b3c5895624340042fe4844ddca070aa56879bc831a070407ac41',
                'd669cea478213177d74836e6d0831336c34b26503ee3e67314d9aacb67395611',
            ],
        ],
        'column|Season consistency' => [
            'column/season-consistency',
            [
                '8cc1ba3bc8d5ec44f9c1916379bd3009c1506b5e81a1504f730e8c147e46d6a9',
                'd669cea478213177d74836e6d0831336c34b26503ee3e67314d9aacb67395611',
            ],
        ],
        'column|Series Completion' => [
            'column/series-completion',
            [
                '90712c39ea1a7aa889724871d4681cdda654c0eba031f9949893611aa609e1cf',
                'dee9779b0386ae5963373990df5a5110356586106d2279264baf56d29b975314',
            ],
        ],
        'column|Series completion' => [
            'column/series-completion',
            [
                '90712c39ea1a7aa889724871d4681cdda654c0eba031f9949893611aa609e1cf',
                'dee9779b0386ae5963373990df5a5110356586106d2279264baf56d29b975314',
            ],
        ],
        'column|Storage Review' => [
            'column/storage-review',
            [
                'b47d40a3bae8baea1c020a23e0fe77e98704af2d0fcfcfe6e3060f008e8be208',
                'd74015a6a5f47ed4b4d966c23cbbf85cbf0c64a7b6272996f19cd69dcb5aa6c2',
            ],
        ],
        'column|Storage review' => ['column/storage-review', ['d74015a6a5f47ed4b4d966c23cbbf85cbf0c64a7b6272996f19cd69dcb5aa6c2']],
        'column|Subtitle Review' => [
            'column/subtitle-review',
            [
                '1a17dd8bb826b7f55789cd47065d81128d823eedfa147482f3ab60cc02cd8bb2',
                'dc61100cb49b4bc9510a632806c9a34bb9e34fd3688bb81526fadc9c24a16032',
            ],
        ],
        'column|Subtitle review' => [
            'column/subtitle-review',
            [
                '1a17dd8bb826b7f55789cd47065d81128d823eedfa147482f3ab60cc02cd8bb2',
                'dc61100cb49b4bc9510a632806c9a34bb9e34fd3688bb81526fadc9c24a16032',
            ],
        ],
        'column|TV Episode Browser' => [
            'column/tv-episode-browser',
            [
                '3e794bf5b74dda32510b790864c8a3943473e103360e8b5f119e1ff55fff81fc',
                '405872b07af1f196d37bbf80ccb5548a99a27a441f4a0d7b46ae7a1eefa98b47',
                '60bf526150ac8d7b37e81007c100e4f94e6f425c600c8b54b1ab33d8a5b78600',
                'ce8b7948583d7d41e6b32d68af5da00cc3d467456793739d6ec3b239026d9cf8',
                'dcbb99b5ee7405fa2ff82d2b1b0f6b60665b5c0f69c25c5256c73dcf21de8d51',
                'dde3d4ff66beead64d1126d006447a23cdf21cacf714e2c5c1fb05f99f334078',
            ],
        ],
        'column|Tabularr Metadata Provider' => [
            'column/plex-metadata-provider',
            [
                '652f6756c621ad7807218b19d3d60e6bf8a0860f42fbc1af7d3a6a170dc3bfb1',
                '8117f02e6fadc7b59e01a4a964aeed7222b4014b51b75919bf2a562a2d29a786',
            ],
        ],
        'column|Track Inventory' => [
            'column/track-inventory',
            [
                '697e2236dfae31fc8f952410ea783deff4d0282c934e01a8df93662022db0859',
                'e881eec576480e9df157ea6e4ff92f19757856212477b445e2b015fd115b6dcc',
                'f120e987aaa34e89eeff938f9ab83e526134f70b7c46c3b3e7768376531150f1',
            ],
        ],
        'column|Track inventory' => [
            'column/track-inventory',
            [
                '697e2236dfae31fc8f952410ea783deff4d0282c934e01a8df93662022db0859',
                'f120e987aaa34e89eeff938f9ab83e526134f70b7c46c3b3e7768376531150f1',
            ],
        ],
        'filter|DTS HD audio' => ['filter/dts-hd-audio', ['dbea1b6a3c2b08f1ef3e9db3f149c8548313aa53c09cbf38c6aafd4f558fb1c4']],
        'filter|DTS-HD Audio' => [
            'filter/dts-hd-audio',
            [
                'd42caa0ef3c297ce8f197bdd66b464c538593343476cd9ea208a610c62b3f910',
                'dbea1b6a3c2b08f1ef3e9db3f149c8548313aa53c09cbf38c6aafd4f558fb1c4',
            ],
        ],
        'filter|Large Audio Tracks' => ['filter/large-audio-tracks', ['29ce8570d36889dff7deb45faca5c0ca1cd551676946873cc541ad1c56e311bf']],
        'filter|Lossless Audio' => ['filter/lossless-audio', ['d6a25be5cb0b570b4b41fba0c7ee5a2f463b8e77df962c495b8460a88dbb905a']],
        'filter|Lossless audio' => ['filter/lossless-audio', ['d6a25be5cb0b570b4b41fba0c7ee5a2f463b8e77df962c495b8460a88dbb905a']],
        'filter|Low Bitrate 1080p' => [
            'filter/low-bitrate-1080p',
            [
                'b9fdb51dc5a8938e7fa30b07951585978c6a926f94c734fe327a6cd94ec35ccc',
                'd199f6ef215094d0c2e9b076f7de32410f6555cf499ff6958351606936130130',
            ],
        ],
        'filter|Low bitrate 1080p' => ['filter/low-bitrate-1080p', ['b9fdb51dc5a8938e7fa30b07951585978c6a926f94c734fe327a6cd94ec35ccc']],
        'filter|Mono or Stereo Only on 4K' => [
            'filter/mono-or-stereo-only-on-4k',
            ['a3ad61eb00e908dfdebef2a45194b1b9ad7d11e097d93c36c5d1b4b5299b4f1f'],
        ],
        'filter|Plex Title Mismatch' => [
            'filter/plex-title-mismatch',
            [
                '2403ee6ca65125189b7d2af4355957d35b9ead7532b77b9e4604bfb8bc31f5e8',
                '3e7365bbb20872890b10cff3f7fb141f91f590e63e4aeb17b4b78eaa6ba41e79',
            ],
        ],
        'filter|Sidecar Subtitles' => ['filter/sidecar-subtitles', ['a6b2864a2141ef7f6fa2431bb8a1388ce7913545010b3c4969076f1536ff18f9']],
        'filter|Sidecar subtitles' => ['filter/sidecar-subtitles', ['a6b2864a2141ef7f6fa2431bb8a1388ce7913545010b3c4969076f1536ff18f9']],
    ];

    /**
     * What each fixed template changed, by its ID: a column template's new key, label, and width by the
     * key a column had, a filter template's present config without its rules' IDs, and a new description with
     * the descriptions the template shipped with before.
     *
     * @var array<string, array{columns?: array<string, array{0: string, 1: string, 2: string}>, config?: array<string, mixed>, description?: array{0: string, 1: list<string>}}>
     */
    private const array FIXES = [
        'column/audio-review' => [
            'columns' => [
                'audio.format_commercial_if_any' => ['audio.format_commercial_if_any', 'Commercial Name', '220px'],
                'audio.sampling_rate' => ['audio.sampling_rate', 'Sample Rate', '110px'],
                'audio.bit_depth' => ['audio.bit_depth', 'Bit Depth', '90px'],
                'audio.title' => ['audio.title', 'Track Title', '180px'],
                'calc_audio.max_channels' => ['calc_audio.max_channels', 'Max Channels', '120px'],
            ],
        ],
        'column/encoding-details' => [
            'columns' => [
                'video.bit_depth' => ['video.bit_depth', 'Bit Depth', '90px'],
                'video.encoded_library_version' => ['video.encoded_library_version', 'Encoder Version', '180px'],
                'video.encoded_library_settings' => ['video.encoded_library_settings', 'Encoder Settings', '240px'],
                'video.encoded_date' => ['video.encoded_date', 'Video Encoded', '150px'],
                'general.encoded_date' => ['general.encoded_date', 'File Encoded', '150px'],
                'video.frame_rate_mode' => ['video.frame_rate_mode', 'Frame Rate Mode', '140px'],
            ],
        ],
        'column/episode-anomalies' => [
            'columns' => [
                'entry.name' => ['entry.name', 'Episode Name', 'auto'],
                'calc_volume.avg_file_size' => ['calc_volume.avg_file_size', 'Season Average Size', '160px'],
                'calc_volume.file_size_deviation_pct' => ['calc_volume.file_size_deviation_pct', 'Size vs Season', '120px'],
                'calc_volume.avg_duration' => ['calc_volume.avg_duration', 'Season Average Duration', '190px'],
                'calc_volume.avg_bit_rate' => ['calc_volume.avg_bit_rate', 'Season Average Bitrate', '180px'],
                'calc_entry.file_count' => ['calc_entry.file_count', 'Files on Episode', '130px'],
            ],
        ],
        'column/external-ids' => [
            'columns' => [
                'title.sub_type' => ['title.sub_type', 'Sub Type', '110px'],
                'title.musicbrainz_release_id' => ['title.musicbrainz_release_id', 'MusicBrainz Release', '280px'],
                'entry.musicbrainz_recording_id' => ['entry.musicbrainz_recording_id', 'Recording ID', '280px'],
                'music.musicbrainz_recording_id' => ['music.musicbrainz_recording_id', 'Tag Recording ID', '280px'],
                'music.catalog_number' => ['music.catalog_number', 'Catalog Number', '140px'],
            ],
        ],
        'column/folder-review' => [
            'columns' => [
                'calc_file.parse_state' => ['calc_file.parse_state', 'Parse State', '120px'],
                'calc_file.directory_file_count' => ['calc_file.directory_file_count', 'Files in Folder', '130px'],
                'calc_file.directory_extension_count' => ['calc_file.directory_extension_count', 'Extensions in Folder', '160px'],
                'calc_title.distinct_extension_count' => ['calc_title.distinct_extension_count', 'Extensions in Title', '150px'],
                'calc_title.distinct_directory_count' => ['calc_title.distinct_directory_count', 'Folders in Title', '140px'],
            ],
        ],
        'column/hdr-and-color' => [
            'columns' => [
                'video.bit_depth' => ['video.bit_depth', 'Bit Depth', '90px'],
                'video.hdr_format' => ['video.hdr_format', 'HDR Format', '200px'],
                'video.hdr_format_compatibility' => ['video.hdr_format_compatibility', 'HDR Compatibility', '180px'],
                'video.color_space' => ['video.color_space', 'Color Space', '110px'],
            ],
        ],
        'column/languages-overview' => [
            'columns' => [
                'calc_audio.language_count' => ['calc_audio.language_count', 'Audio Languages', '140px'],
                'calc_text.language_count' => ['calc_text.language_count', 'Subtitle Languages', '150px'],
                'calc_audio.undefined_language_count' => ['calc_audio.undefined_language_count', 'Undefined Audio', '140px'],
                'mediamanager_file.languages' => ['mediamanager_file.languages', 'Media Manager Languages', '200px'],
            ],
        ],
        'column/library-links' => [
            'columns' => [
                'mediamanager_title.status' => ['mediamanager_title.status', 'Media Manager Status', '170px'],
                'mediamanager_title.monitored' => ['mediamanager_title.monitored', 'Title Monitored', '130px'],
                'mediamanager_title.quality_profile' => ['mediamanager_title.quality_profile', 'Quality Profile', '160px'],
                'mediamanager_entry.monitored' => ['mediamanager_entry.monitored', 'Episode Monitored', '150px'],
                'mediamanager_file.quality_cutoff_not_met' => ['mediamanager_file.quality_cutoff_not_met', 'Below Cutoff', '110px'],
                'plex_title.library_title' => ['plex_title.library_title', 'Plex Library', '140px'],
                'plex_title.title' => ['plex_title.title', 'Plex Title', 'auto'],
                'plex_file.file_exists' => ['plex_file.file_exists', 'Plex File Exists', '130px'],
                'plex_file.file_accessible' => ['plex_file.file_accessible', 'Plex Accessible', '130px'],
                'plex_file.has_preview_thumbnails' => ['plex_file.has_preview_thumbnails', 'Plex Thumbnails', '130px'],
            ],
        ],
        'column/metadata-compare' => [
            'columns' => [
                'mediamanager_title.year' => ['mediamanager_title.year', 'Media Manager Year', '160px'],
                'thetvdb_title.title' => ['thetvdb_title.title', 'TVDB Title', 'auto'],
                'thetvdb_title.year' => ['thetvdb_title.year', 'TVDB Year', '100px'],
                'mediamanager_title.original_language' => ['mediamanager_title.original_language', 'Media Manager Language', '190px'],
                'thetvdb_title.original_language' => ['thetvdb_title.original_language', 'TVDB Language', '140px'],
            ],
        ],
        'column/movie-browser' => [
            'columns' => ['video.width' => ['video.resolution', 'Resolution', '100px']],
            'description' => [
                'Shows each movie\'s year, video codec, resolution, duration, size, and the time its file was last modified.',
                [
                    'Shows movie titles and years, the video format and width, the duration, and the size.',
                    'Shows movie titles, years, editions, ratings, and playback details.',
                    'Shows movie titles, years, editions, ratings and playback details.',
                    '',
                ],
            ],
        ],
        'column/music-browser' => [
            'columns' => [
                'music.album_performer' => ['music.album_performer', 'Album Artist', 'auto'],
                'music.track_position' => ['music.track_position', 'Track Number', '120px'],
                'audio.bit_depth' => ['audio.bit_depth', 'Bit Depth', '90px'],
                'audio.sampling_rate' => ['audio.sampling_rate', 'Sample Rate', '110px'],
            ],
        ],
        'column/people-and-ratings' => [
            'columns' => [
                'title.rating_rt_critic' => ['title.rating_rt_critic', 'RT Critic', '90px'],
                'title.rating_rt_audience' => ['title.rating_rt_audience', 'RT Audience', '110px'],
                'calc_title.genre_count' => ['calc_title.genre_count', 'Genre Count', '110px'],
            ],
        ],
        'column/playback-summary' => [
            'columns' => [
                'audio.language_normalized' => ['audio.language_normalized', 'Audio Language', '130px'],
                'text.language_normalized' => ['text.language_normalized', 'Subtitle Language', '140px'],
            ],
        ],
        'column/plex-collections-and-labels' => [
            'columns' => ['mediamanager_title.tags' => ['mediamanager_title.tags', 'Media Manager Tags', '180px']],
        ],
        'column/plex-details' => [
            'columns' => [
                'plex_title.title' => ['plex_title.title', 'Plex Title', 'auto'],
                'plex_file.file_exists' => ['plex_file.file_exists', 'File Exists', '110px'],
            ],
        ],
        'column/plex-metadata-provider' => ['columns' => ['title.certification' => ['title.certification', 'Certification', '110px']]],
        'column/quality-review' => [
            'columns' => [
                'video.format' => ['video.format', 'Video Codec', '110px'],
                'video.bit_depth' => ['video.bit_depth', 'Bit Depth', '90px'],
                'video.bit_rate' => ['video.bit_rate', 'Video Bitrate', '120px'],
                'audio.format' => ['audio.format', 'Audio Codec', '110px'],
                'audio.language_normalized' => ['audio.language_normalized', 'Audio Language', '130px'],
                'general.overall_bit_rate' => ['general.overall_bit_rate', 'Overall Bitrate', '130px'],
            ],
        ],
        'column/release-dates-compare' => [
            'columns' => [
                'mediamanager_title.release_date' => ['mediamanager_title.release_date', 'Media Manager Release', '180px'],
                'thetvdb_title.release_date' => ['thetvdb_title.release_date', 'TVDB Release', '120px'],
                'mediamanager_entry.release_date' => ['mediamanager_entry.release_date', 'Media Manager Air Date', '180px'],
                'thetvdb_entry.air_date' => ['thetvdb_entry.air_date', 'TVDB Air Date', '130px'],
            ],
        ],
        'column/release-details' => [
            'columns' => [
                'mediamanager_file.quality_name' => ['mediamanager_file.quality_name', 'Media Manager Quality', '180px'],
                'mediamanager_file.quality_source' => ['mediamanager_file.quality_source', 'Media Manager Source', '170px'],
                'mediamanager_file.custom_formats' => ['mediamanager_file.custom_formats', 'Custom Formats', '200px'],
                'mediamanager_file.quality_cutoff_not_met' => ['mediamanager_file.quality_cutoff_not_met', 'Below Cutoff', '110px'],
            ],
        ],
        'column/season-consistency' => [
            'columns' => [
                'calc_volume.distinct_resolution_count' => ['calc_volume.distinct_resolution_count', 'Heights in Season', '140px'],
                'audio.language_normalized' => ['audio.language_normalized', 'Audio Language', '130px'],
                'calc_volume.distinct_audio_language_count' => ['calc_volume.distinct_audio_language_count', 'Audio Languages in Season', '200px'],
                'calc_title.distinct_extension_count' => ['calc_title.distinct_extension_count', 'Extensions in Title', '150px'],
            ],
        ],
        'column/series-completion' => [
            'columns' => [
                'calc_title.entry_count' => ['calc_title.entry_count', 'Episodes Defined', '140px'],
                'calc_title.entry_with_file_count' => ['calc_title.entry_with_file_count', 'Episodes with a File', '160px'],
                'calc_title.missing_entry_count' => ['calc_title.missing_entry_count', 'Episodes Missing', '140px'],
                'calc_title.completion_percent' => ['calc_title.completion_percent', 'Title Complete', '120px'],
                'calc_volume.entry_count' => ['calc_volume.entry_count', 'Season Episodes', '130px'],
                'calc_volume.missing_entry_count' => ['calc_volume.missing_entry_count', 'Season Missing', '130px'],
                'calc_volume.completion_percent' => ['calc_volume.completion_percent', 'Season Complete', '140px'],
                'calc_title.total_duration' => ['calc_title.total_duration', 'Total Duration', '120px'],
                'calc_title.total_file_size' => ['calc_title.total_file_size', 'Total Size', '110px'],
            ],
        ],
        'column/storage-review' => [
            'columns' => [
                'calc_file.duplicate_group_size' => ['calc_file.duplicate_group_size', 'Duplicate Copies', '130px'],
                'calc_file.item_file_count' => ['calc_file.item_file_count', 'Files on Item', '120px'],
                'calc_file.directory_file_count' => ['calc_file.directory_file_count', 'Files in Folder', '130px'],
                'calc_title.file_count' => ['calc_title.file_count', 'Files in Title', '120px'],
                'calc_title.total_file_size' => ['calc_title.total_file_size', 'Title Size', '110px'],
            ],
        ],
        'column/subtitle-review' => [
            'columns' => [
                'text.language_normalized' => ['text.language_normalized', 'Subtitle Language', '140px'],
                'text.format' => ['text.format', 'Subtitle Format', '130px'],
                'text.title' => ['text.title', 'Subtitle Title', '180px'],
                'calc_text.language_count' => ['calc_text.language_count', 'Subtitle Languages', '150px'],
                'calc_text.sdh_count' => ['calc_text.sdh_count', 'SDH Tracks', '100px'],
                'audio.language_normalized' => ['audio.language_normalized', 'Audio Language', '130px'],
                'calc_text.undefined_language_count' => ['calc_text.undefined_language_count', 'Untagged Subtitles', '150px'],
            ],
        ],
        'column/track-inventory' => [
            'columns' => [
                'calc_general.track_count_total' => ['calc_general.track_count_total', 'All Tracks', '100px'],
                'calc_video.track_count' => ['calc_video.track_count', 'Video Tracks', '110px'],
                'calc_video.hdr_track_count' => ['calc_video.hdr_track_count', 'HDR Tracks', '100px'],
                'calc_audio.language_count' => ['calc_audio.language_count', 'Audio Languages', '140px'],
                'calc_audio.format_count' => ['calc_audio.format_count', 'Audio Formats', '120px'],
                'calc_text.language_count' => ['calc_text.language_count', 'Subtitle Languages', '150px'],
                'calc_text.format_count' => ['calc_text.format_count', 'Subtitle Formats', '140px'],
            ],
        ],
        'column/tv-episode-browser' => [
            'columns' => ['video.width' => ['video.resolution', 'Resolution', '100px']],
            'description' => [
                'Shows each episode\'s season and episode numbers, video codec, resolution, duration, and size.',
                [
                    'Shows series titles, seasons, episodes, and playback details.',
                    'Shows series titles, seasons, episodes and playback details.',
                    '',
                ],
            ],
        ],
        'filter/dts-hd-audio' => [
            'config' => [
                'rules' => [
                    [
                        'source' => 'audio',
                        'field' => 'format_commercial_if_any',
                        'operator' => 'contains',
                        'values' => ['DTS-HD'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                ],
                'additional_files' => '',
            ],
            'description' => [
                'Finds DTS-HD Master Audio and DTS-HD High Resolution Audio tracks, DTS:X included, by the commercial name MediaInfo gives them.',
                ['Finds DTS audio with the XLL lossless extension.', ''],
            ],
        ],
        'filter/large-audio-tracks' => [
            'config' => [
                'rules' => [
                    [
                        'source' => 'general',
                        'field' => 'video_count',
                        'operator' => 'gte',
                        'values' => ['1'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                    [
                        'source' => 'audio',
                        'field' => 'stream_size',
                        'operator' => 'gt',
                        'values' => ['200MB'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                    [
                        'source' => 'calc_video',
                        'field' => 'total_stream_size',
                        'operator' => 'percent_below_gte',
                        'values' => [],
                        'enabled' => true,
                        'connector' => 'and',
                        'compare_to' => ['source' => 'file', 'field' => 'file_size'],
                        'percent' => '30',
                    ],
                ],
                'additional_files' => '',
            ],
        ],
        'filter/lossless-audio' => [
            'config' => [
                'rules' => [
                    [
                        'source' => 'audio',
                        'field' => 'compression_mode',
                        'operator' => 'eq',
                        'values' => ['Lossless'],
                        'enabled' => true,
                        'connector' => 'or',
                    ],
                    [
                        'source' => 'audio',
                        'field' => 'format',
                        'operator' => 'eq',
                        'values' => ['PCM', 'ALAC'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                ],
                'additional_files' => '',
            ],
            'description' => [
                'Finds lossless audio tracks, such as FLAC, ALAC, PCM, WavPack, Monkey\'s Audio, TrueHD, and DTS-HD Master Audio.',
                [
                    'Finds FLAC, ALAC, PCM, WavPack, Monkey\'s Audio, or TrueHD tracks.',
                    'Finds FLAC, ALAC, PCM, WavPack, Monkey\'s Audio or TrueHD tracks.',
                    '',
                ],
            ],
        ],
        'filter/low-bitrate-1080p' => [
            'config' => [
                'rules' => [
                    [
                        'source' => 'video',
                        'field' => 'resolution',
                        'operator' => 'eq',
                        'values' => ['1080p'],
                        'enabled' => true,
                        'connector' => 'and',
                        'track' => 'same',
                    ],
                    [
                        'source' => 'video',
                        'field' => 'bit_rate',
                        'operator' => 'lt',
                        'values' => ['2Mbps'],
                        'enabled' => true,
                        'connector' => 'and',
                        'track' => 'same',
                    ],
                    [
                        'source' => 'video',
                        'field' => 'bit_rate',
                        'operator' => 'gt',
                        'values' => ['0'],
                        'enabled' => true,
                        'connector' => 'and',
                        'track' => 'same',
                    ],
                ],
                'additional_files' => '',
            ],
        ],
        'filter/mono-or-stereo-only-on-4k' => [
            'config' => [
                'rules' => [
                    [
                        'source' => 'video',
                        'field' => 'width',
                        'operator' => 'gte',
                        'values' => ['3840'],
                        'enabled' => true,
                        'connector' => 'and',
                        'track' => 'same',
                    ],
                    [
                        'source' => 'video',
                        'field' => 'format',
                        'operator' => 'neq',
                        'values' => ['PNG', 'V_MJPEG', 'JPEG'],
                        'enabled' => true,
                        'connector' => 'and',
                        'track' => 'same',
                    ],
                    [
                        'source' => 'calc_audio',
                        'field' => 'max_channels',
                        'operator' => 'gte',
                        'values' => ['1'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                    [
                        'source' => 'calc_audio',
                        'field' => 'max_channels',
                        'operator' => 'lte',
                        'values' => ['2'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                ],
                'additional_files' => '',
            ],
            'description' => [
                'Finds 4K video whose audio tracks all have two channels or fewer, leaving out cover images stored as video tracks.',
                ['Finds 4K video whose audio tracks all have two channels or fewer.'],
            ],
        ],
        'filter/plex-title-mismatch' => [
            'description' => [
                'Finds titles that Tabularr names differently from Plex.',
                ['Finds titles whose library name differs from the Plex title.'],
            ],
        ],
        'filter/sidecar-subtitles' => [
            'config' => [
                'rules' => [
                    [
                        'source' => 'file',
                        'field' => 'file_extension',
                        'operator' => 'eq',
                        'values' => ['srt', 'ass', 'ssa', 'sub', 'vtt', 'idx', 'sup'],
                        'enabled' => true,
                        'connector' => 'and',
                    ],
                ],
                'additional_files' => '',
            ],
        ],
    ];

    public function targetVersion(): int
    {
        return 313;
    }

    public function describe(): string
    {
        return 'Bringing the fixes of the column and filter templates to the unchanged presets saved from them';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin bringing the template fixes to the saved presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the template fixes of the saved presets: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $count = $changed->getValue();
            $logger->info(($count === 1 ? 'A preset saved from a template takes' : $count . ' presets saved from a template take') . ' the fixes its template took, because nobody changed it.', $category);
        }

        return Result::success('The presets saved from a template hold their template\'s fixes, or what a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The canonical text of a stored config of a kind: a column list with each column's format left out,
     * or a filter's rules with each rule's ID left out, every object with its keys sorted, so a config
     * that differs only in the order a save wrote its settings in, in a format an update rewrote, or in
     * the IDs a save made up is the same text.
     */
    public static function canonical(string $kind, mixed $config): string
    {
        if ($kind === 'filter' && is_array($config)) {
            $rules = is_array($config['rules'] ?? null) ? $config['rules'] : [];
            $config['rules'] = array_map(static function (mixed $rule): mixed {
                if (is_array($rule)) {
                    unset($rule['id']);
                }

                return $rule;
            }, $rules);
        }
        if ($kind === 'column' && is_array($config)) {
            $config = array_map(static function (mixed $column): mixed {
                if (is_array($column)) {
                    unset($column['format']);
                }

                return $column;
            }, $config);
        }

        return Json::encodeValue(self::sorted($config), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? '';
    }

    /**
     * Rewrites each unchanged preset saved from a fixed template and returns how many it rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, kind, name, config_json, description, source_json FROM ui_presets WHERE kind IN ('column', 'filter') ORDER BY id",
            [],
            'Read the column and filter presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }

        $changed = 0;
        foreach ($read->getValue() as $row) {
            $stored = RowCast::string($row['config_json'] ?? null);
            $description = RowCast::string($row['description'] ?? null);
            $fixed = self::fixed(RowCast::string($row['kind'] ?? null), RowCast::string($row['name'] ?? null), $stored, $description, RowCast::string($row['source_json'] ?? null));
            if ($fixed === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, description = :description, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$fixed['config'], SQLITE3_TEXT],
                    ':description' => [$fixed['description'], SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save a preset with its template\'s fixes',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Brought the template fixes to the unchanged presets.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The config and the description a preset takes, or null for a preset this step leaves as it is: one
     * no fixed template shipped under its name, one whose config is no form an install saved, a starter
     * preset that follows its template, and one that already holds the fixes.
     *
     * @return array{config: string, description: string}|null
     */
    private static function fixed(string $kind, string $name, string $stored, string $description, string $source): ?array
    {
        $shipped = self::SHIPPED_FORMS[$kind . '|' . $name] ?? null;
        if ($shipped === null || self::isFollowingStarter($source)) {
            return null;
        }
        [$template, $forms] = $shipped;
        $config = Json::decodeValue($stored, $problem);
        if (!is_array($config) || !in_array(hash('sha256', self::canonical($kind, $config)), $forms, true)) {
            return null;
        }
        $fix = self::FIXES[$template];
        $newConfig = $kind === 'column' ? self::withColumnFixes($config, $fix['columns'] ?? []) : self::withRules($fix['config'] ?? null, $config);
        $text = $newConfig === null ? $stored : (Json::encodeValue($newConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? $stored);
        $newDescription = isset($fix['description']) && in_array($description, $fix['description'][1], true) ? $fix['description'][0] : $description;

        return $text === $stored && $newDescription === $description ? null : ['config' => $text, 'description' => $newDescription];
    }

    /**
     * The columns with each fixed key, label, and width, each column keeping its other settings and its
     * place.
     *
     * @param array<array-key, mixed> $columns
     * @param array<string, array{0: string, 1: string, 2: string}> $fixes The new key, label, and width, by the key a column had.
     * @return list<mixed>
     */
    private static function withColumnFixes(array $columns, array $fixes): array
    {
        return array_values(array_map(static function (mixed $column) use ($fixes): mixed {
            if (!is_array($column) || !is_string($column['key'] ?? null) || !isset($fixes[$column['key']])) {
                return $column;
            }
            [$column['key'], $column['label'], $column['width']] = $fixes[$column['key']];

            return $column;
        }, $columns));
    }

    /**
     * The filter's present config, each rule with an ID the builder finds its row by, or null when the
     * template's rules did not change.
     *
     * @param array<string, mixed>|null $present
     * @param array<array-key, mixed> $stored
     * @return array<string, mixed>|null
     */
    private static function withRules(?array $present, array $stored): ?array
    {
        if ($present === null) {
            return null;
        }
        $rules = is_array($present['rules'] ?? null) ? $present['rules'] : [];
        $number = 0;
        $present['rules'] = array_map(static function (mixed $rule) use (&$number): mixed {
            $number++;

            return is_array($rule) ? ['id' => 'rule_v313_' . $number] + $rule : $rule;
        }, $rules);
        $present['additional_files'] = $stored['additional_files'] ?? ($present['additional_files'] ?? '');

        return $present;
    }

    /** Whether the stored source holds a starter record, which {@see \App\Web\Services\StarterPresetFollow} reads. */
    private static function isFollowingStarter(string $source): bool
    {
        $decoded = $source === '' ? null : Json::decodeValue($source, $problem);

        return is_array($decoded) && is_array($decoded[self::STARTER_KEY] ?? null);
    }

    /** The value with the keys of every object sorted, and every list in its own order. */
    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::sorted(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
