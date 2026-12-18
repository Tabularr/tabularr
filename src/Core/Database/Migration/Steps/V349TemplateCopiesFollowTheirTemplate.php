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
 * v348 to v349: every saved copy of a column, filter, or style template that nobody changed keeps the
 * template's ID and the fingerprint of what it holds, so it follows its template from now on.
 *
 * Until this version only a starter preset saved by a new install since 2026-12-02 kept a record of its
 * template. A copy a person added from Templates, and a starter an earlier version saved, kept none, so a
 * fix of a template reached such a copy only through a schema step of its own. From this version every
 * copy keeps a record, and {@see \App\Web\Services\TemplateCopyFollow} gives a copy nobody changed its
 * template's present form at the next start, so a fix of a template is a change of its file and nothing
 * else.
 *
 * This step gives a record to each saved copy that holds a form a template had: its name is one the
 * template had, its description is one the template shipped with, its config is one an install can hold
 * of that template after every earlier step, and its source, when it has one, says it came from that
 * template and nobody changed it. {@see FORMS} lists those forms. A copy at no form listed there is one a
 * person made or changed, and stays a plain preset that follows nothing, because a person's preset is
 * theirs. A starter preset's record from before this version is kept, in the new form, when the starter
 * still holds what it was saved with and a name its template had, and is dropped otherwise, because a
 * person who renamed a copy made it their own.
 *
 * The record's saved fingerprint is that of the copy as it is. Its template fingerprint is that of the
 * template file as this version ships it when the copy holds the form that file saves as, which
 * {@see PRESENT} lists, so the copy stays as it is until a later version changes the file, and is that
 * of the copy as it is otherwise, so the copy takes its template's present form at the next start.
 * The fingerprint and the forms are written here as this version computes them, so a later change of the
 * live code leaves this step as it is.
 */
final class V349TemplateCopiesFollowTheirTemplate implements MigrationStep
{
    /** The key in a stored source of the record every copy of a template keeps from this version. */
    private const string RECORD_KEY = 'template';

    /** The key in a stored source of the record a starter preset kept before this version. */
    private const string STARTER_KEY = 'starter';

    /** What the source of a preset that comes with the app says, as {@see \App\MediaTable\Presets\PresetSource::included()} wrote it. */
    private const string AUTHOR = 'Tabularr';
    private const string LICENSE = 'AGPL-3.0-or-later';
    private const string INCLUDED = 'included';

    /**
     * By template, as its kind and its ID: each name it had, the SHA-256 of each description it shipped
     * with, and the fingerprint of each config an unchanged copy of it can hold at schema 348, as
     * {@see fingerprint()} computes it.
     *
     * They were computed from the git history of `web/assets/templates`: every form of each template
     * shipped at a commit that changed a template went into a database at that commit's schema as a copy,
     * went through every later step that rewrites saved presets, steps 251 to 277 both as they ran and as
     * they run now, and the forms that came out are listed. A template this version no longer ships is
     * left out, because a copy of it has nothing to follow.
     *
     * @var array<string, array{names: list<string>, descriptions: list<string>, configs: list<string>}>
     */
    private const array FORMS = [
        'column/audio-review' => [
            'names' => ['Audio Review'],
            'descriptions' => ['45cad7bd7d0c1719e32067a9fc3a00bb36d3539181477950304cb0b1cd9c297f'],
            'configs' => ['3a7d26b513ad2002bbb13f9a191be79abc1a9a106139881f828e4989b6d0f455', 'de1800e13769f6e4d82270c623e3f85b75954010764aba8032b75e05930ce9d1'],
        ],
        'column/audio-tracks' => [
            'names' => ['Audio Tracks'],
            'descriptions' => ['625c78b45265caa9bb48eb73d35355f32a1648fcbafc892404f5cc8c81b41dac'],
            'configs' => ['a8b69290fbaf5dc4afb15ac53f316285fbe54048d0e4d79b86b0ce5c9861d649'],
        ],
        'column/custom-formats-and-score' => [
            'names' => ['Custom Formats and Score'],
            'descriptions' => ['d220c38df06b4db1e2d5462ee0e47b1d2a8dfe29caf29ba5eeffe2fdc0973510'],
            'configs' => ['0845a9ef3daa530bde4c970f167327d44acb7b923509a47502ca278d7a9e87a0', 'da2e72deb53cb2ef3458d2568a9cc39bcdd0af8754f2d9fce52b1e3d98ef62e8'],
        ],
        'column/default-and-forced-tracks' => [
            'names' => ['Default and Forced Tracks'],
            'descriptions' => ['fc67bc62fddba093f49faca9517b99c7eb028e5c525c17c4cfc655c75fa9a767'],
            'configs' => ['8a0b924eca929981f89826126c0d949c0b73a918d8223874821766bd08243354'],
        ],
        'column/emby-details' => [
            'names' => ['Emby Details'],
            'descriptions' => ['34ae91dc67608aa0451fb24c9865bde2d761bd6264ab3b7f1f018ae2042a0d09'],
            'configs' => ['0ed3e84bb627fbfa39c50687ca60a8776e5a7df3204bc73dcac59f0ca5bf52cc'],
        ],
        'column/encoding-details' => [
            'names' => ['Encoding Details'],
            'descriptions' => ['98b36fd3c36202eddff543c31b8c11f49620404b2a8b8d6f247ad65be35cf42a'],
            'configs' => ['947b580e82280a77d7d43f1844b0cdbb3647d7adde4f72dee0f1d3803188fa45', 'd70a5e27f7f0caab7f69eb86d9bc09e228f1a721694418fab7197935609a6124', 'd9a2dc2559664623511f113cd695956be0db8b94a43c5b3d8f9c0d472ecd3028'],
        ],
        'column/episode-anomalies' => [
            'names' => ['Episode Anomalies'],
            'descriptions' => ['0173bd1a7a9978c35f82f29f3948ddc8aaffc1259bec97e03760fa669b4d449c'],
            'configs' => ['58bb5bdf40cdd0d1c1b95e5cf6b4ab66133e69d4b4c69ddc5b7e6b2c1a48322f', 'cb3634aca65d3aa90f5840e977fe32b3d7c69904f45af2e5ec61f2710a23f768'],
        ],
        'column/external-ids' => [
            'names' => ['External IDs'],
            'descriptions' => ['1be5f250a323dc4eac2dc020a755b53594d05a00be2f35173c6d70785e605bf6'],
            'configs' => ['51e821b0c509c496272ea91c3f4a6b00cdfbc1a13fa4acf41787bca6b1851c7e', '6e7182bc6c22903ef5baa00ba5fc4d9c4c4b649896d382ad69926298b8425ae5', '920526f40c722db74a4650b519575014b36a19908095f805d4f8b7d8bd6f0443'],
        ],
        'column/file-basics' => [
            'names' => ['File Basics'],
            'descriptions' => ['7775034c20ddd2b7dcd13b38098d6be57c757e453ba5bbea96a676149d55168e'],
            'configs' => ['84a99ff8c97c95e78edf85223fcfa7f73e1d911a1dd028f93fe680d1974ddcd2'],
        ],
        'column/file-timestamps' => [
            'names' => ['File Timestamps'],
            'descriptions' => ['d2d8d02ff35b88f1bf7aeccb46115310a94101f957252cdc8f262d1e4afcd7bf'],
            'configs' => ['6d317d23479803c3d4e4a1369134785d0febd07b7cd0da7b66db182133475901', 'c64eda48fee379c92a7a7e8e5ebfdabc3a58fc4171c4e77e46ffd318beaa9521'],
        ],
        'column/folder-review' => [
            'names' => ['Folder Review'],
            'descriptions' => ['75ed488be861a07fd8b856a330b69514b2971238fff57c7c3cfe57d2f08bb033'],
            'configs' => ['c0827f8d13b1099601f8d5b6a82d9363aed19ac39fba412de62c8310395061b7'],
        ],
        'column/hdr-and-color' => [
            'names' => ['HDR and Color'],
            'descriptions' => ['e9ba583d457bfded94a6370979ad3b044dbff24fb1cafcacff24f2aa956ba7db'],
            'configs' => ['22e31d64863ade7cfc6f589a3c7c3b197bc157fa9ea46056633eb62d1850d89b', '4840af4f898467fced86b7022fa6810dbf869e4678e0b8ee1d3878a5531a0dde', 'ece03e29df08668d87c5c0b22b79ed8870f38ff0c9646462026f3a2a91d5ef3e'],
        ],
        'column/jellyfin-details' => [
            'names' => ['Jellyfin Details'],
            'descriptions' => ['c4e5fc1efd60cd82a7a96a7b2ce5601cf86f35f3533891806f85a4e42e569c29'],
            'configs' => ['1621d86877f782acf88d6caf2e0a9c499a1595ebc19bbbc98fdf8d11e29b156a'],
        ],
        'column/languages-overview' => [
            'names' => ['Languages Overview'],
            'descriptions' => ['46416d37d3231388730a426fe822066b6c5240f5bd16600bbb0237bf1b2239dc'],
            'configs' => ['373f042da89f01f459a7c3e06f081dfea1aab71615380172fa8dedca161acce5', 'f351781d7b7194a69970f0d371b26647ae6c8f2e6028502c79f9705f6470a483'],
        ],
        'column/library-links' => [
            'names' => ['Library Links'],
            'descriptions' => ['c067faea9a6a46c075d1a697ef1ea721d09abb4892e7d74862ece743dcc63d7e'],
            'configs' => ['3cef17486ee85c3bad7773545e1b5fa06f92772bde1c057195caf4b57a15d200', 'e6e294b8c8a8c98abfd2f5d7b3a49a055f0a743ff275d3a356705e7fda1e2411'],
        ],
        'column/media-tracks' => [
            'names' => ['Media Tracks'],
            'descriptions' => ['18a5cc009f069e32d41433f3fe3cbc8180a7eaeb837a95706ce468c55b16fcd9'],
            'configs' => ['45387b0ecffe27adfbdee0ebeb0addceceef61debee521acc5f40b362611d363', 'c363ed9eaeb945a4702a4b48d2a3eaa6ad6f1b5ea38eb242cad02928d97de682'],
        ],
        'column/metadata-compare' => [
            'names' => ['Metadata Compare'],
            'descriptions' => ['7bc5daf911c5a83d920f9b64a02661780a4fc245785c064ce07b505605134f25', 'dd3125c64117864c6d9f0356387e4e3651af965c5f63e0a9ca53595833e5d626'],
            'configs' => ['521700561d4ff148cbdb8ae21c344a2b72dc12c2138b4007ec46e75691f85006', '80546a0a868e7fb6d987ab207aa11750ae9e74ae54ce3aee2598a8259302245b'],
        ],
        'column/movie-browser' => [
            'names' => ['Movie Browser'],
            'descriptions' => ['d965c9e0608a024cae3bcce4300ad823f1f47b7403f9b415726707d8bcd342b4'],
            'configs' => ['0519d74257fc0375240abe39cbfc343826d88ddf074c4714aec159159401351a', '7d47b5a223d9ea4d6f0e54fc531d2d69f8dc9f277f0d81dc0a506f35fef8c4f5', 'cdf274c72a4ba57c1ac661faea76230f899fa5e447d5422d3749c56ca87ab1ce'],
        ],
        'column/music-browser' => [
            'names' => ['Music Browser'],
            'descriptions' => ['37b8f79a1d52a616eedc22a56373c89c9c644dc3ff0eaf1fcdc3f2f42243a47b'],
            'configs' => ['1ce44f57b1d72b23855056e455c659115989fd19f11d2204d5127905c996ddf6', 'b90da22e63d38415c44915240b4de0890af823aaa32925537b82f6bd457ff135'],
        ],
        'column/people-and-ratings' => [
            'names' => ['People and Ratings'],
            'descriptions' => ['fe6f7e803458ab177c41b27342d082c96a21747586f726b4f3c7b79650f2d97c'],
            'configs' => ['2684086b3d177321b847b30aca7822269223e4d055429838fd916a5630905dbd', 'c0904bb437d248862d92b5d97c1107e189940d2cae55189637c9035f134202d8'],
        ],
        'column/playback-summary' => [
            'names' => ['Playback Summary'],
            'descriptions' => ['d4f7894e1b1aa51d00c53269e30f78db99fcfb547fd41bb9a0a8b6ecb1de0b38'],
            'configs' => ['29deecc05282178cdad2fd23d14b16b0d456f624f815ac89953a6bacb44b4e3e', '40727f33dbf514ddc4ccc2510e53606c1c19de318859b36a556540b123007661', '5d3a8c5fd53a6c1c736e83ca87008e21b8a547181db74b61a7f9d4caf3843384'],
        ],
        'column/plex-collections-and-labels' => [
            'names' => ['Plex Collections and Labels'],
            'descriptions' => ['363ddec0d0ecd59a43f2585a92424dea20ac4a024d2ed7ca52725277c36ef5e1'],
            'configs' => ['11f8f02f46b317aa6f4019b2f515cce5d53880105571b10718e315e3aff4b83f', '899e948ec7280f010e7f355cb9f4f3a8a30b5e3f270fc21d7bd8953b5cc6f2c3'],
        ],
        'column/plex-details' => [
            'names' => ['Plex Details'],
            'descriptions' => ['34416d7db9c196f5bb8837451b0f1effe2c2d13d09197479bfd5267b6d097083'],
            'configs' => ['3b87ec2c466ab8e07bb4f019624edde279112a3a52e973ddf8ec79bdd14f7916'],
        ],
        'column/plex-metadata-provider' => [
            'names' => ['Plex Metadata Provider', 'Tabularr Metadata Provider'],
            'descriptions' => ['5f3e06aa37c0f84cd0638b26404eb741212da160ed3f33f96afd6e4057028e77', '8dc33698f63f9f4e6d7d7c246b9c0e40cadffc20a1e522e03aa29c7da2b8dca6', 'bae937292a9a5a148c92cf42984a89e9a8ca2566c9b55a302d928f3d090315e4', 'fd7b5c76f4878c3c02c1d53f7ef4d2ca7e36034ad58640df68f47c0450c34b5e'],
            'configs' => ['52e5b0c20104ed89c1123d29e2812a7c5c49284a717d0c0ee3f597f3d187168a', 'f5467f60412b77f67c5aa83a282d44f97c1e649fc3c45fa3af09c06dca021895', 'fa7cc052462ab2fc7675da008eb9e5c182515a0b9422c4bdaaf24d02afb2f8e6'],
        ],
        'column/quality-review' => [
            'names' => ['Quality Review'],
            'descriptions' => ['c1ae17d368cbbcbf12be4188aaa61657645f0e2bbc1a86c37206b11ee087e384'],
            'configs' => ['2346ed520db8352b261a95920db2fc4f2bf67b83b4f9dca6c9ee89ba9e9e679a', '73983511e2962d1a8858bd347b18bc05973c1969145469f07078ab4b45fff263', 'a343e7c018eed783ecf3a6cb274c9b608d06ed1b4875542e195ee4d53707c579'],
        ],
        'column/release-dates-compare' => [
            'names' => ['Release Dates Compare'],
            'descriptions' => ['9222d9b6eb24a5e3640006351ab69d33e2e95d0029d8cc61bcfcb9ceb16c9b51', 'f2a40db40ed456c4b5f1bf468912580a3d978acd154c1f740b17a62cee9d7790'],
            'configs' => ['35128cebdef820182e5a5a49e57425d9a323de040bea5a5c29fc5173ad26e1dc', '45ed126af4eb5fdef2d0ace22afec4e4451f37ba039860e77ad0bfa6081f49ea', 'e6abe8d65a91398a74287b819cf3cc2c1fdc79c073bb0fbcc0ff62b22759e429'],
        ],
        'column/release-details' => [
            'names' => ['Release Details'],
            'descriptions' => ['d7d829637897cbf52c1d72aff1b9830e2671bcb15194a4f6125f0ddbe43b3100'],
            'configs' => ['cae7e365140ddecae831df241e52623dcd8bb1823ef15f94e3f86a7edd8061eb', 'd94e70d2fcbada267296328ad02f7789546e57cdeb86479e62afe46e12cc4418'],
        ],
        'column/season-consistency' => [
            'names' => ['Season Consistency'],
            'descriptions' => ['93023e96c5ec4bf6333e5ed05ca3d94d5e9fc2a5a05512ac75c20962549cf998'],
            'configs' => ['470f4942d9dd0f4437472d1fd92c28d4667c8dc78972aa0e1260317f53ab6068', '65f30ed9a8ca3ae86296a1fa211de568e362ab068bcc242d392599ba223e738c', '796a616886ade849daf23cbbabc8a498cb6770508f1cd07b6dce5f1b252f6ce9'],
        ],
        'column/series-completion' => [
            'names' => ['Series Completion'],
            'descriptions' => ['f1aeaea46299ebcc5f910ebfbb446af9da57d5841cae5be4e21919fc4ae83ca8'],
            'configs' => ['04eebceb37ff1d1f9aa9dc68f6a2e5dac0773c6fc5ade6c332001d41061dc5cb', '835c5a4afb58f9e31adab13ac4dc6ed14d2fe6be50aa71b8bac0931f2ebbd73b'],
        ],
        'column/storage-review' => [
            'names' => ['Storage Review'],
            'descriptions' => ['f0c55f748cded46f1cffb5f4c692bf318393f0d7ae80e535089326e480ad1620'],
            'configs' => ['77bcc0efbbc0356a5e6bddf4d99e8b5b6a320d09fa2f0f1703c8d28b40be3974'],
        ],
        'column/subtitle-review' => [
            'names' => ['Subtitle Review'],
            'descriptions' => ['b1b965df01f46057c83ea95d5e799a3c5e111ce86ff156273aad158aaa0fcd7a'],
            'configs' => ['64de838296be313d2f7faf12b637903151044aecff968381f428b8308d5ead76', '8158aa697997e40bf4f950debea7e85ed50b514903861843cb8fa69dba5a58eb'],
        ],
        'column/subtitle-tracks' => [
            'names' => ['Subtitle Tracks'],
            'descriptions' => ['e7d23fee02e5d5148992ab223470f84828d1382436a5ebb9c24fc8a9e1f913aa'],
            'configs' => ['e2e54469822ba2dfe6a27f58031d08b2f06e1d65ba942056224cba9a6395fb79'],
        ],
        'column/track-inventory' => [
            'names' => ['Track Inventory'],
            'descriptions' => ['cbee7dfb3c767633ea4021946698e3ba6218795895847ddd28a3688b3b12f4cb'],
            'configs' => ['78effe772b450f1b3dc4635513969966d36a3aa2a535552861208f090888b04b', 'deca4e7440de5bf87aa49f565ac4a7a31df96abd6b82a6a94eddf6278c1f3774', 'e34d8bde704b56309c0cdff3e5f354cace98d42aaa2d7da62bd179c64a0e31bb'],
        ],
        'column/track-titles' => [
            'names' => ['Track Titles'],
            'descriptions' => ['0ad99ee364a9e05bf515e5740a98e6125da8b23348b60939752abed2a5c538f1'],
            'configs' => ['0d01eabe1bf839171cda7f3d37cfe867662e7a87b044b83f1a2651709aa468c3', '7e042007d00955fee268bf8a6bc230a81f2047fbda6d6633c0f0ee0b9651f033'],
        ],
        'column/tv-episode-browser' => [
            'names' => ['TV Episode Browser'],
            'descriptions' => ['9fbea5e7ec783a3a81a7470bc448d79292f6b50946fe8ea022793e2e6fe2b5d2'],
            'configs' => ['615428b292553bac48c1400df52299396e1af3fcc4492cba0fef68c0ad8d9b68', 'e0075963c4e3869169705bb431115b785103c49d4895f4858fc2cb6d43d46950', 'ecea26cdaf6f53baf4977e707ef1739e58356708f06f51a4c69a5d6fb9703511'],
        ],
        'column/video-tracks' => [
            'names' => ['Video Tracks'],
            'descriptions' => ['be18118401f960af2c8b2fb54bd2322f9d4ba7ec5e71b66e2d467eb91c0b9355', 'fe53dfd842694b249f15f1486804a74e9ef95e0d487672d9ee3c4e0581e81e46'],
            'configs' => ['5380145429497c4bb423dac6ba8c355514006ce99ddcef1c3872f45abc0ec0f5', '6216ce2fa4c52c863808badac77278bfcdf16c71f46f219d0c4898131e21ee5a'],
        ],
        'filter/10-bit-video' => [
            'names' => ['10-Bit Video'],
            'descriptions' => ['e4a3d4241676b41a3ee9c82266713a7322a4cfb52a5bfa8681a9209534cb98f1'],
            'configs' => ['7cf8265489db71849bdc6e921fa81132004e5be0c12b7ca9aac40330b4262a28', '98f1e571b197a11ee8779be261a45053230233b188853b615343f238cdd8d091'],
        ],
        'filter/1080p-video' => [
            'names' => ['1080p Video'],
            'descriptions' => ['9139994d2b05623a75232d45161f04a615ade9c4bb558a4d06537111fc0a90e4'],
            'configs' => ['972678cd967f39d65cf2e05390d21b941914fbdb0fae55ceb0848d709c3a0816', 'b8cbe4f1c2b996c2a182bf9ef1b780dab4153ab527fecb8740ff920304b00704'],
        ],
        'filter/12-bit-video' => [
            'names' => ['12-Bit Video'],
            'descriptions' => ['868756b0af1b1dca1dbce5ce5aff58420b628efc3168013545030dc2dfc099aa'],
            'configs' => ['81b6e385a86d69214b20426eeb60b62034e5766c0e597f06e7d81415e7c12c85', 'd74397c0e7d603fea2bdbb8030c26a4680d7ae254881074e3185dc28c339153c'],
        ],
        'filter/3d-releases' => [
            'names' => ['3D Releases'],
            'descriptions' => ['1e7128dfaa6f2ce8cfdd5ed92f8f1af93a5c45930d8b1cbd7dfe3b14f240f0a5'],
            'configs' => ['0edbec8d28581aac451d30424114839f430667ba31da76d124ec7418eea5254c', 'c5297bb728c0cc436708af78933100859479daa2b4defdd249f55b637739284c'],
        ],
        'filter/4k-episodes' => [
            'names' => ['4K Episodes'],
            'descriptions' => ['c4ddce4f5385ec038ca1f8b40bd6a91a67aa803d08e32b21cf39ba2136f453e5'],
            'configs' => ['9c6107a3ca57ac6a4b6bcad384e11f969fa7e623c394b8c43726f174570a512d', 'de72712874e3f9def50011f665ce42237ab126d1301c85aa45ffe982a217804b'],
        ],
        'filter/4k-films' => [
            'names' => ['4K Films'],
            'descriptions' => ['b898abf2f73b894fa6ca6363d69a8c59e1e80cdd29921813204e5203682dbb22'],
            'configs' => ['3b0eb32483b70498ed2219f54ae62a28db3dab8d7f07d5aeaa9426d4aa8a3fb4', 'b73de0ae87413b567feb2dea98fd390b60e9404ef3691975889b806c026ff3be'],
        ],
        'filter/4k-movies' => [
            'names' => ['4K Video'],
            'descriptions' => ['1645b1060439ebd11cf8930bb08e095682865cefd4182472210d4ab51bd51e2c', 'e4cb312870b79afc96cc08540c642244d743c15e83e8a290b1329aadeeb4e7fa'],
            'configs' => ['51b174a6986f9b931e7f508b6d7e9f697477dd87df6438dfbd770e89bc36abd4', '6baf67b0fa4e773b0c2d8fb5036a481f2acc5b10c1f2038fdcc46c72ac176dec', 'a4eeebf52cb088b9c31288f55a6b3273a001538d375c161f863f4afcc33cfe29'],
        ],
        'filter/4k-without-hevc-or-av1' => [
            'names' => ['4K Without HEVC or AV1'],
            'descriptions' => ['eb395c40ae6e6bcba4025b8316534bbad2a534a7ad1c2cc18ef1d94686fe4921'],
            'configs' => ['07618b1f05de2824f60c565cd54e397d5cb39ef315fff0c6436ef78732e24624', '0d9843a831145970569a15d6d309e4042ac67f43424a9ecf78f5acb2f15720a5', 'd609c546b1d3f22e974db83d3df9ed8ade49f352e2ca2a1a23f58eb35f172fe2'],
        ],
        'filter/720p-video' => [
            'names' => ['720p Video'],
            'descriptions' => ['72b1a96fa3e0ab9e4b503380c8185c8761ea1f1ff51d8b9dae6a728c91fd7e08'],
            'configs' => ['3d0f9892b2882833d66ea4335d3d44bf7266239b30cf0340305e60eddca7a145', 'ac4d3ae41102e9e081e629b36f3fb044aff48a85fcff82ffb6c90f11e4f12796'],
        ],
        'filter/8-bit-4k' => [
            'names' => ['8-Bit 4K'],
            'descriptions' => ['adab13a4e98365abbbd144b6637cf07a7f8a287a6a4e760749983604ef4d750a'],
            'configs' => ['090fad5d00c580683b772d65d183af5868915cf9c09e34dadcbd207b1ed7604f', '5b8c8e044fde24a1166af906ba957cf9626e43425cc67bbd134aba7df6ee73b4'],
        ],
        'filter/aac-sbr-audio' => [
            'names' => ['AAC SBR Audio'],
            'descriptions' => ['0433781ab2c9bbcf122d52f6b84ea463bfc73491b50fd108b42bef1693c2f5e1'],
            'configs' => ['40580723cdf561a23b9637796407d142745b721d2736558167b9962b06d7d35a', '52aed3ee535658bcdd0edec6967b428fbafdda0e0beac6f813334f8786e7c85f'],
        ],
        'filter/aac-video' => [
            'names' => ['AAC Video', 'Video with Only AAC Audio'],
            'descriptions' => ['9e127fb275540b31c88e484b9379b83ad379af339402b0604beef07c8520e180'],
            'configs' => ['9b0d4f016b28293921f1b736f73e708b3e9481059ad332996448fad92a9e2ab0', 'c74082b4a21ebb8d3bd95012c3f5feff8590cdbfd4298af62abd046194526837'],
        ],
        'filter/added-this-month' => [
            'names' => ['Added This Month', 'Added in the Last 30 Days'],
            'descriptions' => ['14438d7145cb5badb164b76c91d212cebfcf17b57a72b11d818a84c2359982e0'],
            'configs' => ['c2bdde923e747f039653e419b9914673ab78191ada1f936a5eb284bf0b0b71f8', 'ff34a476dcd1bd503a6b06049063b5cf13f114c332d158c746a4c476e64630fa'],
        ],
        'filter/albums' => [
            'names' => ['Albums'],
            'descriptions' => ['8115698ff43cd30999ba20ed36b70bd352b458cdc8af9ebf7cdcb17539499490'],
            'configs' => ['0304adffea1c4f48f25609a4d29427e0397b4bddbd95262b37d4dccccd9aeeb8', '94ec63342e024a4c150d6623abb4dadfd5d106147464655a131cb6b565209ac9'],
        ],
        'filter/albums-not-in-lidarr' => [
            'names' => ['Albums Not in Lidarr'],
            'descriptions' => ['b98392caa519a078c6a32c37b7d814108eba774533a9e1c01d6cd7c20e4a6176'],
            'configs' => ['9c5247677b29d2f43d3bee5d85db70c57cc8276d3d262e70dace99264f9128db', 'c0401842c4f1208523d8c7290ca98149981256dcbf51b624f450171da0519e90'],
        ],
        'filter/anime-genre' => [
            'names' => ['Anime Genre'],
            'descriptions' => ['7463307c8a1e99c1a5992fa06699aedea54b89dc14dcbf7ecbce46fccf1841a3'],
            'configs' => ['03e37e4a44c539ba23e3bd966b2c1305bd67a068136c0559edbba787e7889b36', 'ac8668deaefe4f635f035df4d4b1f2fb142260d948905f60c6d127396027eea0'],
        ],
        'filter/ass-subtitles' => [
            'names' => ['ASS Subtitles'],
            'descriptions' => ['e6d28eb419b7635a4fd5883bd2ce90b0a84ddffd1ad8747c85a7fb1c50fbc350'],
            'configs' => ['9b2a8de2460beecadcc4e98d1dc4d0223adcde7cb86a4c1b9db6577d0153b0a8', 'fa555851b98aaba8e82da5446d633d5f902403d43a597d48a8e4fd3d30af641d'],
        ],
        'filter/atmos-audio' => [
            'names' => ['Atmos Audio'],
            'descriptions' => ['a0bc63588295f7d0d1f358f9113c6c83e10e3764047710ed32663c3b949cf3dc'],
            'configs' => ['33491dca2d22a716b02df6e30f209026405d91bbb1f64544324c8a1b56203d3b', 'e8f3157be21682ca0bba7b491e948addac57a576e07bccff39c089a037b8636a'],
        ],
        'filter/attached-images' => [
            'names' => ['Attached Images'],
            'descriptions' => ['48c4e0373d1acf96692c46602c0dca0aefa7e3092ecf040849a483c075803af0'],
            'configs' => ['4c30a97747d1917d29af9faa3ce87509b445b8d76903eb2a95f7c425720d549c', '902234828463d98ad1dbd7f997b027020cdc8161676af71e6b97a5392339ba68'],
        ],
        'filter/audio-files' => [
            'names' => ['Audio Files'],
            'descriptions' => ['c3dfe0f1d926820c59272276e137ec40fafeae4b137c4f3a1918f2e5161b5a9a'],
            'configs' => ['a41978c95c91b7b8c0d1e486f302368438558f2a0d6ee112f072daa85a949cc2', 'fd2a83d37086461e85ef68b79f08c88a9258f39162cb45ce2551c1517ce8b45f'],
        ],
        'filter/av1-video' => [
            'names' => ['AV1 Video'],
            'descriptions' => ['89c0a7b45ae8dfa795d1ecc9f05c87c9d5b022ea20f3f679d9d9e861788ebb32'],
            'configs' => ['89dcc363316b47cc6d5f88cd5dc138ca6872666d9408725e347e488785dc8dfd', '95a92ff99e71854cb63976fc8a2106d9f8dcbeedfb21ee4f2a8e5901466e603f'],
        ],
        'filter/avc-video' => [
            'names' => ['AVC Video'],
            'descriptions' => ['ff20220c956ee9eea10e80484f80ee489470a2e8b7593a151f05e026c8c0e6fe'],
            'configs' => ['49eb4c2529bfd007398f199437639ac3217ec64dc1b581157b331a18e5bb464d', 'f629ad72caf6b062db01878fb467a1adc8835f518060b9511ccca35a24d03bca'],
        ],
        'filter/below-title-average-size' => [
            'names' => ['Below Title Average Size'],
            'descriptions' => ['3f02efb664a906266c888c6bda3282e8211630f19bb6e6e7ff2b96a5797c7357'],
            'configs' => ['03420b6e46ae127eeb46fb0c4caf31722d5c9ee05e7765116538956bd0139148', '5ddb35430e159f5d604f7d1c3faf0722c39d8c977769d87222db9eebee9a3786'],
        ],
        'filter/bluray-releases' => [
            'names' => ['Blu-ray Releases'],
            'descriptions' => ['1b86a462c73b5f5d2784363fc64a4e5dce28b935bb491d3acd4b718b1c287903'],
            'configs' => ['787695ca9b36a527ec8bb34d0cc77ef7bd5e2849d147310fa39f71f2182060de', '9ac3d774e1ef503184e53f39984f41f10c8cbac9aae5262de89cd810b71ef2e2'],
        ],
        'filter/bt2020-video' => [
            'names' => ['BT.2020 Video'],
            'descriptions' => ['72edfd88fd50dfee0fd105525435ae3d2c85715edeeaee115f2ccc1f767b74c5'],
            'configs' => ['58fe56f71c12bfbb39c67795ad7698e20c6c829fb416008f2b5efa0730f24ee7', '77bcf8a56237dfd776d142e2dad064cd7a2382d258ef26215653ae30aa32dcc2'],
        ],
        'filter/cabac-at-level-4-1' => [
            'names' => ['CABAC at Level 4.1'],
            'descriptions' => ['3155e1e7e3f933e693336163a758f5cfe0705c3d8d2a9164c20032eabf982279'],
            'configs' => ['73bd47398a4e584186fc01a28c9e9701737a1ecf20bc2eacfe5f174e09a301c5', 'b0c60d45bf9421fa0676fde72e14445c5af805edbc64c0c643af02adbf02a2d1'],
        ],
        'filter/changed-this-week' => [
            'names' => ['Changed This Week', 'Changed in the Last 7 Days'],
            'descriptions' => ['873b3687bebeaed0c3441a2dfd15ee35d4d6968fb803d2ce6a74f0c72cd1c08d'],
            'configs' => ['1e8183fc86046113cbb3964aaf2ab7f077d11ff256214f53f723b5fd6808373f', '31b0a958a0ede30475c6271f1e22ec531bbb8257d2c2823fa9cb2830abace2f6'],
        ],
        'filter/classic-films' => [
            'names' => ['Classic Films'],
            'descriptions' => ['8e7c66183ee61f025a57fabfb409d291e1da082e377f99448583c8aa147fa9fa'],
            'configs' => ['94f56b67390e50c2463cf139beeebbf5f7ed07a0efa858764f99cc605663e9ed', '96457fc442b33866042d8abc0782fbea9fed7f76f6987ec555b03b7c73f1280e'],
        ],
        'filter/commentary-tracks' => [
            'names' => ['Commentary Tracks'],
            'descriptions' => ['3748bc4f450450a48567f6a7aac201132a0311135f48179fdba380c0376c4103'],
            'configs' => ['40262243f87bad2999d3bed1aedc202489da611066774d6a0e91265f19a1b2d8', 'bf71c4862e7d17cfa9bbc553542aca5d7e7dea60e438d0c7952d72217a972db7'],
        ],
        'filter/companion-files' => [
            'names' => ['Companion Files'],
            'descriptions' => ['8ce5de5b2ceb4593626f44522b97caace93d102f0034d1a95f313aa56aeaef59'],
            'configs' => ['0bfe683a31f89f8d9a4910dfa4f84ee1151ae1774dad88bd0c66ad2574786ef2', '151897f3b7cf8740cd5f6ccf79a63eaa0ef86913df784be380ee86f7955c5767'],
        ],
        'filter/continuing-series' => [
            'names' => ['Continuing Series'],
            'descriptions' => ['0dd538d5fc20ec635bed337f422dc3581e22a3bbc12c5f7f739190bbc54b0043'],
            'configs' => ['372da826402eeed49bfa85334b59228b4d7a5cce77d989d73c216979fe77604d', 'dfbf07416f555a538582e9d528c83831e4551905a83eaca5981effea301b37e9'],
        ],
        'filter/cutoff-not-met' => [
            'names' => ['Cutoff Not Met'],
            'descriptions' => ['17c8b4cae66fc1d85af2b9ca11ae44bf94a63dc066c1be20a5c3b7d51488fa4a'],
            'configs' => ['6c2807e0110ee8323c1b4387344c2713503d9301f687b73a50555de2143b5169', 'fc2e97698f67b7a8efe0e824ea1a46c153a993ac1da264a87dca6f0fc5330499'],
        ],
        'filter/default-english-audio' => [
            'names' => ['Default English Audio'],
            'descriptions' => ['9fe3a762365d26893f4c171cb0c2c41264c2dc47a4278839540a73c273852590'],
            'configs' => ['285f81deaa92cbabb8d45160a01f5b83611cae46b29460d04cb0025b1d633bb0', '4440979e6d8f73c7749b747b46c2e66433ad8c9899514ac7658776c8c3107f61'],
        ],
        'filter/directors-cut' => [
            'names' => ['Director\'s Cut'],
            'descriptions' => ['01c5a2e395632ef83d17fe212e546d01c444b697329622b49d6326f2c8fea276'],
            'configs' => ['56ab25bcdb60f316e47a311bb56f3dd7ac94222d824a4c092ded4393754e24b3', 'edeffe1eb3427ce2951847e89cb55809ce420345de3301a064c3287e2cfaad0f'],
        ],
        'filter/disc-menus' => [
            'names' => ['Menus and Chapters'],
            'descriptions' => ['7c8579dcb38b69e5e58fe4f038da4f35a93726df4a33556bc31eea85bd51e842'],
            'configs' => ['0fa96d575d73ad9a936080f29c14cdc2fdca53e183374ffaa23a797f5c5911ef', 'cb9f52caadd9508e508d92a0df85983554dffd67caff85821576a46f128ad04c'],
        ],
        'filter/dolby-vision' => [
            'names' => ['Dolby Vision'],
            'descriptions' => ['7f9057324b0d28cd20f1f13a3a5e23bc89012ab4df57a118ef4a21194c2ab070'],
            'configs' => ['e2f10833ca8ab05e14afa89fcefdc3d97e649a6a3a458093114b2dce7e0476e3', 'efa68a687d6beb8566c1f4f95da4aeaf79a4b4d752ca2b3e6ea6ac402632ff15'],
        ],
        'filter/dts-hd-audio' => [
            'names' => ['DTS-HD Audio'],
            'descriptions' => ['45efd09cdeef854abd6fc608c1a3521d36bc0232489398841d42c208d3f33a11', 'ca1ccff8b89940af829961b0d2855ce14e6fe0fd22215a855b4658cf447faad1'],
            'configs' => ['59f9c10559f8f74be84183ce651d381e87c789a4385764b479ea58d8f51083fc', '6a5dc07d48c0ccae7d85f45ac968855da214a8cf6fc2ca8933b4047db439f706', 'bbed58a3fc611c2e3dac0b5b89c0a1fcabea182581faa3cd56908d1703c88fc6'],
        ],
        'filter/dts-x-audio' => [
            'names' => ['DTS:X Audio'],
            'descriptions' => ['4febb2f2cad808961177b2462343dfcc04d142c16b6c598aea9fcb3c591638c3'],
            'configs' => ['128dd2105c3582bf9526005bd2193ecc6c455b06d6d5d27abff0fb2a352e14df', '3ef1d90294dc3ad31e7f5e3e32876899b505869e304477663f4be819c46f2dc7'],
        ],
        'filter/duplicate-files' => [
            'names' => ['Duplicate Files'],
            'descriptions' => ['f8679e3d3f2fecd00de154f7eb8af3f9ce64b513315ad8168bc08f13bba49db4'],
            'configs' => ['cd99b825ed53483758a3427151d3263552634911507c4c5b83ce300845f44450', 'e2667aa716fb460b235f534095925bab9341f674f7196d4a873fc7b1af30f1a1'],
        ],
        'filter/dvd-releases' => [
            'names' => ['DVD Releases'],
            'descriptions' => ['935d15612254902346ded6bc67add712a5496a8180e46edc0cc044ba7764545d'],
            'configs' => ['22a87a1d8729aec32495eda90b8d98acb172a5da73f222cd46c45255bf375e0c', '510d73e54993814febaf2c38a4340e5234140dadc01e1c100e3fb461bf459c33'],
        ],
        'filter/edition-tag' => [
            'names' => ['Edition Tag'],
            'descriptions' => ['6c379f42754f279baa205592e5fd0b2eae57fa84f726f4d73492dce9904d8de4'],
            'configs' => ['6c902f7dc1e616ace4070a530e4e5af651540a6db68d937e2a6de11ac25378c0', 'd00ee26b2ea230dcbb0f969bba1cf3962ef9507830d08fa478a733135d6fb189'],
        ],
        'filter/ended-and-incomplete-series' => [
            'names' => ['Ended and Incomplete Series'],
            'descriptions' => ['1ed20505cd63dee765b42ebd66134c55d6bea1b31b676c21b818b01a13a3df62'],
            'configs' => ['1c60fb3ed13bafcb2f3b0ce9d884125e04bb2831a52dba4b02b4205460498aef', 'd06fa1390b438535c23a59e4a4e7f401aa52cf7a60f78c797a5420932dff0e4b'],
        ],
        'filter/english-audio-no-subs' => [
            'names' => ['English Audio No Subs', 'English Audio Without English Subtitles'],
            'descriptions' => ['aa0952da09c342c56c1d8869faf83e18efc642332b95f28c6729d2bcfa3b20c8'],
            'configs' => ['89f2cd3aee57f748032190e274ee760010e690eda176d88aa96087910625eec3', 'd81f54339b33cf71f69ef8837023d06ab160d5619704471de8974df3fb6d4192'],
        ],
        'filter/explicit-tracks' => [
            'names' => ['Explicit Tracks'],
            'descriptions' => ['3c993a8ac44d1b3782582ffe50edb166a298936126d6640d2b18c19c8673699e'],
            'configs' => ['5f133076009805a19594f1b28dccb38b463a616dd1f94899acfbc8362dc3e2b0', '706b8194f6ddb1a07e363492305429b4447e4a7a43505cc2e327ab257e366ee6'],
        ],
        'filter/extras-and-featurettes' => [
            'names' => ['Extras and Featurettes'],
            'descriptions' => ['89508c9e43abd73f79443c008e678e05585707de2bfb7d7bbea8690f2ed0a285'],
            'configs' => ['16e59651ba2450860bfa9ed89d24de6863721ca7a3257f00b66c9fa1ada0519f', 'e7b90e147851db7f228b0de3b61ab35bb69fe18561fe1dd3872e46f570a0ee44'],
        ],
        'filter/family-ratings' => [
            'names' => ['Family Ratings'],
            'descriptions' => ['a166da4da7f9da541dbca559c3c901a15907b82f185c987a11beda179a2a9129'],
            'configs' => ['1e797a091bf73a5a4ff13eaaec3a202b1592752bdb2e01b72384a56b24e4bc9b', '99aa34c8d5866a5ab235c522b8678ba8824d44860b6b547d4bc9e6c23ed5d870'],
        ],
        'filter/file-extension-mismatch' => [
            'names' => ['File Extension Mismatch'],
            'descriptions' => ['8a79491ec7519f0fc2d963035b7f3195bc72da680a288cdac9226956d388feec'],
            'configs' => ['8b7399817dc743a7e2cad43f96f04caa2e58f7496c646e10adcef5259465d9e0', '8c2b86c3b294d1ba252dfa14cfc94929fabe7883433b9c883af0badeda280502'],
        ],
        'filter/file-size-mismatch' => [
            'names' => ['File Size Mismatch'],
            'descriptions' => ['0023935001f67574c8495cab72f6d7a012de841b229d45bb076ccb799b1ef81d'],
            'configs' => ['73820ad4c3eca58dc8a3e816a7118471c56b624c7399d93abd368fe23640fef0', '9edd9039af06e900489733c065696eec7d07ec2f413a984b2471ba77edc9a2e0'],
        ],
        'filter/forced-subtitles' => [
            'names' => ['Forced Subtitles'],
            'descriptions' => ['85d8be3d53ef7ae89b89add71f512e5cbf62d8022aef389b2e23e50efcb7804e'],
            'configs' => ['dce86247a59b18185d7d352b8d37e2681eb59efca7c6c9cd7934a8245670c86a', 'f644ee3b1f3eaf6fc58bb1adb0cc3bde5e8f35ad558d5826f5768741930358fb'],
        ],
        'filter/foreign-language-films' => [
            'names' => ['Foreign Language Films'],
            'descriptions' => ['1a390a496e5b24cbdb6e5d2a283ffef24e52d350d1a386b3ddcac11ca2d122bb'],
            'configs' => ['050da8fc875096d9a42f1f4fcce3859014f602a34d1f6739f7d296bff35fad9b', 'e36c13f900c94948130b943f0ab820001f71b10fc1b8c18a99f43204fe67cd2d'],
        ],
        'filter/has-plex-labels' => [
            'names' => ['Has Plex Labels'],
            'descriptions' => ['67e2c0722da86d56377568e3de2a12528ce3769e54f7fc018d80d3598548921c'],
            'configs' => ['13e59e8229bc9590689a0f2f9216dd8eabd4992317c3070044202bc638300d84', 'a6282970ea3605d97dfc2251ec79fef438b473597e1b5c22cdb3badab3dad99e'],
        ],
        'filter/hdr-metadata' => [
            'names' => ['HDR Metadata'],
            'descriptions' => ['5e5b4c41e3df09b726c90e00f6565dab39582e3b20763f6b16386c0aece3353f'],
            'configs' => ['aaac377642d0657c92dbebea320ee7e4c283f72cbca65f26d35a346d28c276ee', 'fd6ff64fff2cc78c4703cbe0f0fdc697f715962340fa9cd1f08e07f9d2919456'],
        ],
        'filter/hdr10-metadata' => [
            'names' => ['HDR10 Metadata'],
            'descriptions' => ['7683a8cf78467f54cc045fef294fd791d5674e87c1a4005cad81ab1e6c37a171'],
            'configs' => ['70855d41a78e038ee7114bcb3b79434b5aac5341baab1cd6873d2f574585f536', 'bc94927595d1a06430c5d6f4bb05ab587040ec7269496d98f1b10883aa14c88c'],
        ],
        'filter/hdr10-plus' => [
            'names' => ['HDR10+ Video'],
            'descriptions' => ['4e4b7552f4b1bd353bdf9aee031172e9595816c854889513f8df5363709f3959'],
            'configs' => ['2202af201c2188141fc213aaa1a257e639c92259b36f403d925ea085bf27f5d6', '38a40da2efe92bce5e1e9b59e8ae15f7dd8d858c59ef6824469bc419d3e45de6'],
        ],
        'filter/hdtv-releases' => [
            'names' => ['HDTV Releases'],
            'descriptions' => ['56dea89ee4adda6d5be1b90ca33cb7df2b9c67a3ce8787c05c06cadd889d76f0'],
            'configs' => ['beb82428aab828351d80785abc01253a186bfbbe8c1be72368d7dac1f8acec9d', 'ddfb3e747780bb4ea8ff11060011c1057ce78d4fe972ce3eaefaf87304fbea70'],
        ],
        'filter/hevc-video' => [
            'names' => ['HEVC Video'],
            'descriptions' => ['181f3236cc6c7c7b231cb4b17fb260e983bc18cabf5e6026604662d0ce74a41b'],
            'configs' => ['226acc98afc64243c08d59203333f5da64d369d7a98a2497fd0f89c891b26430', 'e7f6ed837bcf1fda374af842116d70a33d4280973bae7c1432e28c31fadadec9'],
        ],
        'filter/high-bitrate' => [
            'names' => ['High Bitrate'],
            'descriptions' => ['eeaaa0106bff6e6e49ce2fbefcbfb2a3e67438be7063cd58cf67147b4bb1ae5e'],
            'configs' => ['0163ef1f65f6ee675c20ab0eadf29564fcb7c0c85cc676fcd4cb2111499fd0f6', '61f6cf2448a02886bb1ec8b8cbcef6b60e3eb320934a0832cea52b103459cbdb'],
        ],
        'filter/high-bitrate-outliers' => [
            'names' => ['High Bitrate Outliers'],
            'descriptions' => ['1d75da2eaef93709316be10d98c76ad7fb1b617ba2d76d9bdd57a8050fad4783'],
            'configs' => ['4aeb78a2aeb63d67f4d254cf3f8ae87748ac310da1d5289b6ded254874a699fe', 'd4a4398727f6edab2cd09f5774b8dd6269649cc4f475fa91e2e998898b98fdd0'],
        ],
        'filter/high-container-overhead' => [
            'names' => ['High Container Overhead'],
            'descriptions' => ['bf7d976c463f8d1bc082d3b01a38ffb396ea54649bf6a55236ecc493203ef399'],
            'configs' => ['6939dd3c9ca744ae91c0fcd2fc79d34f59e6308e6738d9d5bc15f119b26cf44c', '97756f8f4dce4b4105a5c59fdd5b1a35edef643c137d9ede2415ab4ceeb5ba21'],
        ],
        'filter/high-frame-rate' => [
            'names' => ['High Frame Rate'],
            'descriptions' => ['6127008b537ab1d8ac16b5b070f1845bd7de2e94315eb33d32a69ec52c0fe739'],
            'configs' => ['d766da23573b9c756e8001d9e199600a3a92dd3fe954cc283215b13929365ef2', 'f8cf5e6f12555e41aaf5f9754b327976d0441afed9ae2dc1cd03d3ae5fb9e2ce'],
        ],
        'filter/huge-files' => [
            'names' => ['Huge Files'],
            'descriptions' => ['171f37f7c866848ac49207166bfb9e91587bd97dcdf5c7ea26d13cd7c4d14234'],
            'configs' => ['5044df97a00310204a9274adf9ce558a477631c5c3345461163263385b7aeb65', '5589e6c9b3c3c098ab8859254938b4f6ee42e6766b20831b8ae883b149df4c64'],
        ],
        'filter/image-files' => [
            'names' => ['Image Files'],
            'descriptions' => ['4f3bc66f60ae8118a608bd526bb52f212c489e97846af397f9a9484add4895b8', 'f17f852c74571571e0d512a807cf9da9db647e84fa7f76f1a02163526c584bb1'],
            'configs' => ['2373559cb23c9ac08ecc6b22ef649c0ac4b568a120eabacb277c82a33070e2c9', '642468bfd483bc0f984dca8da24553b5f8a02b9ccab09dad3631a1959ebe4012', '75d5394072b870e8bd6ff5ea2f40c6f69438bd3f60a8c7718b6d8449f1ea42e1', 'f63b55da00b7a66ce5ed8e8b4333af1135b67d2a97f43c6c7226d8e4f2111153'],
        ],
        'filter/image-subtitles' => [
            'names' => ['Image Subtitles'],
            'descriptions' => ['06dd93bacb25da853797595ea1bf21796176bc2ab89066b2c219602e3db88c6b'],
            'configs' => ['5c7c6cfe0824f1bd59d39a022f53a0c56364977b4604af4273627446ca921424', '8d7d745bf59f79192bd35044dad6c41bb346eac1c8f15094c87b8b2d4e4c575f'],
        ],
        'filter/image-subtitles-only' => [
            'names' => ['Image Subtitles Only'],
            'descriptions' => ['c56027b7fc0c572572631531e17e1f0892eca4f44e7b7a0487c4c2efb30a9e8b'],
            'configs' => ['2b1f59106094e56f0e45a010707ee844f2bc0d8aa0c73b4b5a7486fc8ea4acf1', 'a6cf0a801701fb5c71984240bacc05ef379ec0285eef180a612d021d6cead1c5'],
        ],
        'filter/imax-edition' => [
            'names' => ['IMAX Edition'],
            'descriptions' => ['e7f88e7a477e9718df3ba897691ad0831340a77b44d5fca1490d46a18d2cb40e'],
            'configs' => ['8aeb7666b74e1f3c86aadf8619dc8b7e319ec6285202a696d09cef0310077080', 'a510236494dc5388f2850f4b7fdd478dab795811d40a1b819ba3b222303b17b6'],
        ],
        'filter/in-a-plex-collection' => [
            'names' => ['In a Plex Collection'],
            'descriptions' => ['dad4ac5547821d9020a5fea1018dda4cf42fd6f858ec97b44699e73a7f7547b0'],
            'configs' => ['e592a2b4f2c4db93bb8fd4c5aa963984f36e7f71e7c69f44c51c58eb7479dd43', 'f4f84cc88d0f58e7993f8c5f892d39d3a4ed03409663fb09288d83f34210fe1e'],
        ],
        'filter/incomplete-seasons' => [
            'names' => ['Incomplete Seasons'],
            'descriptions' => ['057a0f953fd287fa560de0527789370406ce3f96d157066832c71d40e2e46eba'],
            'configs' => ['383295019834eda35d9e464fb9878be028bd4cd0b3e2104cfac4e8fd97d5a852', '676732b550cff250ddf5c29ad3c24394ad9a2d781edfd9cef73a4a4001d7b88e'],
        ],
        'filter/incomplete-series' => [
            'names' => ['Incomplete Series'],
            'descriptions' => ['c5758a7bbca4ad55c31a3d2bdb62807a239ab518fed626e1fe87baea6b5726af'],
            'configs' => ['8b4f79566dce5bcb89a8b51103c25ea4b68442a61044cd05ddfb150e985d99a9', 'bd17c6c687425df25afb42cb12ca8a7b744bbdf888b8a48aa252dcda55409dfa'],
        ],
        'filter/interlaced-video' => [
            'names' => ['Interlaced Video'],
            'descriptions' => ['1181cf9b29c7e9633c4cc4f1b4b86175d2045dd86af5364ea493c3ea961485d0'],
            'configs' => ['4b144b13379685173033aabe6464bb13747f2afdd58873b170567b2c877b53c1', '4ec8cc35f76e14ef489cf37a756a048e7e1f9c19a78713086dc942a93d3d354c'],
        ],
        'filter/large-audio-tracks' => [
            'names' => ['Large Audio Tracks'],
            'descriptions' => ['807ec0edb1da358dbfc92e7531c34bc43c270bc14b29a1c36cfeab6a5195903d'],
            'configs' => ['1e13679ae81d5ce19dc2aaa15bdf6363d094092257c913526882d6af692d91ed', '5ced3655872e65d2d3ecb7292831421de21b9f603b34028a19fd6298276b374f', 'a07f38eecb03517284091e32ec9fce3a09dce0bdadda4b9bc39782e1681d0240'],
        ],
        'filter/long-films' => [
            'names' => ['Long Films'],
            'descriptions' => ['07b534c519dc80f330d8dd0ffdd519d07c6629d8fe958688ba9c43aceec80c3a'],
            'configs' => ['00de712121a74788a10f1d2e94912cfb4ef1e1339c457677909e25f66d080817', '0ffd26d0ad7aa846f1424c98a1dabc48890f3fd4bf4020ba84722d5b5ccc2f71'],
        ],
        'filter/longer-than-title' => [
            'names' => ['Longer Than Title'],
            'descriptions' => ['58273026832234a4b6013764c575433a6433a2e0179f003a6a4987375be97072'],
            'configs' => ['7d71c5041701715601066db4a56f46fd62258649501a7a7341f1ad398ff8bb7d', 'c184b9abf5f32a04db299a29aef333680b4aec3715b16698ff7a22349696f713'],
        ],
        'filter/loose-titles' => [
            'names' => ['Loose Titles'],
            'descriptions' => ['e9e949a61afbb69d1d49ae0fcc14bda31b76a154a472633cf57cb17582038ffa'],
            'configs' => ['3a9848963896a5e7bca18dc82ac615969ed4981d799b25c1cf731a2f62b1eaea', '8867b7b6a334b706296c19432b398b608f5649c34f066c542650e7a9cd78f5a7'],
        ],
        'filter/lossless-audio' => [
            'names' => ['Lossless Audio'],
            'descriptions' => ['414003e704b39d8f8425e913ea249686077ab3504d052afc96363c3e91cb8e29', 'b3f922d8581dc8c8d21fd39e9497347d509d2b483a5ac4e790ae2e5c5407ed08'],
            'configs' => ['1f5410e89d717151c48c747bd5c4c95902401feae5d49c34260c1f5c0f13a465', 'afbc376fb035b38a976651686c801b08d8b4871b6408954d36d0f050a157373a', 'e549b61ea747820a1fcb5d1349161ab1dc64033919601ae8c67bda8c8dc36393'],
        ],
        'filter/lossy-audio-on-remux' => [
            'names' => ['Lossy Audio on Remux'],
            'descriptions' => ['25d7b47f3923e7cd945ceaef301c73b89e66bc0da34578c02780cf3395b1e541'],
            'configs' => ['0cc8b0ab496b479e42f3c40d5bdb42bd8a913201e6638192b482509f28ac5144', '44fb73b41f55cc9691c92c4671d92e334afe3bda301659ee07446eba79ad7fa4'],
        ],
        'filter/low-bitrate-1080p' => [
            'names' => ['Low Bitrate 1080p'],
            'descriptions' => ['c859a96c60c2e71bfa25bc3bb8ee171f1c6f34d12f72f82130b922febe1d8630'],
            'configs' => ['0931f6f50e22c1fd2b2e3648804eec6116714d47769b6e484790acd63bda1918', '223162a664ecc72576691c86f97b768dc32b7392a00329f31d036aef7ecd7859', '4831ce7173a8d1ba341ded9fad543033fcbf4da885d9184b705c1d2545a18b4b'],
        ],
        'filter/low-rated' => [
            'names' => ['Low Rated'],
            'descriptions' => ['7403b7d9b7bd5331f8264da00b46fecd722029a07f6082bcb8d73f4661e0a061'],
            'configs' => ['0e3577dc48c2ff43e2940c17226dc3ebf6d68fd59224f4e917d4c6bfdef41e6d', 'a16b9bc7c295e67dfe531c2e62777b9be55fcef252a25c43132e28b744e37b6f'],
        ],
        'filter/low-video-bitrate' => [
            'names' => ['Low Video Bitrate'],
            'descriptions' => ['66228d0b32c185f86b8f12972b8c9f50b79a1461ad97eb40d312e43f2eda10ee'],
            'configs' => ['cd71ac3f88bf699336fc4af5a6b3d0e48e91622ed3de4e114d769d3f107bc028', 'ea6fe8afbe0df45ec62833277b14a70755aba65411e927389b0dc64ce54626c8'],
        ],
        'filter/many-audio-tracks' => [
            'names' => ['Many Audio Tracks'],
            'descriptions' => ['0661423fa42dbdb3fd94061b4c3113e364c39fac66cacee338b1b609d47d35d4'],
            'configs' => ['87147951b680e88254e27879ea5199f71728bacf4b49e144103f6fe54470ed20', 'fce8ea40b1537dae427a84820d7639643f1cd3f1d40edd4c4b190903984ee0be'],
        ],
        'filter/media-server-another-work' => [
            'names' => ['Media Server Matched Another Work'],
            'descriptions' => ['608abad8b89e5980d111045e6cb696b81f3195d70c39bd88854c04fab0e37dd5'],
            'configs' => ['74b4c95539c56c5a12ff10f13de822867dee77451d18ab75a37306b171ba3e56', 'a408b2e3f532b212c9ef59dad93f552b41765ec6de2aaa20d41ab802e98d140a'],
        ],
        'filter/missing-cover-art' => [
            'names' => ['Missing Cover Art'],
            'descriptions' => ['fd17ff5c94f85570e48069391ef96313b5de6742f62501e079674adf1f69014c'],
            'configs' => ['956df7f9e4a1df7b849dcf0144f94e351d89fc1ff23550ea161c2cbf5ca82491', 'cfa2f59957c23f4c7156d9b54de32a6e1ce2174e7cbd75eb32a564d22641d8d9'],
        ],
        'filter/missing-forced-subtitles' => [
            'names' => ['Missing Forced Subtitles'],
            'descriptions' => ['2929818ca046214c002c37334c7750def153f4d1f4f7ee7e58e7f45af51e1a46'],
            'configs' => ['310051da39bae3d02a6dab5a60a25c50efbdb55f0eae104cdd623167c9e8c78f', '382a3e9d411e9f93bca19b04473cd7c2dce76beb505be05cadfa1b7c0254510d'],
        ],
        'filter/missing-from-plex' => [
            'names' => ['Missing from Plex'],
            'descriptions' => ['3f62200c973e770326b197f2a8a897027a33885590fd6232bdaa22a19badce79'],
            'configs' => ['214e3554214f772390332b3e3c86c57f04a23e6b9f27a59e7b8b48a9c1713d78', 'b0b24c4b009be63ba2c891c9c28e3d66de10390749dab50c37b48ca3c3c9fda9'],
        ],
        'filter/missing-imdb-id' => [
            'names' => ['Missing IMDb ID'],
            'descriptions' => ['ed8bcf309c69bcacd9d938bd75da8b93cf1f1d15cc05f308ff029efe05de71b4'],
            'configs' => ['187faa64f26a6e8e98c3fbdbc9d6b291a919c271ee2b2af0b0dcd399cf1cbe03', '70b8054241e4072ace87fbac0de51d70be240e1aa767e2f8afd11f61b706bff7'],
        ],
        'filter/missing-mediainfo' => [
            'names' => ['Missing MediaInfo'],
            'descriptions' => ['613a7e2b412908cf2d471444acd30f03209c54d9b2bc8978664b3aaf1f2b0be6'],
            'configs' => ['cae8f170e3a77c5c2a1ea95483facae51adfa086c601872bfc5f07d2652901a6', 'eb0f0ec08098e680c6550a5c50f6d4736b44768a984c880ff11788f7b47f2ec3'],
        ],
        'filter/missing-musicbrainz-id' => [
            'names' => ['Missing MusicBrainz ID'],
            'descriptions' => ['a801e8a3ab2287af9c1554fd6d8e338ae1d56a5c071ead343fd5761b34506b01'],
            'configs' => ['8557ff8d8fa264d6d3bb0c8f45b71878294ee3d12fe26bfbfc5353ce4573c034', 'b8f2a817ef48eab44527af4c7f347d81b89bba99d90f4ed471a2100569b27c50'],
        ],
        'filter/missing-plex-thumbnails' => [
            'names' => ['Missing Plex Thumbnails'],
            'descriptions' => ['bd6e9598abb694ec8655ad2c3b39abd4d446da095afa7a54b86df8bdbcd29889'],
            'configs' => ['614049006abe7523b9963e8470b7defd247c5c62919083891c9ab44e8f8f6e66', 'ce43fe31b090e92082ea68634c38c598a23dd2aac50379c2c5e35a9155a99745'],
        ],
        'filter/missing-tmdb-id' => [
            'names' => ['Missing TMDB ID'],
            'descriptions' => ['9b0f239c5196f72ab0bdb3fb43fed32d660fca0d7474a68dc1f0930e5ea4e061'],
            'configs' => ['5b61ba0f0ecff7cfc86cc872b7d0b3e49f8b4fe9c7bdd5bf9779dfedfa09c906', 'bf0e9246e735639d373f12fb49ed01ac3e69945e45f7e0945b028cb9779b18d3'],
        ],
        'filter/mixed-season-audio' => [
            'names' => ['Mixed Season Audio'],
            'descriptions' => ['e43e95f57bbc3411ca67ffba78a8502074c1328305cb847fb3dbc3d32fee495f'],
            'configs' => ['a641bdd90dcbbe39ed5301dfecb1b7f7f540884f3884b1368d1c3fcf3a18e96f', 'd9b08a288a72cadb8a2305afee89c7d86f5dd8c8610e9ac2e3332f534253d1d0'],
        ],
        'filter/mixed-season-quality' => [
            'names' => ['Mixed Season Quality'],
            'descriptions' => ['286c530fd34e4f87cf14e521875fa9e5564a9db68ced3f70bc93cf12d13117e9'],
            'configs' => ['89351548cb25fb52881e7e59a9be6147f9d1881cc82c70cd7d6658dab6671d20', 'ca5e13e739e3262d87808e32ff9b089879b3156a417c35a8b966d04cc6339554'],
        ],
        'filter/mkv-files' => [
            'names' => ['MKV Files'],
            'descriptions' => ['642af5a55ecb6553aa4cf94306385b5f3936a14344b01b0bc4de7c4cb28131c2'],
            'configs' => ['73719d40d3775c24c70592a7b81e78288e5cb2cccd4e7832f448626e6b5dd0f4', 'a5e9dca6ce6f56fa56c0baa46d58c9f78e9e574fe99ea02421784b90dc6231c0'],
        ],
        'filter/modified-after-encoding' => [
            'names' => ['Modified After Encoding'],
            'descriptions' => ['ca25b0bc6adcd7ea10a1fb7d7ee6d2906ebaf317633c0ba83a80ab05d4fbf341'],
            'configs' => ['93b31bf285f00fe8bd24a4c653f95a51e48d6aca256476f805dd15b847bedab2', 'a6490959a4c798771b099980d485dc6dd2868e9efdbf6e130a02822f5e566221'],
        ],
        'filter/mono-or-stereo-only-on-4k' => [
            'names' => ['Mono or Stereo Only on 4K'],
            'descriptions' => ['26321b0d5cdd24e2ad2229fdb21e4f93734f6d61e07ef82d455ca51bc60875d7', '396d54290267e0e8052d55e70c268c5d4a70e71313f55ba91e423a0ce3c3b189'],
            'configs' => ['25bc1fea517ad4eee87af26d9bd22dd637cc62bfd00fa8e7a2b319d706c5d0f2', '5098880fd88ac2db2f9d8f280e9643c4612d23d6880b09de34f11ad39847ffe7', '56b81660dde9dab14339c7a90431c5f2a3e4ed0a802aa3b1ec860b013c719839', 'ca62511e204c0455960ebe67471d9fb76bafbeed0309d2129323cbcf87a52e01'],
        ],
        'filter/mono-video' => [
            'names' => ['Mono Video'],
            'descriptions' => ['516b72588eaa3684434cee7189b639b396ddd20cdea10f3c02e21c4b3834b713'],
            'configs' => ['af2b96c53fdb63c02db65f97afc0fe879dde4f32c3f7a763ec1482c4d5887ca5', 'eeea1bfc6ce67464778cee9a4db9e359deba48f38bc5a4d81ef7eddf1075cb36'],
        ],
        'filter/more-audio-than-subtitles' => [
            'names' => ['More Audio Than Subtitles'],
            'descriptions' => ['23938948e3dba94b3ed2a1e1a28b0b1fa43629605ca3d744ba9d2dfe8bd2f416'],
            'configs' => ['41fbfdf7d079f414619d98f20b4ba8a8938d41ffb38be9ecd5f7f7bc3d503508', '71b21db88fa8130463cd905280db6ee63bca3871b711c5cb5bed3e64a8a86992'],
        ],
        'filter/movies' => [
            'names' => ['Movies'],
            'descriptions' => ['d0f87e047c45c89ab78549d5cf8e6801aa495d9283169ed20f0bef76f94d2cf6'],
            'configs' => ['915ee930609018f3bf34300643e5effc700e41161c69696807fd6f132b29c5bd', 'ee10b8c17800fa4ffe830d97c34f5683100ba0d6ab16b788388741cee928f9f6'],
        ],
        'filter/movies-not-in-radarr' => [
            'names' => ['Movies Not in Radarr'],
            'descriptions' => ['b5b078e45239f1a558562f859917988d08018eab0736f510e79e55e74be5cf60'],
            'configs' => ['a9dd672178e340e9ea1e8396b6af9a971b47a0746c26e33ac38d5e9f8a489408', 'feb9204a2b17472767047c41d66007155f2d256cf43f52b11de04af087bd622c'],
        ],
        'filter/mp4-files' => [
            'names' => ['MP4 Files'],
            'descriptions' => ['d1d885ab511f434adf3d84f679aaa8d27d6ceec9fee7fe477cb28c7ba4ecf407'],
            'configs' => ['c80cd118352879653bbab2479b839908eac6723558f73eb8ad28ee29d56e1067', 'fb6fa1518720a7bfddd7e38e47a44a83923982442f2ea045766ebaf1b4bfebd3'],
        ],
        'filter/multiple-audio-languages' => [
            'names' => ['Multiple Audio Languages'],
            'descriptions' => ['2e65c639207ec01d82938093c5a7499fcd3021b66062078b270d6dc59ec34278'],
            'configs' => ['cdf5e2128263ba4ccae36248c9b771f70498b50ed766b34c9a625b67df067996', 'ea300178566934fd37befdba5ed2fbeba3e073126b15050fbc40eea8c079f9a4'],
        ],
        'filter/multiple-audio-tracks' => [
            'names' => ['Multiple Audio Tracks'],
            'descriptions' => ['9a4e340803a5f9c994c667556b48a5d70aab57197c4d1befd4aa97fd2b800149'],
            'configs' => ['40b8f1e3404b1484c8af9cd27c8dc05dd409fe3a7f39db33bb5bc88eb2a3afab', 'f7efbbb9311f9da9eec97287c47dcb44e30b0834f74a2091c09c05c390b157e2'],
        ],
        'filter/multiple-episode-files' => [
            'names' => ['Multiple Episode Files'],
            'descriptions' => ['5387c7135a0eeb407e9b8a86e8be86dba42eda7f23ce791f55c186605f4ea411'],
            'configs' => ['36dd7fbac404ce178f732951b5219f345a1815830463e56bb4d3ee0b35b93df7', '5e3c8337a7553cd726fa8082e6ca3fa226fafe972ba07ff8d2a7b73608879c4e'],
        ],
        'filter/multiple-subtitle-languages' => [
            'names' => ['Multiple Subtitle Languages'],
            'descriptions' => ['62a53f80a9a2a6c2d68be9db6fa52a0d7c80faca1e13ea8909df7e780cff720e'],
            'configs' => ['37842b5e11c6b951aaacbe412714aa683b19017186331e7bbae09dabc5acf7a1', '92ccca8728f16969206fdd3025a5ea4b21c4505a89806ba84bfff65f8e64d656'],
        ],
        'filter/multiple-video-tracks' => [
            'names' => ['Multiple Video Tracks'],
            'descriptions' => ['9633c3bff79e18bd2a77f3dcebfe1c3a6c85c895614d7d2c801f30850bec27b6'],
            'configs' => ['5e0c0f931c00ab234c36393947b2c1140575f342e087126609a8dbc36da7ccbd', 'c11888a9357b01f0aaeb26004c7f0c22f71c1e83da941c4818bd0e900a7ffa55'],
        ],
        'filter/no-english-audio' => [
            'names' => ['No English Audio'],
            'descriptions' => ['8f97119aae98933124f18a52244884db477a0b226a7dbb97917a82e92799a56f'],
            'configs' => ['53ac04c7d3388508b2fc4b5a126726a0891851d37efd17fd85cf7aaaf58c0b4a', 'f53250e50faf0993660a4960d27dd31cb5ce3b6ebef62aa69867fe1f0d3c37ba'],
        ],
        'filter/no-english-audio-or-subtitles' => [
            'names' => ['No English Audio or Subtitles'],
            'descriptions' => ['62feace74e9039d920cd6a11a411b2bd21e0b71aa1d9ab0492ac319eee02ecd3'],
            'configs' => ['0b4175005c2c24fa191ee7333b0746397ba30255b86c336626203032d4d51084', '152f65d45b136a0a3245b52386a219ea8fad3df397d6bb238026e448bd5dd92d'],
        ],
        'filter/no-english-subtitles' => [
            'names' => ['No English Subtitles'],
            'descriptions' => ['9733939e49de57da0388386075fd8601419b707b4e14b3be9d4db778d1bd1510'],
            'configs' => ['18bb913c5f9ba777b0e20ef971bca310443efbe906dfacbf32b9085747551d51', 'be5149c40f542324cfe8bb2b1039638adf129147265eaee7080c48328607e2fc'],
        ],
        'filter/no-subtitles' => [
            'names' => ['No Subtitles'],
            'descriptions' => ['2e698388d24d6e6c050ffec318cfd8093a7e8491b6b4ceda550aafba4d6f7386'],
            'configs' => ['39ea674fb66547f0fde352de3bf468dd4a393a5cf9492412c383ac6eee226226', 'a399420860317725660936a85d9409c690b3c6f08f0f70c3e65372dfa7aec83a'],
        ],
        'filter/not-streamable' => [
            'names' => ['Not Streamable'],
            'descriptions' => ['cb0723c29a7c5e9d34e9a14bb6b3438380bfcca2123203c2063f92eebac33987'],
            'configs' => ['69f83a76cd13939c451602bf4d32387a90abc550c7f8279c0f2a9866f1f90dc2', 'c9286fd8406cd8c53cb5e289a8615117734705442f3eed28dcbc890433aff7a7'],
        ],
        'filter/older-video-codecs' => [
            'names' => ['Older Video Codecs'],
            'descriptions' => ['35de93bf32545e21ed7ea1f35862c304d897038f1b72955f4efc70e74f521c51'],
            'configs' => ['7dd142480cde5bd140797c597266ad1e04a74027b5acf827519be461e971c23f', 'd5333740f74dd9cb3fca32bcfc0c80b5fbb67c9b21958696e30d1ad15037c5b0'],
        ],
        'filter/open-gop-encodes' => [
            'names' => ['Open GOP Encodes'],
            'descriptions' => ['311e96c79b1d869fe5cd4a86a9ef6eaa40cc7187b549d084bc688308e8d11372'],
            'configs' => ['2f9c0b1ecfa19f35f6d479936259a57ee14f94493dbb18e5da17ca672ef68b13', '76d1fbb2af61e1437e70685fd9a63f22d44c4a74184a4e7a54411cc6377d45a4'],
        ],
        'filter/oversized-episodes' => [
            'names' => ['Oversized Episodes'],
            'descriptions' => ['14290b45032fba16a033be2d47c811d7f8cc326178dc83fd6f511d7284dae328'],
            'configs' => ['21decf2c53cf9fa8b35fedc59fdc0c3021a64133ef95121665e9b09d1ed06efc', '5f893c1a2d44149dc9150b83d01c127524ac339a9dd14a9d2d2563fd935fcae2'],
        ],
        'filter/plex-credits-markers' => [
            'names' => ['Plex Credits Markers'],
            'descriptions' => ['7960bdd218cd3d678b241f2e2bbb375bdc3c9b0adbb7245adb846b5820a3f536'],
            'configs' => ['89faa9419815e08929745756a90ea68749877d66ef8c50fb302058423af3795d', 'a5b3fcbed1d32809e202f9951d6961afe03e8e7694a5ccf8172aae243dab0b5b'],
        ],
        'filter/plex-file-inaccessible' => [
            'names' => ['Plex File Inaccessible'],
            'descriptions' => ['d05214755a5066d2cb4e041705ead26ef7763944864821f232410aab73d68bee'],
            'configs' => ['60b196f825e5e2b5eac6599737f709f34f6bd02230a88012684eb22086558b31', 'ebe365ebacd49b5dfe718f0a1f2f9d71d33208d3624b7ee5cc768a1ec4b864a7'],
        ],
        'filter/plex-file-missing' => [
            'names' => ['Plex File Missing'],
            'descriptions' => ['e2eac3f2217bfe4e9349ab45773841ef5ec62d51f71e3a50cd8969154fb93e12'],
            'configs' => ['82bf407539e736a4a0dc37e90690703bad462904187aa0d4cf4647192cf90bb9', '9d8965f88f24890ba0438a877fe2f3803ce877c26d8750e214008ac36f4e9153'],
        ],
        'filter/plex-intro-markers' => [
            'names' => ['Plex Intro Markers'],
            'descriptions' => ['03cb7723fa5485df90e68b723b3c3160f1e7f2196e78e7ed4f04c8be3252f08f'],
            'configs' => ['1817f97f34761e2c30d4dfe446e3777ab86a896d4ecb16a4ce9c0aed6ade9436', '58522fe7cc0f4fabeaac06e0b3ba55b9e2cb6f7186fb1ef51da14563461a3730'],
        ],
        'filter/plex-title-mismatch' => [
            'names' => ['Plex Title Mismatch'],
            'descriptions' => ['a3354ffedb05b4962f251a3e0ca4fd026010fbf7f707b647417921c5858a7f99', 'f12c837df06200e6ed8e9cd89451c90010de06f626312ef99b111c011a11811e'],
            'configs' => ['3e7365bbb20872890b10cff3f7fb141f91f590e63e4aeb17b4b78eaa6ba41e79', 'f0ae0d0378d0b21535bfd7919ce6fc9896b381d3743132f6384a56834943724c'],
        ],
        'filter/plex-trailers' => [
            'names' => ['Plex Trailers'],
            'descriptions' => ['bbd7c3e81475ad05a455b80f6bd6794ade49f9ec1914401838165f5b3d26a788'],
            'configs' => ['0c6de3c35af9888685b43d6932a41742ec17736f6fafd9a4dde02deaf3c8fb53', '108f93d20ba0c13005f870fb1d9c478cd025c61052d1067e3a325824de8126dc'],
        ],
        'filter/plex-year-mismatch' => [
            'names' => ['Plex Year Mismatch'],
            'descriptions' => ['372b376d7488c1556a95ea5a76bf718517b1404b1242d7d9b47326c2ace951da'],
            'configs' => ['172e890fc0618bf165bc1a968714b534e1a0115a3e9622b1a612b2fe52b3e5de', '90a1bc2c396779a24c7aa6f04cae6ffdc223e2cf5621bc7fd6fc3fdef12b8b4c'],
        ],
        'filter/pq-transfer' => [
            'names' => ['PQ Transfer'],
            'descriptions' => ['0ab474057d0947f1d4f80ce8cbd16e90fbd547481b8468ea0617aae6f39e4da0'],
            'configs' => ['275b2f28c921dbed369d34efa0e69ac502dbc42ed5a73b19bca631a130269e80', 'f70755e5d0235627c485a00319b60057c00a5403b91de798a6229ce8a97464ed'],
        ],
        'filter/proper-releases' => [
            'names' => ['Proper Releases'],
            'descriptions' => ['dfdf7765da355cecc4b1999259358be1e424fb77a55f3e7576ec60aaed0042a8'],
            'configs' => ['0d589d652075dfdcaf62e0dd232dafdb187ba37e956ea7fe11baf56cb6682a98', 'b1ddf04dae9307cc568a40064d4e579d44beb822ccb1b8d4518f6d95d665a7de'],
        ],
        'filter/recent-movies' => [
            'names' => ['Recent Movies', 'Released in the Last 5 Years'],
            'descriptions' => ['170ec8acf7f41e6230417610a6b142be55555d20d114fc98d780ff5b67e03c5f'],
            'configs' => ['d2eca6f7b87054f59584052bfb69372ad03dab22987812205ec88c4ba49e8172', 'd5574a6f5562479130743ebd494229174001fc771f40600f7622751675bd5970'],
        ],
        'filter/release-group' => [
            'names' => ['Release Group'],
            'descriptions' => ['39a76fe46b3212d3a268cb7439c36b9390db87a8bd8cf4542f55a696502f6951'],
            'configs' => ['534b537437adee43d46926b197f1648c1c60e4855f97c40a865d50ec7208a299', '64b7ce24dde67ad21a55f93f34cf064db5532d0593e61cf1398e1bb0018fcadd'],
        ],
        'filter/release-group-mismatch' => [
            'names' => ['Release Group Mismatch'],
            'descriptions' => ['9565e9f99342b61c8ce16314a0b5b38b731b6af10ae5df7d34b32da983f08afa'],
            'configs' => ['12c3559dd262058964eb2734074319d1a5f3c38db0037a323a3b2797433af2f5', 'e5a495b2b34247d3263b3f2df83cae24f670fdd06e62e24b2f99292eef45aaab'],
        ],
        'filter/release-resolution-mismatch' => [
            'names' => ['Release Resolution Mismatch'],
            'descriptions' => ['fe8569a4fd80259d5077b3eea0e5924d8f764b4c3c07f4c5110a32169442eb00'],
            'configs' => ['76b36ba17ce0ae4f317c7e3d4f499cd26c1d59277cb293da0dd5fd5f8e389196', 'e318ce36cc61f9007b86c98b4c059cfa3af5b0891b6b1f6983fdc31f7d3cf341'],
        ],
        'filter/remux-releases' => [
            'names' => ['Remux Releases'],
            'descriptions' => ['fce11d876c7d310d54b1651b3a535a5039b338507fab0a128e85fd26927ce689'],
            'configs' => ['889d00b567fc90067435bb67bb6eab1f6ed4a168554720e50a0552c35628d3fd', 'b79739ac72b095b2c6f7f8b5acade6e189b0e73cb6a1e31dbaa629e92469daf3'],
        ],
        'filter/repack-releases' => [
            'names' => ['Repack Releases'],
            'descriptions' => ['87da9193c3d16947fcc29c1193a526899acdb458b137cd8aeafaeead37a084c3'],
            'configs' => ['0ac4a970fe27f4729515bd8f55bd20019353ef2f5cacaaa2b0dd0b61eb5421be', 'df5ea08abe9ca51b1f2bb84a4ae36a2ad5a94d604055ba31a1611ee7af082b7e'],
        ],
        'filter/sample-filenames' => [
            'names' => ['Sample Filenames'],
            'descriptions' => ['d8278efb7822e6e611638b779209a9f011fe6020ecfa64aacb3eb6971c1f76f7'],
            'configs' => ['a2ee37f9334fe6104cba0f41c2984df8b481beb3db26e0911e624e815626c189', 'adcec51f4a43f24c5e39c54acb75c190fec3298d8b787f9826a6d334ad039528'],
        ],
        'filter/sd-video' => [
            'names' => ['SD Video'],
            'descriptions' => ['a7eefbbfb7cac372401326113f77906abfb60cdca74b19e6aa153783e04e074c'],
            'configs' => ['58edf65808b4da7b9dcc1a60b3341c7418ed4f42fa39e4e807c9eb8b9eee358c', 'e31612ed23d7136858f9f1cc93d0b9776ba2b3daec5cc73d8c87fb23f357f601'],
        ],
        'filter/sdh-subtitles' => [
            'names' => ['SDH Subtitles'],
            'descriptions' => ['f3729cc6ecb91a70de7ce9b516f3b8ec3b3b2ae6a739b0b3e8c5bb09790d3b9f'],
            'configs' => ['3482b56eb6e870819e188b8a77d8628017e9f766b76cdf017401d7425a8eb5b3', 'db161b0627ed9163b57c03d4f95fbde49fe0e7ac860050bc39b0abb6dea6cb4e'],
        ],
        'filter/series' => [
            'names' => ['Series'],
            'descriptions' => ['4b362084d0ee564a1e39b9c45aabb77e1786ade87b44ec80729d886fb85564ed'],
            'configs' => ['5eb5073f991ce26a71ee0c38d9e4f80b04c2dd1564817f32ddd1c0016f8205bd', '6a0a7238505ab521e3ac177ea4ed1a3a16e013192e2fbf7faeab6e4a52166b26'],
        ],
        'filter/series-not-in-sonarr' => [
            'names' => ['Series Not in Sonarr'],
            'descriptions' => ['49e7abb1b6597e1755876f17a435225e2988a0726e79a63920c522ac1cc8ab72'],
            'configs' => ['4ccfbdf92f439b7e31e08605753f4ed561dd0c1e6a0d5ea63206913ce0af6860', 'f496270d849d234a34f10e17a089746449b3e84f6d242f5021a570b714607aa8'],
        ],
        'filter/several-item-files' => [
            'names' => ['Several Item Files'],
            'descriptions' => ['c76d9ebaa2164387f5ea5d1932f2c3f3cae3cc794d2d4f9a5059df216c99c67e'],
            'configs' => ['412e95a055bc5de7e052e790ccc81cdedbc18cfc04f4bd6cad4c3ebd45c4b203', 'eba410153af17b67000b482904136afb3a5675646d5f39e4086fe6641eb7b95d'],
        ],
        'filter/short-films' => [
            'names' => ['Short Films'],
            'descriptions' => ['bf766c91ec98ccd8e03d7919ca52c293c768848ff138d6e9265b2ad027693aa4'],
            'configs' => ['0adcb8f18f76bef00fa236c5bc2ac9c82e86b848262323e279cb2015862f3dd3', '38f7d84be9a9d47f2e9f7687d87ff1bda02cbd0797045091ac7fa79d7a3a988e'],
        ],
        'filter/shorter-than-title' => [
            'names' => ['Shorter Than Title'],
            'descriptions' => ['28c273edda63f5ec6f16bd8dc0d8b34d7b614caf921509e257313fc0b162ede6'],
            'configs' => ['14dcf7b233529b0353293113708bf2514a5aea80d57fbe1a107be099f8bcdce3', 'ad929ef25276a7f221d0385df54c3e6195a002472d6aa92821fca2a6e8af361c'],
        ],
        'filter/sidecar-subtitles' => [
            'names' => ['Sidecar Subtitles'],
            'descriptions' => ['3c9d76dfb662abe5ac34f5913383980dff2434706b8019c2cf868827f468f469'],
            'configs' => ['60a3a1f4d1ae6551ade0dd5c15e24c2601a7bfd247164588e935c6b5f6b79a92', '813cf10868919d3aa83579f1dafd9f38bbe5d3bce3a41622fbf18e67f4d9d651', 'c4ef922e70cf7aae5b8f71f7a3dc84ce5dcd35d18b30f529530f471871dbf492'],
        ],
        'filter/silent-video' => [
            'names' => ['Silent Video'],
            'descriptions' => ['df0c3130227c47c8469426e61717e1515c131baff02e68f301c518295886a388'],
            'configs' => ['3412495651498d456f07f914fd6d3da4f632731c306b2abe07b37d4486d222be', '879e4c26ba428c6d8db9e5a37c3dc506e2a866c2d9401c5008bc0eb5dbda7e93'],
        ],
        'filter/srt-subtitles' => [
            'names' => ['SRT Subtitles'],
            'descriptions' => ['25fc0191359fe2e91bf05925add22da6e6c445447d5334e3dbb176220e375a1b'],
            'configs' => ['68508b4689c32ac962944ca2f9d329fd5b14cdde4835dd8c1a1e1883f2526133', 'ea555a3cab39ff72bb7457b23ce87136b1ab92f27231b8831a590972cddd5743'],
        ],
        'filter/stereo-video' => [
            'names' => ['Stereo Video'],
            'descriptions' => ['0e2abf028e79d054d68243e3cb133e663e87c7b3912edc115ca281c3a80c823a'],
            'configs' => ['52566c691e24d3772a696e342f45306d6c73b1cd7f037beb14b6bf8d16ec6a0f', 'fd9eb83af14a86049a7a290aec8bac251983ca691daf4d5e651d1191c29e37e9'],
        ],
        'filter/streaming-service' => [
            'names' => ['Streaming Service'],
            'descriptions' => ['698079d7df89ae30e8e700d09e46a9dd1eafe171ad37c986179f6b521f466879'],
            'configs' => ['4d023fc9eb0903afd45429315433db976fc8d57316f6db803780a104edd79f9f', 'acdd8da794d400a13e0c02795e7b018dfc5c2908de0e1dc7789aeba3c41caaeb'],
        ],
        'filter/strong-imdb-scores' => [
            'names' => ['Strong IMDb Scores'],
            'descriptions' => ['f70f25e95424447e795083907d4743971aa60a1f00b08c6e6bed13d103011008'],
            'configs' => ['196fad654926af3146c589504ae2ec6d5cf9d602affab6a04efb85dfd73f4f01', '9bbb8db2a0ad82edcf1cc57a4c62f2e5bcd3bd0f56f638310e0e0e7751401404'],
        ],
        'filter/subtitle-files' => [
            'names' => ['Subtitle Files'],
            'descriptions' => ['0a3c6e4965fb6dca7c1a81a470f81738a731c28c4976a6ea1f930b50ce8855af'],
            'configs' => ['9cbf95b477793e76cf2c761ca776cf0e7f39474a001425efd1df5e9911aa3113', 'acdf8c3ab2f107970ad5219a50aba1152c675f86b1267104c187c039dc8a533e'],
        ],
        'filter/surround-audio' => [
            'names' => ['Surround Audio'],
            'descriptions' => ['5cb1475e376296b54c472380cdbcd013dec6f444e859dd2ff7295369570dde61'],
            'configs' => ['11c38e316bffeb76f5005d97ed3547c93268603059197222dd5e71b4fad34504', 'b6bea984cd6802083d82929cfbe1bea983a1db0283bd36b46f802c3889c2bda3'],
        ],
        'filter/text-files' => [
            'names' => ['Text Files'],
            'descriptions' => ['e2b0d1f163d6df72f4f213e8c9d531008c14e09c4ba65edf169abc9a751679c7'],
            'configs' => ['000367e11ed9a79681ed9efd999ea4a65c9086671a34b30bf4d2cbf51bc6d098', 'c727fbf35f4567f591b51e78d43ddf3dba44fefe2a2a239f4fc141a65e93c496'],
        ],
        'filter/tmdb-match-review' => [
            'names' => ['TMDB Match Review'],
            'descriptions' => ['c28d540b427036d0ff6a6b18a865d635a4db7137cef61367a4f4aa36a86a0127'],
            'configs' => ['2c430319716918f60ea4ff561fb1084726a6bf5898e8c005ab786856a64a944c', 'b111e4e481d62207bc5fcf9b3686fc97135d7614f0e24cc11f9fb88d070e2ebf'],
        ],
        'filter/tmdb-original-language-mismatch' => [
            'names' => ['TMDB Original Language Mismatch'],
            'descriptions' => ['4094a0e7d0ded3c4eace6e4bbf34480cc3eb7a7943fdd8f6b85922ff1bf19ecb'],
            'configs' => ['8cc89dfe144425c5c27a141273e56f1a71f727287c8c7cb1d42c5358b3e2227e', 'd80a3ed864bf1bf2e373f670a57ba584fe40fb033701179202a520906f380fe0'],
        ],
        'filter/tmdb-year-mismatch' => [
            'names' => ['TMDB Year Mismatch'],
            'descriptions' => ['ac247f5eba91be613bd71ddad6a7f7d8316b64e641b2b7c9d8b4e6aac9d00e5e'],
            'configs' => ['296e12729c1320e0ef78a77d4653f7a33f80c89dca7c991c13da8d1b0fdad88f', '768813561944cf446c9676305cb1654df370ab688b2863eacae63a6311d5c0da'],
        ],
        'filter/truehd-audio' => [
            'names' => ['TrueHD Audio'],
            'descriptions' => ['ead3067217c8bd29b2f4a6fcdbeec72d04e84c6e33ddd1008244b86059ef71cf'],
            'configs' => ['50152bd93841c6523cce7f9769b7dcae2f72a82e9dc3bf3515ed69ce2f82e0a2', 'db99e739bb0af876a63d136f919d1dc1a16d2de148c4b4965b81e73846c6ca31'],
        ],
        'filter/truncated-files' => [
            'names' => ['Truncated / Damaged Files', 'Truncated Files'],
            'descriptions' => ['b6f1d3d5f2fbfa1bf33176607cb9c52d970f803605f03018c00d74c21968d4ee'],
            'configs' => ['7c84d9f1a147086cd8d00a027be72fe2891b152667f32438851a191e69e3a07c', 'fd70e8f7059000f7c54ee853eb076f8d1991bae1bf7c3631004f71ad77f50340'],
        ],
        'filter/undersized-episodes' => [
            'names' => ['Undersized Episodes'],
            'descriptions' => ['a937bf96b3710c3f8fe713f731293f6ac2ac69e30847dbe554fb72b38b1ec183'],
            'configs' => ['11aa2cfe7ddc2151d14709e69df5c0c781f6abd86ccd92f9ea900a7d079e24ff', 'a06f422768f36a978d1cb178825008ff716b83e722e46243fe6ed5e7f17b08ea'],
        ],
        'filter/unmonitored-episodes' => [
            'names' => ['Unmonitored Episodes'],
            'descriptions' => ['dc8836bbced0ebf52c7d17f308061e9386c335200146553823ce73dafac86311'],
            'configs' => ['958d71a1a9b4815338cf7795b1cb5b8cbe89ec5fae91fcbf86077a867377f1f9', 'c4dbe1c921135f815499912e67d92e75704f4b4f25ad4dee34bffd0ff6a8c6a9'],
        ],
        'filter/unmonitored-titles' => [
            'names' => ['Unmonitored Titles'],
            'descriptions' => ['a0e9617b141264bb19b73ed4f9c4b30a45e269205ba3c7b6fb847f65342fc18d'],
            'configs' => ['23ff886ff64a0814d2d906cb49a65a10ed7d5e5f302a61a9bf03d7f147bd36b2', 'e3cd1945b1e4a94b568de71c627a2c71c17b36ac80aadc47af05e5a3385d4393'],
        ],
        'filter/unparsed-files' => [
            'names' => ['Unparsed Files'],
            'descriptions' => ['4cdd28002246b0e102c2020f2a63f3a9325fdd672800b05dc6061beadfb97194'],
            'configs' => ['107e87fc762a57d7dae12124eb4113b217ac8d51e140d1a5312dbb0c8e123d84', 'e360d3dbd89f00f8c7cb987eaa76012b199f21531a22c424322b03c2fc5f04dd'],
        ],
        'filter/untagged-audio-language' => [
            'names' => ['Untagged Audio Language'],
            'descriptions' => ['f3b58161e8c4ed2b4034a956439f66e14838c9b4e3027d15865c75c3d46ab0ed'],
            'configs' => ['51258e5a3d59a73fefd379d230a51c8e4314efaf385af74eddf8bed27c4eb549', 'dc839c030160c2dd43829c5973bac1fe6b2fdf67400a78f571a667c14194af5d'],
        ],
        'filter/untagged-subtitles' => [
            'names' => ['Untagged Subtitles'],
            'descriptions' => ['f6342c7d5d531d5fbb5c8e3c95a80bdab88023177de3293dc265a12a6898c310'],
            'configs' => ['1c344d5bcb86d51e8bfdb5cae28b79705858040d5e657fd1dfcccc84ff8d7892', '1f5ce2d915000596c8d693b3a770697f3b15267e85b513ba01e795144753c187'],
        ],
        'filter/untouched-files' => [
            'names' => ['Untouched Files'],
            'descriptions' => ['477be8e23b1084ee04ef516703c15b01d2580b87ae1df0571f7fd4c1f68b4eed'],
            'configs' => ['e67f6a3c7617fa2fc472c1f472c050e9e8e71f3239744a6c595da9dcf35d8ec0', 'fccb73c8a0e1d473354c66e33a242ff8387c622cf5f37eaebcb905ac90817262'],
        ],
        'filter/variable-frame-rate' => [
            'names' => ['Variable Frame Rate'],
            'descriptions' => ['fbcedb473936b7fc5095d58a81534d9b8fd11bbe32ffd7f4e1e0c9ba4255d55f'],
            'configs' => ['0ca3134b87fa0ffbec1d0724f54e86f9acb03ff8ebb1cd20bef0dd0cddcda97a', '24af5924e0edd6496411883e032cd228a24008ce2053bfd799a836f003193bf4'],
        ],
        'filter/video-files' => [
            'names' => ['Video Files'],
            'descriptions' => ['4308e14b399b3563687b74390c13764d2315a5a584f07213cc9dc5a1c65da647'],
            'configs' => ['44bd93096c715eb532a782e9d8ee8aecc22fa2107f6b323c5b9b9a6afa45771e', 'fb78e3a82e30fbf4d79902c938eac0c0704860f3de54eea80af7cd5ce933869c'],
        ],
        'filter/volume-size-outliers' => [
            'names' => ['Season and Disc Size Outliers'],
            'descriptions' => ['7c9ada3ea4ab904b85e3c672bbfb44ae93fe1e4daf02971b414672b8fba104db'],
            'configs' => ['2af416b857605eb3e0aee297d9827bc16b57528fe3a0b539909909309bb908fc', 'd077ecf629306b88051bdfee9aef04788b0c4e637a683fdf8ef07cbc6c225fe1'],
        ],
        'filter/webdl-releases' => [
            'names' => ['WEB-DL Releases'],
            'descriptions' => ['c5557af8583463bb089ce49f601f95d1241f10f7cc7129d862b60fc6f2f2fd4c'],
            'configs' => ['1a9406c78c9f18c7e871dce202691784c2d7b552e40b67ba9aae1dbee4e31da3', 'cc5526e01afc563cd52edbc327a65ab090b88be96c2361486867b9276d192c5c'],
        ],
        'filter/webrip-releases' => [
            'names' => ['WEBRip Releases'],
            'descriptions' => ['a6ba491dd68c7b97611d34f690641bd4389e99a6dd954fd3624ea3ed561600e5'],
            'configs' => ['08d9293d6ca0059bfaa937eebfb56b9e4b56b69b5a262a2d6f6a54cdf4132a85', '09d4e9cdfa7958749eeba76dd3519c1516c57e1b8de4cf623e58a6b758cbe9a6'],
        ],
        'filter/x264-encodes' => [
            'names' => ['x264 Encodes'],
            'descriptions' => ['8c26be9ddaa30983a9421bb226285c0b924b95204b5539da2a193154c7deb998'],
            'configs' => ['35c978e3950cfa3101101892a00d5423048fde8100b536f79fe092ccaf432c2f', 'b3a3ac3f38005a6707750902986363c371d8a6c9ad13860750e6ef1bf76b0f98'],
        ],
        'filter/x265-encodes' => [
            'names' => ['x265 Encodes'],
            'descriptions' => ['5abd729a685235a0d0e740df7f78d3024d35db89e69b6852f27a2fcaf3d7ad59'],
            'configs' => ['7c38e58fa6c24dea6d6311bb030b177712894c07fbd46454677ba86c986293d3', 'c5cb4b8e557d8588abab9cc02b3dcd187e6f22d8bbcf792204b9b233b83969e9'],
        ],
        'style/4k-highlight' => [
            'names' => ['4K Highlight'],
            'descriptions' => ['d1947dd8b84cd0e511f09420a055cc8c54ae528c77f05d3e13a9d6fe665e767f'],
            'configs' => ['64dad3f198d0f64c333788973a0ec370d997cb907765b1992c399986c4c73071', '69e5cfa4caf2b8643d6f44e0566c6efd03a679cd49b09c89b2ce1a209f7b8f8a'],
        ],
        'style/audio-and-subtitles' => [
            'names' => ['Audio and Subtitles'],
            'descriptions' => ['e6ca2456d93264366b4562d511553572221a00e975d797e12e550159986b971d'],
            'configs' => ['5ed89ccfc9556e2fab0190bc063e3ce13b615d23bb564fbe58059744fc976d69', '8f4945bf0361b5d131eb44a01d00a04c31a085deb1f395191f7e567e4a999388', '96829365c8600623a8a086624e0fb8da8d490c3ab82b054a121081a590184b58', '9a664f2146870946a8aa99d7b70f3d77acc7cb4fae523ffb2d455817c0494e98'],
        ],
        'style/audio-codec-colors' => [
            'names' => ['Audio Codec Colors'],
            'descriptions' => ['fc0e7ca44b14b8e8ccd66a19424486ddbc273dcef2f3ce9b601bec01f1bc6dc6'],
            'configs' => ['aafb3c979f9918443d413586e87aa868f0bc4613c7d60888f16bd4239a2a8577', 'c5a88196b7a1fa096d1713e99f038a0e0969badbaa6346a224b440812b41dc51'],
        ],
        'style/audio-count-marks' => [
            'names' => ['Audio Count Marks'],
            'descriptions' => ['b3187c66e0543ccba533426344f4aa4ffc43c0743389002df0cc523ee61dfae7'],
            'configs' => ['06a631a6196222120e368df57b8292606fcd3430295cef15ec5e8cb63f6000a2', '0d450e2ae097a5268680e569a65fc535abc52807547cda5dfc2b50fd0c480afa'],
        ],
        'style/bit-depth-colors' => [
            'names' => ['Bit Depth Colors'],
            'descriptions' => ['ecc4d922c6ca93abb2763723eb133b7b55ec2b1183ff2a430c43030fa1d86775'],
            'configs' => ['1caf8ddf7df8643755838ae3ad407c3c8aadeb9c41987e6cf3d8575058984716', '8882a0c2b4d81ded372811e46216ba52628507b70f8bf4c5abe733178ca700cb'],
        ],
        'style/bitrate-bars' => [
            'names' => ['Bitrate Bars'],
            'descriptions' => ['086d23e789651988040ef1a1d7caf0d694a9ff73727b35038ffa1b05c7b75847', 'd506dbf6e337fdc94ca3ff443a2c3131f1da15f9dd68656c21ffbdbdbf1d98e5'],
            'configs' => ['180413b5fc32d12953f16aef7d75e4bb06b6d31190787d43245157b980ae643c', 'a11b925a2bfa2127fc9b3dc1b5bd7b273bd093cbcbb586e0ecb36d3278c40f9f', 'ae614a1beba23074807f2be5272d55d35c7b9786ffaae9c2eeecfc719b38c957', 'e59d69151e504dd056aefad024515684e444aaaebe305d031d0788e21ddbb690'],
        ],
        'style/bitrate-colors' => [
            'names' => ['Bitrate Colors'],
            'descriptions' => ['19607b90ebd6ea9bd43fe56ec8214459cf8fb961cacef0ffbdf45d4cf267b2ae'],
            'configs' => ['18c48004147262b04e147441c64208b81b812f390201651c8d4708353cfac66e', 'bc3ce177b2d50d151d9c5cf82bdbfec382395ac6c5b5bb233c50169e3843eb26'],
        ],
        'style/certification-colors' => [
            'names' => ['Certification Colors'],
            'descriptions' => ['69dca96f2cec61e946646d348cb2c2591c9094b59a5e60e8b01a6a823620e7ec'],
            'configs' => ['4daacb1b80a5d4380e46cc49433dadd39f2e269b97e629e28e6586fb32fce325', '8692a5a862b35b32fa7a0eae1660e9b4239223a67d91ece1916995cf573e7e1e'],
        ],
        'style/channel-colors' => [
            'names' => ['Channel Colors'],
            'descriptions' => ['b0090ed64b2c02069dd4d0ce73e26b1d5daab4168e4c961710fb161500419a23'],
            'configs' => ['34991bf742d2d7d67f67b9f8f3d6ddd1893687c40c6bc211ada38c72a6248847', 'a94200e18199fb2eb8591d33f2a7a80bb928ed5226be00e70c0651cdee3e8a85'],
        ],
        'style/collection-health' => [
            'names' => ['Collection Health'],
            'descriptions' => ['1a0d45c2eff1388a84c13110b43b884cd547faf252cf6aa0442670b91da37a0a'],
            'configs' => ['291755f9018c75866c015929892f941aaf7b6a7b17f5a081e65ac2fe11eeb9a0', '9b93b466c2377e1cad33e98e23338370c95c1a61b26801c7ad13dd9a4247c177'],
        ],
        'style/completion-colors' => [
            'names' => ['Completion Colors'],
            'descriptions' => ['34a7abb4d2a428d015092392fb3ab28fea91ba9cc4167ce29e7c78f2d529fff3'],
            'configs' => ['4897dabffc6d31029744557f882045eff35b162a86f3ba39d2226ca25df52e5f', '71c82ac7f8b52cd50f614477d236c23a41328a51a768f3a2ed4c1a6f4e86601c'],
        ],
        'style/completion-meter' => [
            'names' => ['Completion Meter'],
            'descriptions' => ['cfd7c039c98a767432f242cb02801dc805ab49c6b285c5284d70a18d653da72e'],
            'configs' => ['23e3c063a5873037851ca2a43d4cb34a5fb14ca094e11daafd5f2958c160cab5', 'fa014bdeae843a745222533722ff0794f893ee589401c2eb2e62ce4b97b55d05'],
        ],
        'style/container-colors' => [
            'names' => ['Container Colors'],
            'descriptions' => ['793659441ecbe9ce52740a674c8fa311fabab4c0c887e97017829e3e54aca8bf'],
            'configs' => ['3ede91a041223fd83f0026cfbc9c316103b76f86d718bf703c1c4e71534e157f', '7268137702d460dda862331deef379830e65d123c57986252f89e38b8bcca029'],
        ],
        'style/country-flags' => [
            'names' => ['Country Flags'],
            'descriptions' => ['73f32a1173a9136ffa757d7125c9e16da90796970ff55f220a8976321bab0272'],
            'configs' => ['0ede22c6ed96e619c7ac6089952972503eaee71d594c4bc48e04357e016d4a23', '15abed2812976ce0fd149abf835d22907783fbfa9893ce3ada00075f970d52b1'],
        ],
        'style/custom-format-score' => [
            'names' => ['Custom Format Score'],
            'descriptions' => ['315d25e862bffab2e7b973d51505a742d67544b5b578f7b5346f00bd9b26dd00'],
            'configs' => ['131b1ada2193b03362a48c7493e74ed07c9552b24f6e9a771fbe5b418ede4795', '1bd95eb37053a333bd961e2cfdac60c5fc02158bf0d3ef26ffec5d3d233006b1'],
        ],
        'style/custom-format-score-scale' => [
            'names' => ['Custom Format Score Scale'],
            'descriptions' => ['89420c4306711ff1b15fdd49c0e58340c2e3fea84961a43fa8ceb2f1a4444a62'],
            'configs' => ['e512be337fd4346c36c8fdca8d087c2484c63d4c4ae0cf55c359ddacaabd2f57', 'f3a5c14911da3ade2915ff2c8546b92dea2bc7a568196efafbb92e65ecc24d62'],
        ],
        'style/deviation-colors' => [
            'names' => ['Deviation Colors'],
            'descriptions' => ['da080003585624c0096fb2b7494c4d2f7bd5edac4c04af32d83a56f6fb1815c2'],
            'configs' => ['1da64116a7018764c73a68613f0de80eca35b7c0fe2f61bb7d6bb8938b466e2a', '9d990bca1c38d646c6418ae163d18b21f7e8e0c3ee3522368f387f4bdb6f2b1a'],
        ],
        'style/duplicate-marks' => [
            'names' => ['Duplicate Marks'],
            'descriptions' => ['d1ba8bc6202c44f059ed69857aa0a2eb46f0760410038c1f980f78474b034ba6'],
            'configs' => ['7f444c48e4dc754fa5d24cfcdd09eee72a1ca151446be6bf0f4ef2a877030ef1', 'f3bec2d27333e4424d4574414ea176682b314ec946087d1ae85114be553c41fd'],
        ],
        'style/duration-bars' => [
            'names' => ['Duration Bars'],
            'descriptions' => ['985b5f4c18d7519e4b23831ce9aa4c6e8404a8feba7f31b13ac7f919ff5e3585'],
            'configs' => ['14c704249e67d976c34c80e232e73c275661ecb630a06e33c4e35f4cb1995568', '880d7821aff4a4771030f267126d3281ed78a12f14c79604425c5799696d304f'],
        ],
        'style/duration-colors' => [
            'names' => ['Duration Colors'],
            'descriptions' => ['8fed9989ba405b65bb56a6ad4c56cef771c4db73b0d87e9ee51b9944b10e040c'],
            'configs' => ['245e9070d8d188bd2b96b8ac0833d131f0cb4e9e3174a2e4573e08d77f653d5f', 'ace0c92f03059f9f28499439459f47815b63ebfdadbcb535e6569922d349badf'],
        ],
        'style/encoder-colors' => [
            'names' => ['Encoder Colors'],
            'descriptions' => ['b2e386f59e80dd75448957df5f8b19e07645994c8d8b5894fff48e5a1ce3cd69'],
            'configs' => ['94bdff2c1ee7e9009568dbb872d4b8e9dfb26c28c92473ac1a076dc6511f4074', 'b9d589c22c2172193cee9f89b279511b5238dc2436d5cfd89d72cea231799029'],
        ],
        'style/essentials' => [
            'names' => ['Essentials'],
            'descriptions' => ['17845708bc6e7ef9f02ef53755cc0f0a721540ec65d9b24e232ffc0346ef45b6'],
            'configs' => ['32357ce77c0474ce404c9f267f841ed075eb8a878dc078f324f0e66f577ce49b', '380cb45cc3814fb4d3629ac018bbc9f5958050e6152208475fbabb843a436f5a', 'f3ffe7d90e6932a524ed45641cc800d68ad0141b973660f8903931f90942cb0b', 'f4316c9dc7bbd810667dee905c3350fa876a0872c103cbd865f0b1ed9c56ef64'],
        ],
        'style/extension-colors' => [
            'names' => ['Extension Colors'],
            'descriptions' => ['1e67b576e74962f45b4eacfdb581acf8f8152d0d5ea826d4042c42cd58d86cd3'],
            'configs' => ['64bd8dbdd07b75e7b23f872c14bfc474a8d349164dde919b48e27c493f65de28', 'd473ad41d3b330691dbd983f894e85c039d724aa36f5ad256890b7a5cfef32e2'],
        ],
        'style/file-size-bars' => [
            'names' => ['File Size Bars'],
            'descriptions' => ['59cf2c74634cd27301272a7b4b527709c3318c385e704fadc8573359e9ffd035', '639d68ebd3df22f2ae672ee5b66eefdbb4d3e2177c05cac677ef90fc202899da'],
            'configs' => ['079b7b260616cafa89d15c03057d476914e3f608df77d527a30c8cf6f3c733f0', '14cf18b9c454148c0438a4f79e1edcbb3f76da2f3bfca6329c8c3563ea9ad507', '6a41a35376df9dbf256e2267e2831e9baf6a0ad2b5ea9c0d485b163a91d61292', 'c5610640a786f90be76136e4a1cec5b116ba5e1f1868bdd75f9b8a1403c90726'],
        ],
        'style/file-size-colors' => [
            'names' => ['File Size Colors'],
            'descriptions' => ['463fd67d69157581e14f22295ec7e2e314edec344fb071c436549078a01309a3'],
            'configs' => ['081212ce30b7bf07b7880b0005725682616505f5b3fee842fc0c9e486ec9df23', '85c8f2d3802f894f526169599890c99bc52e443f8548a70a0283de5813a26758'],
        ],
        'style/file-type-icons' => [
            'names' => ['File Type Icons'],
            'descriptions' => ['5348886c2aeb3dae217e4a4e13df1e9843d952e9034a6ce9d385b8dd9ab12b78'],
            'configs' => ['96b70234c786811d3b2dde0e52dec1a6a543af0bcf251330ba797046c403b099', 'c816a74231d56f328416067364d23416f86dd9eebf20a03447c6229bc8f43b0e'],
        ],
        'style/frame-rate-colors' => [
            'names' => ['Frame Rate Colors'],
            'descriptions' => ['86e911b5f861c95e36370dfbacc023bde1f2ade2b22110e4ef4e6c605e3a0601'],
            'configs' => ['5d0a3ca55e045d308b6532d16b60c4baad85f0c330e7687aca56215953d8ea61', 'c3041b09629c3822871d3732678c1339705feabc55e0be582b9ef75f46a87c2e'],
        ],
        'style/genre-mood-dots' => [
            'names' => ['Genre Mood Dots'],
            'descriptions' => ['dfc972e8f41efe9ae02380134246f0da970922b18d9ae485a645f15d4f19d705'],
            'configs' => ['311bff6f5375b96cf75cd09c426ab395d53379b0bfed60663ec17b69be3cfa8e', '90cc970a9b427684e086b900e4e2548f49d1af39fcfd090968de325af142c204'],
        ],
        'style/hdr-colors' => [
            'names' => ['HDR Colors'],
            'descriptions' => ['4800d8b0e58f221123807320c1115ba007605ce790ff0fc095f47872084a7f8f'],
            'configs' => ['2455ead27aa9da69bde6168032c4dc45cd98373c77f9265ab90f1cbc52aecdf2', '832b69fbc4dc2a8ec08f83c8dc906b754c54f6e5533939158f9bc653a475afa7'],
        ],
        'style/height-colors' => [
            'names' => ['Height Colors'],
            'descriptions' => ['ce4123f4bb119da2e228b48ed35801c65aab09673d7fc6dae370550f778afb8e'],
            'configs' => ['536201d79de28f869dea3a99b4c5f2d0969007a24aa78db0a0bf41eaeabe3931', 'e70b9c774e2309717b28a16e4003aa76d64357beafceef6c127158505e1c3cc1'],
        ],
        'style/hevc-badge' => [
            'names' => ['HEVC Badge'],
            'descriptions' => ['560d404f344079b429c775b6403d8ce07e3e567395bfb4f84cf4b970bd99ce55'],
            'configs' => ['c31484555d50c5d81a171a32e40cc3d06ad3c025b55b686e4e894bb5b59c5406', 'e20a166c46950c4d0cf40fe03b83136c683c7fa0d1e2ff5275fd05855a23766f'],
        ],
        'style/kind-colors' => [
            'names' => ['Kind Colors'],
            'descriptions' => ['179aee618e67d4e114867842f3aba210d33e59ed14507fdb8c06199e2320c44e'],
            'configs' => ['c4cb27a76a3d4cec3f650e0c12d8becbcd2ff400b745d7dcac43ad8f0e139a58', 'e9eb6fd70621a40f4fbb61687f23bd6ae5e9631470f72e9c522e946c3ad344ed'],
        ],
        'style/language-flags' => [
            'names' => ['Language Flags'],
            'descriptions' => ['ad4f4c41eec77811ed809b181faaaeadba8eb3ec09ae92c84a480232d4fd85ce'],
            'configs' => ['17e6869737c76400a9c1a00a3a6d03b219d801c50f395e419bead4f4d238dd0b', 'e25306de26b9e5d42636cf1c9709753c78cbbb3e411f509bca1106ec6dd9ee6a'],
        ],
        'style/lossy-on-remux' => [
            'names' => ['Lossy on Remux'],
            'descriptions' => ['8f12f4485e87a566bdd37d154baa9c94fc97d0fd5c948e42d9b75c90b9e8994e'],
            'configs' => ['75cdc47d9a6cef2f0880138ba2010ffeea94874ffad234dd159d5c783f917f6e', 'b08d7da09d96224d08c01b651f2a97e7620b8cd4965b30b1ca83b3c0fcfefe3a'],
        ],
        'style/match-score-meter' => [
            'names' => ['Match Score Meter'],
            'descriptions' => ['8ccb8238f86b146368ece6fd037dbcb50a3a89a18eb6cc8211aee3a92a08dea3'],
            'configs' => ['23e517f61a7f1310f77c06912d34dc174466390eed7ab0058a931a363d0261c6', 'a09bdde7901bfdbed7849ecc258e05a2c24c3996dc50a6f20b33e6227780d831'],
        ],
        'style/missing-ids' => [
            'names' => ['Missing IDs'],
            'descriptions' => ['9e05c0de5a3c53542ad085f468a114cf9ff63e611c225fa8fd328f06b2eb5fa0'],
            'configs' => ['8e27974a91a7a03f6805a8377960f8b7a2ce180a16a2060abf13d21ef08d61c9', 'd5faf4539f01fc75b1602f065b6f890fc73ac9e474451ed023aa63d6dc669028'],
        ],
        'style/monitor-colors' => [
            'names' => ['Monitor Status'],
            'descriptions' => ['ebbd3065050c4a9c45bfc73d6b048bfd41ccf6cd64e08ea51aee4d32b7e3bf2d'],
            'configs' => ['420843f03f78e47b4db1db94e24dab7bb87e9a148f09884f031d59d1b765d17a', '5885157ac869810d5efd6007f1ca4fdab348e406be2816c217309a8548fb05f2'],
        ],
        'style/nfo-status-pills' => [
            'names' => ['NFO Status Pills'],
            'descriptions' => ['6dc84596278330f0e2b13cdcac1f9a196e127cd06bc05a38e4200c6ad81cda06'],
            'configs' => ['b96ca8e8008d3e312dd10bd0c8c76588950b27a52f7154673bf9cd85e40c82ca', 'd2cb62f704bd479713baf2626a6460c12d4bcba096ab0ef1ee06ea5638cced03'],
        ],
        'style/original-language-audio' => [
            'names' => ['Original Language Audio'],
            'descriptions' => ['d13afa74b3597838804a169bc3b1dd021d347c5a355f2ea7458297bfc2828d91'],
            'configs' => ['241b8e8fe8385a67c65378ba572261d587af8f0074a00ee92b1682e36232c4c1', '2ee96c4644d414329eae1dc28172d29e66201791545788e8030797781b2c03cc', '3b5b0b5ec168a92b50d00ea84bfc15786acedc35209a2efb3f54ad08dfc48143', '5ceaafdf9a39d08fd422b310a19f2ab4335635af839db9d0daeb9e0ce38fc3cd', '7a3e1734e858d8e79b14d94459b00513a19563752ce9635b89735b4fb5072be9', 'c0589e86a1f596bc15428ba7b55c3bdad070496a66a5534f79d943fb381aeec6'],
        ],
        'style/parse-state-colors' => [
            'names' => ['Parse State Colors'],
            'descriptions' => ['7a887e3d94fe39d48fb06d8a68f853953c88261eefb8f41f9b4f74eaf74856ab'],
            'configs' => ['3abed8099a9cb8cb52347aa8a0cd9537990b7d5cd7aee1aab99c02769e7c8f76', '7817ed9373d733a6ecc1da5191ddb6c50321981bacfe062e9e6dc315633efaca'],
        ],
        'style/plex-health-marks' => [
            'names' => ['Plex Health Marks'],
            'descriptions' => ['8d4ba76161a8cdc3f765ef1ef8779e8a9dd4906bd8cc82a33caa6481286f4a8e'],
            'configs' => ['1da1745ca6778c03cd6d3ddbeb63b250a7a46542a6412afb3d5c444dd7e1ae32', '6537c355d296c67cff067c464ebc3960d274a57fcd2eb121d9c02abb0581e00f'],
        ],
        'style/premium-audio-marks' => [
            'names' => ['Premium Audio Marks'],
            'descriptions' => ['9a0b2e1cf83eb3d7c592d1a0bf455ed00ad36dd318eb44f43c35d0aa1178b4b7'],
            'configs' => ['5a3862762b9161cec052f1a5e330e1f4958c56b57612f3758d61bc397da520a6', 'dcf858cac852f5768cb1065626671b6ef5f75b2863a7eaca924dce639f2eac5e'],
        ],
        'style/problem-marks' => [
            'names' => ['Problem Marks'],
            'descriptions' => ['4eefd78e5ac0a2f5a5eb0ef82f8a87b1bcf1ab5af2b6d95af3d071c40c2284a1'],
            'configs' => ['183807100446a3dbb57f407ad280e5403ca6279563375c1aa6b8bd7597535917', '5a1e87ccf8ab0c047c8176608abd9886cd7eccf483b74ba168f3c714f5cc011b'],
        ],
        'style/quality-profile-pills' => [
            'names' => ['Quality Profile Pills'],
            'descriptions' => ['640084b09ab5d4c75db2b4eb8f30f898e6217374110cde12572b8c658ab206c2'],
            'configs' => ['0e74c3d0193789149a11b1db13eb583f8191133b8d96bb5832037ceb3f1f750c', 'bbcd4ca67f8efe28bce841f0e41a38c5062d961d0fae2f321c2298140eac8e66'],
        ],
        'style/rating-colors' => [
            'names' => ['Rating Colors'],
            'descriptions' => ['255c1c6b7c99fcc8d4fbe49d1b347f1ebe6a70f7d2e33dbfc72ef52143dabdcb'],
            'configs' => ['50468f4574ec5b4f0a55e10c33b655081800ee894e639c19eb2faa7c12dc30e1', '5a8d7273387e4d91e231b98d80a312ae7323e99966eadf718059d47eedefd5c6'],
        ],
        'style/rating-scale' => [
            'names' => ['Rating Scale'],
            'descriptions' => ['f4d7e0ca8208f7a3d0df7fb1b09e84c14134146cb5f510a3aa96ddee9cea9584'],
            'configs' => ['3abdca37a5f55345bf13e989825136bb1d4854ae55b3858d40409c1d7504e39a', 'a3ef1d035590394cd81fae6bf62639fc04285748a3bcba0f7a46b22b59f952c6'],
        ],
        'style/rating-stars' => [
            'names' => ['Rating Stars'],
            'descriptions' => ['1b17179a79759aacfbd7228a8821d17175fbaa12ecd2fb973f51ac7923500cf7'],
            'configs' => ['71c50526bd06a0a5ec861c72375171c74067708d8efbcdd391f0326a29eb93e2', 'f0b83915e2494b00a74a0edb493b485a84cb05992f53a889390cc2204ca2a893'],
        ],
        'style/recently-added' => [
            'names' => ['Recently Added'],
            'descriptions' => ['fa568f7be8512405e558abd88d5ef3a475117e9c08f49d736556661b7fac96a3'],
            'configs' => ['76ccd0bb3e0a579716eee9ff45900139387023ea4c320e1a0e8143d3d7389214', 'afae5485c0d15902eee83421b0d01886974bc79dd142f7987ef817e4d6a34d0a'],
        ],
        'style/release-flag-marks' => [
            'names' => ['Release Flag Marks'],
            'descriptions' => ['93cbe40f9fd06814edffbffa96829eaa103f0c7c4ac1e5e1a8b1f4ad0b8a1338'],
            'configs' => ['35cac6b2660db7a8527844e01403984df629320214d9d67ab14fec4f380d9a90', '8a2018ab7ef185309a1bf81c67d9185f96b3f335919568e1c9af2e4dadb0df39'],
        ],
        'style/release-source-colors' => [
            'names' => ['Release Source Colors'],
            'descriptions' => ['8fce9e8cd84e135a11df5c635722234b35f396f72b29e0f9f192e1b55f9d6dc8'],
            'configs' => ['5ecd364527c40055d31f5d19077abe57f8beffceb91695aef117debae433d8b3', 'ca9d8b22503a80d0c1e5e9b6a533d344a53815cadbafc329793407222a68cc7d'],
        ],
        'style/release-year-scale' => [
            'names' => ['Release Year Scale'],
            'descriptions' => ['053fbaafb72eb2450af38ed5ed3dd3702f9b1d2556f40b46a8de2bc6fa20be53'],
            'configs' => ['5e739135a2055be881d8eaa742516a1979d433f9bb2a865890c1fb73d3d4bf79', 'dd2e8ff3af859aca29ccd37726940cdbbaeea81b79c12d6a3b7ecc48b2f2f130'],
        ],
        'style/series-status-colors' => [
            'names' => ['Series Status Colors'],
            'descriptions' => ['2b44b0b06567ab04cbf882c78468897aca703699583b2f87e4c6592aeeac71d2'],
            'configs' => ['88e88a67a2e1c0122c8bbd7b48808fda983a75e34d5b4c140684c0b05233346a', 'a557e694d106a08b2566a4c55a133485ef5b3bdfbd1203c70a1caa7766c35f89'],
        ],
        'style/size-deviation' => [
            'names' => ['Size Deviation'],
            'descriptions' => ['05afbee4bae5966cb44d86732b06930320e71bf83b1124df770a8a731fe7bf89'],
            'configs' => ['065da2cfc8bbbf94d7fa984736f16f40064a2a473b8e18da31e15d2b1abe88e9', '1fdb735dcb26c2504e23fb47106924222acb03cf0570c136001a99ed43d75341'],
        ],
        'style/streamable-status' => [
            'names' => ['Streamable Status'],
            'descriptions' => ['179be160b8cd97e778751f280fb86e8e745bafc62004f4959219aae5eae7b459'],
            'configs' => ['334720e26b763b7fd86ff77d6a96a54e61c5d591cf8f3e1c4eb2acab7fb20e0d'],
        ],
        'style/subtitle-format-colors' => [
            'names' => ['Subtitle Format Colors'],
            'descriptions' => ['9f34329336f8f9419b51c6e1ae23f1dbff410471b902650274a5b4d078b351f3'],
            'configs' => ['4e22164d1d3e238754559eefa59cf5d25d464cbe911a773b4239d8510431534f', 'eed30aac787eaa7f8cd6d8e8af19e6dcdf8f68185aa0dd6607e83b127263155a'],
        ],
        'style/tabularr-default' => [
            'names' => ['Tabularr Default'],
            'descriptions' => ['0323692c50d14666f0fabb3ab6f60cc8ccc44a5e13a7f931488557e627cf9a27'],
            'configs' => ['2bad38b016257d11327484bab530883197f0dd64428323fa308a068dc3c56bf0', '2e016f1cb4948ab66e6b68b82fa19982f21fe1908d050ee7d2cf421f20020578', '2edc09f292c88b613fe3d8adcc145b18c4efd931e7d0212b9214d8fddb3c1cc5', '33b64dbca9cb1fe2a87b413fbcc42922c55ea51c6335e50d333674a73f721620', '4376a245a46fe8266f32b5c90853dd8f771db1301594a9c21d3a56c66ba8598d', '56f3ed2c209042f8a90861a3e6384e3951ef95bae4e3dde6e23bb13fd6723545'],
        ],
        'style/tag-pills' => [
            'names' => ['Tag Pills'],
            'descriptions' => ['ce093c3b1759952e577497f6ef91a61b689037ee80dc21591876eb9362aa0352'],
            'configs' => ['0b056e5640c271214f5192aabfcf92db80bb014d8dbf50bc0e335d9c9f00f557', 'c131cf6a827cd25fddc2553ebcbaec9c60a421eb5fb546f90bff12277eac43ca'],
        ],
        'style/title-size-bars' => [
            'names' => ['Title Size Bars'],
            'descriptions' => ['908cd2114ddef0177015ad0376de50f981925783a681c4e6b69b46f53555d037'],
            'configs' => ['eaac6ccc3a26e2aa5c76dd0b81bdb2b7d759e96331b7e6b3fdb6f6a0a284a210', 'f2fca7741c6029d715b90e9d35974fc4277e812345b48776cc1f744172994913'],
        ],
        'style/track-flag-dots' => [
            'names' => ['Track Flag Dots'],
            'descriptions' => ['20c45daf661b57ef3a3065cb315aa58723b7a1f2352cf88199e2369bf436f9ef'],
            'configs' => ['27af54460bae88127b4185d4dc2d58af44320cb70e47f5bc6a637eb24d167245', '5dd86b270d1467dfd7c6edd78e09419bcaa2f09b661b5a76d7ecad6df7b56df9'],
        ],
        'style/track-flag-marks' => [
            'names' => ['Track Flag Marks'],
            'descriptions' => ['82b19a18fd97534cd703ee85d491f158fd284cf3493631e1afb69fdde81ce64b', 'e39b6a0031a1cc4047a88a02e61a5b0edf5e4f262ee4cdecebe2d805bc05c100'],
            'configs' => ['2a062478ed10e0a58430255b26d6bea8ad48af95ece224354d95e412ad291421', 'ab0c830aa54e241e92b6afd61fd8398edb13ab27e13a5eef52f9f55626c7f17b', 'bcb3df33f325629c09bebb12e82fd2793a7f52d430a42f0a827ff0ec3e1f6716', 'd0e10f81a8da4ce54f3eb9190ac44ef4076397dfaf06d5b60fe4abe9bf456142'],
        ],
        'style/video-codec-colors' => [
            'names' => ['Video Codec Colors'],
            'descriptions' => ['50d7ff5324615d012d8c90ef0ee02eee89dd917d227eda593d093d805ce36956'],
            'configs' => ['74d1eba81cd3b6cc26815ff2b0b877b505ea9683ead154467815a265eaeacaa1', 'b0872967a11ced1e9bf4b6a4c4ae6b3186e1bd1f94f7bda038812dbcb7a30c81'],
        ],
        'style/video-quality' => [
            'names' => ['Video Quality'],
            'descriptions' => ['2c06d6368d719b366364e5c422d043d56481d3cceea91f6a0f936cecd83daabc'],
            'configs' => ['49a72811be7dbd36da0fe74f68a3e5a9f58b574f506346573b14e617eb83ba28', '728a185bd34ed6e6b599bfa6e285a123586fd1b62cdefbcd22dcdc07d43b5080', 'bf13d790c8d2a6ca3b3db5329b2f9f34ec9993ab4023a16fd6204ed53d3ff6ac', 'c931e8bfb22fad6a8e5fe1c0b32bfa57563301e7ac618b57227397a997fbf94c'],
        ],
        'style/yes-and-no-dots' => [
            'names' => ['Yes and No Dots'],
            'descriptions' => ['90b3fa935e0fb3475549e11e42599fba20959b67d8ef5e7cd9e8ba692f07c327', 'e6f7464228cb5a5a39acb46ed2723095059f354bf7685d3b4e87e9ae8c6170f5'],
            'configs' => ['41e47e2b51aeb90208b1fdf1442e7d02268eb47c29d136c6cf18cbf0c13088fe', '6f39432fe7ab44c101c709be04d73bc5d5f94d072f8a595bbf249ea78327d0b3', '997f32c4ffc9a005e1a9b111a8c11285c887cbc436334e9a2a02770db1b7b472', '9bfacbe755bf974abdb34c3118c44273f85b762e0490d585956affe3c4059a56'],
        ],
        'style/yes-and-no-marks' => [
            'names' => ['Yes and No Marks'],
            'descriptions' => ['b2e50feccad664f6efe620f9d10bc7dfe7d7977187a14e73292f200227a1b6f4', 'bc7fbc335e3867244d86a9f12d49422897f7546720e8b2dad25621086ecc5924'],
            'configs' => ['06ce3a581a79188398467482747be5e7a5aad5dc6c15ee3dad736ccaa65a8eb2', '42ffe6f3376e532b2117b7191733957146d5afa5ca14abf8dba9cef0f3ad2d48', '70434c8c47cc3e3c8be404ff95012c60d6a9d9a8094241dae7f2b31f6391bf3a', 'e2e4ed31807cdd685321d58ed5897e8696a0158576d4384754b79b4de5f881ef'],
        ],
    ];


    /**
     * By template, as its kind and its ID: the fingerprint of the copy that saving the template as this
     * version ships it makes, as {@see fingerprint()} computes it of the saved config, description, and
     * name, and the fingerprint of the template file itself, as
     * {@see \App\MediaTable\Presets\TemplateRecord::fingerprintOf()} computes it of the file's config,
     * description, and name.
     *
     * A save fills in what the file leaves out, such as each filter rule's ID and switch, so the two differ
     * for most templates. A copy that holds this version's form records the second, which
     * {@see \App\Web\Services\TemplateCopyFollow} compares with the file, so it stays as it is until a
     * later version changes the file.
     *
     * @var array<string, array{saved: string, template: string}>
     */
    private const array PRESENT = [
        'column/audio-review' => ['saved' => '5be0e555a3ca1988f2f7cb939dee68b9166827bc8944667f0f5598a980afb0f4', 'template' => '5be0e555a3ca1988f2f7cb939dee68b9166827bc8944667f0f5598a980afb0f4'],
        'column/audio-tracks' => ['saved' => '3d0f44e8375b65cd16adb8de30f3450194c3a12ea047bf96aa1ac7505348b1f2', 'template' => '3d0f44e8375b65cd16adb8de30f3450194c3a12ea047bf96aa1ac7505348b1f2'],
        'column/custom-formats-and-score' => ['saved' => '949fa4860da32b7810df3a08c08276e6e2f73aa668995b6ae6b82edccc90520b', 'template' => '949fa4860da32b7810df3a08c08276e6e2f73aa668995b6ae6b82edccc90520b'],
        'column/default-and-forced-tracks' => ['saved' => '943b4d73cf789c4a8cc62305e79a4241320032164de20f15f023d16fbbb7f150', 'template' => '943b4d73cf789c4a8cc62305e79a4241320032164de20f15f023d16fbbb7f150'],
        'column/emby-details' => ['saved' => '24c0d9c271cb34d3d1c2d7e19da86efc2f273ceb3d14f2e21590b58182d6d8ea', 'template' => '24c0d9c271cb34d3d1c2d7e19da86efc2f273ceb3d14f2e21590b58182d6d8ea'],
        'column/encoding-details' => ['saved' => '18685b95192b0ec6b2c7967cf54f1e5f9b55c56c49387a534b1f62a903233b58', 'template' => '18685b95192b0ec6b2c7967cf54f1e5f9b55c56c49387a534b1f62a903233b58'],
        'column/episode-anomalies' => ['saved' => 'a520e59b36e2162bba98bbfd435152f9a3403b49711dd806be5f6e4f410d349b', 'template' => 'a520e59b36e2162bba98bbfd435152f9a3403b49711dd806be5f6e4f410d349b'],
        'column/external-ids' => ['saved' => '55235ba8f3d0c7390e300eb7762ad1d39dc91353b405b8a065d0f0a72c9c171c', 'template' => '55235ba8f3d0c7390e300eb7762ad1d39dc91353b405b8a065d0f0a72c9c171c'],
        'column/file-basics' => ['saved' => '2a3850e8da07c67eeced085be201a8fbf2a4dcafc4075cc463781d7e3509c135', 'template' => '2a3850e8da07c67eeced085be201a8fbf2a4dcafc4075cc463781d7e3509c135'],
        'column/file-timestamps' => ['saved' => 'b6ccbf586661fceedc723a8b7edae7e5310e9f52671d02a0ff1cc5e89b6d50b5', 'template' => 'b6ccbf586661fceedc723a8b7edae7e5310e9f52671d02a0ff1cc5e89b6d50b5'],
        'column/folder-review' => ['saved' => '802b60dae5cd1bd2d5d937b3fc69383731a15bfd1c1f635932a167ffa803d6c8', 'template' => '802b60dae5cd1bd2d5d937b3fc69383731a15bfd1c1f635932a167ffa803d6c8'],
        'column/hdr-and-color' => ['saved' => '4780acb162d4ead7f0a6fcae1932c31062b8f85796748d9aaf2a8628e5b6f34c', 'template' => '4780acb162d4ead7f0a6fcae1932c31062b8f85796748d9aaf2a8628e5b6f34c'],
        'column/jellyfin-details' => ['saved' => 'd91e785416903420069450bbbf900d32e8dcb40710f7de705f002511a3550e62', 'template' => 'd91e785416903420069450bbbf900d32e8dcb40710f7de705f002511a3550e62'],
        'column/languages-overview' => ['saved' => 'ba02b1a900353da97e6d12987820a727d102520862927017812ce22dfba2a43d', 'template' => 'ba02b1a900353da97e6d12987820a727d102520862927017812ce22dfba2a43d'],
        'column/library-links' => ['saved' => '5c757cc8aa3a403f7301a722b008dce7d4374d4bf2e067e4b2f7fe05d110ded2', 'template' => '5c757cc8aa3a403f7301a722b008dce7d4374d4bf2e067e4b2f7fe05d110ded2'],
        'column/media-tracks' => ['saved' => 'e658f1cd78ef6b584184077be4362d1fb2f72ebd12849ae812f10786ad5d591e', 'template' => 'e658f1cd78ef6b584184077be4362d1fb2f72ebd12849ae812f10786ad5d591e'],
        'column/metadata-compare' => ['saved' => '8960fc9b20de138efaa258e7223294d8e7f80e535a74f3e07a911d9960e11e20', 'template' => '8960fc9b20de138efaa258e7223294d8e7f80e535a74f3e07a911d9960e11e20'],
        'column/movie-browser' => ['saved' => 'b4279c6b26e48d221ee0e36f9a4b903bc583be66c9a01bb945127facd7cf411c', 'template' => 'b4279c6b26e48d221ee0e36f9a4b903bc583be66c9a01bb945127facd7cf411c'],
        'column/music-browser' => ['saved' => '25beaa1ab27e245bc4dfdbde11fa9cc4bffd25125247dd09490a231f8fcffde2', 'template' => '25beaa1ab27e245bc4dfdbde11fa9cc4bffd25125247dd09490a231f8fcffde2'],
        'column/people-and-ratings' => ['saved' => 'a550b74babb922612bfe55220dc795f27ea95fe1542875268dacb646af9728eb', 'template' => 'a550b74babb922612bfe55220dc795f27ea95fe1542875268dacb646af9728eb'],
        'column/playback-summary' => ['saved' => 'b551ed0906c93312f6a8713b8ca80c439a7989e14905088a0fab14a50cdf2203', 'template' => 'b551ed0906c93312f6a8713b8ca80c439a7989e14905088a0fab14a50cdf2203'],
        'column/plex-collections-and-labels' => ['saved' => 'f7aa6ebb6f9dcb1e4ed15405623fc1b4d70e1ea03fbe3de38adff1577fe5a11a', 'template' => 'f7aa6ebb6f9dcb1e4ed15405623fc1b4d70e1ea03fbe3de38adff1577fe5a11a'],
        'column/plex-details' => ['saved' => '1be8203d4deb731af6a93cba48993c089c811c26174ae9327b47867d9adc171d', 'template' => '1be8203d4deb731af6a93cba48993c089c811c26174ae9327b47867d9adc171d'],
        'column/plex-metadata-provider' => ['saved' => '7759a1aa846f17dcdf675ff9702d0c597f2249d10d7445d1d2164d0978c19875', 'template' => '7759a1aa846f17dcdf675ff9702d0c597f2249d10d7445d1d2164d0978c19875'],
        'column/quality-review' => ['saved' => 'c6397f212796e88598cbe88d52e27695d6c9eaa6bffd1461f20fc15a43b2a1a0', 'template' => 'c6397f212796e88598cbe88d52e27695d6c9eaa6bffd1461f20fc15a43b2a1a0'],
        'column/release-dates-compare' => ['saved' => '95f7a3103e0cc8bb90f164202cc32652fd09c53efac29a26d883aa4139cfc5c4', 'template' => '95f7a3103e0cc8bb90f164202cc32652fd09c53efac29a26d883aa4139cfc5c4'],
        'column/release-details' => ['saved' => '49a592011db4c8b1fe6d84eeb8782be023ed087b1a8d5ac82caf5a5cfcb6d4b6', 'template' => '49a592011db4c8b1fe6d84eeb8782be023ed087b1a8d5ac82caf5a5cfcb6d4b6'],
        'column/season-consistency' => ['saved' => '28ad5a207fa95c2b41ca44449bb000e5346b3fb68ea478f5b736f83664f3ff22', 'template' => '28ad5a207fa95c2b41ca44449bb000e5346b3fb68ea478f5b736f83664f3ff22'],
        'column/series-completion' => ['saved' => '7dd983a52c39d88b955abb7c0ab001c925f6ad844b960fe4b9dd07082cc48ca2', 'template' => '7dd983a52c39d88b955abb7c0ab001c925f6ad844b960fe4b9dd07082cc48ca2'],
        'column/storage-review' => ['saved' => '4a1d5f12ce9f930d0607f2c50201ba89e5210486245fae82b423f9e93866c48a', 'template' => '4a1d5f12ce9f930d0607f2c50201ba89e5210486245fae82b423f9e93866c48a'],
        'column/subtitle-review' => ['saved' => '8488f4522de5051ee303290d4a2f3dc6f981f993d9d13c6e552757c1151be8bf', 'template' => '8488f4522de5051ee303290d4a2f3dc6f981f993d9d13c6e552757c1151be8bf'],
        'column/subtitle-tracks' => ['saved' => '10c3aaf2b641f54a0444439b0f2699b4e82efd63921b9c2955a68c6c6c706e63', 'template' => '10c3aaf2b641f54a0444439b0f2699b4e82efd63921b9c2955a68c6c6c706e63'],
        'column/track-inventory' => ['saved' => '5e8511a4ed06062045f474af091a61a26fbc9e8484e9095187266ee73ebf8869', 'template' => '5e8511a4ed06062045f474af091a61a26fbc9e8484e9095187266ee73ebf8869'],
        'column/track-titles' => ['saved' => '364cfa860dfb44ec79d5a0ac9b9157521a77fe2951f05497b6d6443c0b939280', 'template' => '364cfa860dfb44ec79d5a0ac9b9157521a77fe2951f05497b6d6443c0b939280'],
        'column/tv-episode-browser' => ['saved' => '395b98f1b335d27bbbc869f676ed1133ba4dda59b5adc7a9140af5c3be804a48', 'template' => '395b98f1b335d27bbbc869f676ed1133ba4dda59b5adc7a9140af5c3be804a48'],
        'column/video-tracks' => ['saved' => '9022d6ca4cdfdf790cf88e3250f4eaa709d08ae57fb4d0cde951cb4de68fb5d0', 'template' => '9022d6ca4cdfdf790cf88e3250f4eaa709d08ae57fb4d0cde951cb4de68fb5d0'],
        'filter/10-bit-video' => ['saved' => 'fa093beb038ab65e9010fade7067a6203f316b9c2fe0090ee59d230f19b3c0c2', 'template' => 'b94de055d04223b2e0e285f9c4f1353787cc4f34160fef1b33ffb28d8baa6fd2'],
        'filter/1080p-video' => ['saved' => '030f38ae21286e60b9d7245f428a8502f90ba8cc717331fbde9ad86d4dcdf6e9', 'template' => '170803e40e02eb6a737fc30966ba3abee50d4ded67bbb551f4e79e0def9957a1'],
        'filter/12-bit-video' => ['saved' => '1b2965f898c5d654aeb53ed23584c301a6ad65d5f2725ee23fee1ca94d958e93', 'template' => '772bd64d808987233cae2f7de88f5b96173a9ab30cf314b6c5c74d947b29fcff'],
        'filter/3d-releases' => ['saved' => 'e06ba5462ec30e1194442a10cc5b75609a67b8c7fa45505b5b0fc5ed2cc1de1f', 'template' => '89b7ad1ab7255c58020b2912dcca26da0745718caca9cf32b5dfb6ce90bef7db'],
        'filter/4k-episodes' => ['saved' => '315234b6345e3cee18d3d905fdd49d0ac960ef07aa7158bfc672f70451d01726', 'template' => '36acc020c991b2ba2a69d85ead8b712d4ab53261e874c848929eae1596c2412e'],
        'filter/4k-films' => ['saved' => '58fd429f7e499d6bed773c20ff858bc75ba5a08848b3bfb74399c41281a9d5aa', 'template' => '2e1fa410ff399b43a388014ffcc8ff118e3b1cc216a48e227c6c683e7e630c01'],
        'filter/4k-movies' => ['saved' => '8ce6d685053a1bb14555ad98c2836517aff54d43718ecb4d13d13e20400534da', 'template' => '241c5dd0ecae9c81812006e045180875249a747675642cfc978642d142ba5746'],
        'filter/4k-without-hevc-or-av1' => ['saved' => '8394ed383e6a3384a03169ce75079042d18b664a3c810604fe53e487bc85f186', 'template' => '1c8d2c09b0e24d50d328db65ded46e0ed97cb183da40d2c838037675348ab848'],
        'filter/720p-video' => ['saved' => 'e5e6295b81b357bcf30250574baf40a09b6ec2a72842549e8fbd84f717f91368', 'template' => 'e21fa6a3862bdde3c8d69e4486d5b1861e8db792d9dbc3603aa60fec1eaa4819'],
        'filter/8-bit-4k' => ['saved' => '799a72848e44f93ce2e4804a7ab4dc0f590e39fb25b6246f39354cafb41cd2ab', 'template' => 'a60561f87bfbeb99c3913610998f0cae68b543ebc0bd74405faac2a7fe023747'],
        'filter/aac-sbr-audio' => ['saved' => '7f74b2ab0785760ef2d73a3fc0278c988322025be3cfc0a154507c84ebd4a07c', 'template' => 'c4a8c218aadde16dbc8629ca7f55e7c0e1e9545c5fb12fd89f988e62f1e6cb00'],
        'filter/aac-video' => ['saved' => 'cbaa027edcebb1949b649b411606d41b40ae15f36b0e3afdaab3bfbdab408001', 'template' => '7af96f35f138b02b3cb0766162fa687e5ccb92e4a596a6d1f70dc295a73bc18a'],
        'filter/added-this-month' => ['saved' => '3d87c9fbee168d87cbaeecb394351cfff53d57ccd3987636dc66800bcbe89816', 'template' => '4fc88b78fe65fa78d70a43a55298892a9048eaed2072bf2bb2ecb630cee6658a'],
        'filter/albums' => ['saved' => 'e3bea0d4e6b730d8a797b515236fd3aed3f3a93d2bfb7e124f3c2063756d3189', 'template' => 'a0cb39b711cedbef6a6e776a9980c113a993ebf50d186a41cfe3c1ea78079ecd'],
        'filter/albums-not-in-lidarr' => ['saved' => '81d941bd1ec09642567e37c7dbec415bd97938fd47386fd9db63e234f190d316', 'template' => 'c7cda339329bc19c62d8cde59d9e311ad19c105a41b4920fec242e55ed114d9c'],
        'filter/anime-genre' => ['saved' => 'a6fa523a5fff3bbcf5d9a6874736fa7d2262979daf2e5198208ad5222387358a', 'template' => '0059fa8dc8c64d26d57525fa6556d83d33afcfec1f0a7924618ca1f33f86701a'],
        'filter/ass-subtitles' => ['saved' => '3de1fe3264519a8e01988990daee5cd012bcbd3140aa50201ab61a8052216766', 'template' => 'ca605dc427c02dcbeddf6244cd20f1e419c0f23904456eaf8f96f6ef12543152'],
        'filter/atmos-audio' => ['saved' => 'f59f49b6ed30bb4910cb76391fb9251957da88fc09fd5160c895d91b359ea4d3', 'template' => 'd38386fe9714963f604a982658f9d5d47e6d5a48dbbc6b8924875ce8faac146c'],
        'filter/attached-images' => ['saved' => 'c5bdd10280cc8ea73c1d2993e1cefefbce4f032e15462ab416c74eb22e5ac9f6', 'template' => '2b3c5b71dd8c194ba667e0bc77585b14505aba15108088b6969733ac49cba1bc'],
        'filter/audio-files' => ['saved' => '4e90b7ec6633d30d8722183ad80bb102b24913864df5ac6ea48f3c3825a1abce', 'template' => '4eb6d5334e9ff16d24e6e258a70ce465fc2061d562f1b45e5b825a3574bc51fc'],
        'filter/av1-video' => ['saved' => 'ff16b4dd32bafc9f86421026dff25033e195c8fcf7ca807d63504f3725444bc8', 'template' => '4c1e99f3dfa30c9a3a9e4c25d6826abe266bb4bdd4343496b8f05af9e16fe998'],
        'filter/avc-video' => ['saved' => '9894460c370fb6f8ec4a8e48edf4731d9a1d46bc58a2b95800e00b3e46893a87', 'template' => '031737a1e48d100ba21696ce66379c05e86d49e4a419246077718ffa737311a1'],
        'filter/below-title-average-size' => ['saved' => 'bc2b646f2c31055707c7cc34efcec15b938f06b908f75cf047e8947aa84529b6', 'template' => '15a53520e9d0f790d70c56d56d44060975440905442461eeeabf5f2e1873992f'],
        'filter/bluray-releases' => ['saved' => '1b213588ff4a427a9654d6b41a281f8bb80c1f2307c13f8976e4a5a37f7ec5ee', 'template' => 'e07515729fd55205735a8422fcb561937382e2c046c50cfdf058e65accac57a5'],
        'filter/bt2020-video' => ['saved' => 'a5337e8046ea8f6125b0d05572cc2a03c8806a4cea1005850fc65ef38de9e046', 'template' => 'fb801722779f5cd136923a475c7e33ccc3cfb1a5a501629ccf3688ca401353f0'],
        'filter/cabac-at-level-4-1' => ['saved' => '630acf2989692a1c5f1d4f370baa3d7c2d5bf82cc5193515f3f53fff0866a17b', 'template' => '680de86c8ecaedb39d94391359c77a113eb939f4fced92918e407aac3c8da2f6'],
        'filter/changed-this-week' => ['saved' => 'a5a1126b8304065529e1fef2875327e104486415533edd46de79167ec0d9a7bc', 'template' => 'a94879b28c2abc942728ccdd780adf7f6fb90fcce8cd310658ec028ba3708f50'],
        'filter/classic-films' => ['saved' => '08a599354bc2be9aa0d2e5c08061dffad3b5106797294f7b1e27b2e4cce08edd', 'template' => '42b8b651761d03bda1233f7f35048788a12162db7ff97c4edb1d5e77c362927e'],
        'filter/commentary-tracks' => ['saved' => 'd88cda410dc9da81b3929ff3ebcbc235efa00d6d67c04972b711b02fc630697c', 'template' => '513f031e020fd0d52152f703fa96f9470c005b1f4d72b5da9902f56f8a553bd0'],
        'filter/companion-files' => ['saved' => '148f5c3acc5f65c6fe2749afbc179b2a7d878ebb96918599c66ab49843d4fd47', 'template' => 'fc17add99a90bb50c713a2fc40eaf7acef808652238ee828a92d11d9ae9e365b'],
        'filter/continuing-series' => ['saved' => '69531f40a44156ae0106f0373d0a18510845720dae791e75a5e860c6fb1ddc60', 'template' => '9d0ee8a5dfd88be6dd9299ad51ba5853c27d468500adcc20174c525466d7fcaf'],
        'filter/cutoff-not-met' => ['saved' => '1aca9d90b8955af59f29d98d7ce97b317e5f450954dcc666b98a327e12d4529f', 'template' => '3697aebda79dc4fb0f2504a3f95ba93492089dcc27d315e403cdc3039045970c'],
        'filter/default-english-audio' => ['saved' => 'd2f3e047436a5c66abc32077fb636617a19f57a32b63ff620ef75e07a5ef80ec', 'template' => '92d738d7365a74642ee3a6631e0836deb43f4db1fd5cba05c5094a16205768d3'],
        'filter/directors-cut' => ['saved' => 'bc7d79d47aa2526bec963bdfa30d14da164acde85e877e64bf29c0eec08e283f', 'template' => 'a0370d1b212442f2ac124cbdb5f710cf665659035d79dc3693109abeca8b6e74'],
        'filter/disc-menus' => ['saved' => 'c1e401b1dbb76dea5e7f118abe26ed526ac51e9d571d9004e82da857babf1487', 'template' => '6f79feca01c455a07068c5cf91f77810b0ef4e65a8b06d1a29653e9bdce1bdb9'],
        'filter/dolby-vision' => ['saved' => '08b9025a31eaa891cad8a3a181ee3f88a142110e1e5fdff64c7717e3b1e74595', 'template' => 'bfad24236c3bf8947b935cadc27a734dbee37cdeb2672979dda4e27ea38d4780'],
        'filter/dts-hd-audio' => ['saved' => '9b9405bb586be4dbbc316ab11bcd86b91d12ca04bac484666479640eb44c767a', 'template' => '548a6753e68ce6cbf27cedf2a6fb6e4763d4b1b164e01bcbf99289007f61b990'],
        'filter/dts-x-audio' => ['saved' => '1aff8ee57731030ede62d9c56b0e88a9eaea87a4f5d491dd4c7334952ac47a48', 'template' => '93267f2d7877d38e8317bdc009254f1fca6e3d262fb2bccf1ed4b2776a3971d7'],
        'filter/duplicate-files' => ['saved' => 'a475b846161e65c071d8aafa02928ebca81b1b2a92898851b8c62baa28262581', 'template' => '495b3b00d38ecdf2697e67a67589ab214dabf55f1b9b24e1fe6fc050e7c604c1'],
        'filter/dvd-releases' => ['saved' => 'bec1a72d3376c1c1c9fab34a56d0c7379524d31110841a4054a6973c0e0648ac', 'template' => 'e36111712183c280a3fde4f3b8b332a98fb294617f222d3edc39a5c863a597fb'],
        'filter/edition-tag' => ['saved' => 'b3c6e4f474eec9641869c593f66e4e6da0cc75256c8c02629f48e2e61cea439c', 'template' => '7cab1685d5aa76fd2e6a76a0bc42588f7b224dffc6f778d1019550814591a1da'],
        'filter/ended-and-incomplete-series' => ['saved' => '2b0e24558275c2ca673e9a032927613d750515d53a7655d0ca176765d1c0a079', 'template' => 'cf9b6b93ca8b2324349d5ec20df884bee9c958c12f654ecf3a9de8a0367376a0'],
        'filter/english-audio-no-subs' => ['saved' => '616f41acc34ad75de6916201797e2476362019f3e84748647c727746194e33ab', 'template' => '012f72824614a1579306e125b6f934f019a90a45d91ce114c6c1d81adead5442'],
        'filter/explicit-tracks' => ['saved' => '6d2b8f58950735632c3ac4c4934a3126117ae4519bc7e384bbfd8e337d9ed830', 'template' => '2a7bf3baf6de6bda12171a5f616dcd0c5f4120aa5953de712cddf657a91f58ef'],
        'filter/extras-and-featurettes' => ['saved' => 'dad598d7a431754f99e63e2e10fea8f8b4a54a8cfe8179a0f9f2b85946d5be7a', 'template' => '90cbbe07b6a00d93bb7c0b66e9d3dc7e4ee72458d94842c259418d2c66fb7f39'],
        'filter/family-ratings' => ['saved' => '312d787e8a8372991e8268cae45179634fffce51384093392ce1cb0ed8d469bd', 'template' => '32e750acce18eb7367ddc369732840a002699deb3aeae9fda0fc752173256e98'],
        'filter/file-extension-mismatch' => ['saved' => '91dea80ff4c419b4ccb00735d7410ac7b56e47b411cf6348b14e8447a703d5df', 'template' => '40c52fee8c59d9eb869e0229d3243011963d4089a1b30ee272fe2d4ba033e10b'],
        'filter/file-size-mismatch' => ['saved' => '93c627408ce00aa72f03fa13cd6a02ad4d4e33f90fad907661cd359c2cf06a4c', 'template' => '7501de72156d568f875270d121fdcbde0d3161b6dd86020b8582cfe5eb9ec03a'],
        'filter/forced-subtitles' => ['saved' => '6b72b64e8e7c98777e59475ac5dc935868a8df0cf1b230b748d4dc47dc62ff4d', 'template' => 'dc1ce3d3c95635ad73005d4988bf2a737e050853e4446605769ebf943e35a156'],
        'filter/foreign-language-films' => ['saved' => '2e492c9fbbf737c85fc947dfc501d65116a9c12dfc83484bda9679a8a75ba84d', 'template' => 'ec7f80fc9b488284b013313386468e3b25178e9c4d573847094c89d4cce45f98'],
        'filter/has-plex-labels' => ['saved' => '2bf5010ffde591371a16409161bc680756da947a980455bdd6d2784bd7e2f18c', 'template' => '9bde88bf7d7b097cb22009966bffb7da79c95fc0687a506d96da3ec2ada95def'],
        'filter/hdr-metadata' => ['saved' => '2e494d69f1290804593ceb29a73bdd7efc634e9ce948c3542274f7e5d8ec4afa', 'template' => '7a9e8246125ff7b45bdff65f6890fe5528a52fdc141c62372d6b22de9f863049'],
        'filter/hdr10-metadata' => ['saved' => '50bb44795bab29c477ce27fdecc2e8e8d24c0a5fb6dc9f10fd390a650b2eac9d', 'template' => '3bd99fc7d76198438c17205bc8edcaf6e5b4edbd91f6c347d5a8ece2a2edb2e4'],
        'filter/hdr10-plus' => ['saved' => 'ea82b13abba7d00897ea02dba6e030c76915b807abb84182d39eb139a0ad6014', 'template' => '0d5f1ec3d82688fe03c51d62cc72e33b4b931eeeed247f0ff17a9012dd3a247a'],
        'filter/hdtv-releases' => ['saved' => '1fe456caaeb1754e87736bb92d21b16c0a2cf89313e35a986baa39ef30b02531', 'template' => '5391996ad575d8fb3e28fa8558164bbd6acedbc545a51dc0ee94ea57c9bc9065'],
        'filter/hevc-video' => ['saved' => '38a38025babc2f041ef2c1393eca8bf27d4112d8361af6a0e555439b94fd5a68', 'template' => 'bd3b76bca0ea5081f2ec765ebe065a074a4b9358fb2f938ec64459db107fbd7d'],
        'filter/high-bitrate' => ['saved' => '9d94956c2acda4e69d6de08121967b1693932816d311588926b7d7295ebbea5d', 'template' => '043b469b5bac3528786f3ce4ce37ad6b1c365c435661b515779b2076d29bab81'],
        'filter/high-bitrate-outliers' => ['saved' => '61fcea934f007edb73457f1e169fdfc9f1ebe9a7c1e43e8d4d40f05c4d58510b', 'template' => '1b749e2f60cb9843c3800705262c796d246b39dc27db305542af50cc26328e97'],
        'filter/high-container-overhead' => ['saved' => '005885e2d3fd4c5ac3c810e808e192299d7a925628cbb2e0e2c6ac5ac7ffce58', 'template' => 'a1def4d5eaa4d6a523126b2870837d1f396924dad207cde10f344a34421d56bd'],
        'filter/high-frame-rate' => ['saved' => '6beef341897e0261cab039a0fd2a233ba549d6e728b6d3f0f151ce633d44cb26', 'template' => '89183a85dc192867b56498ccd9aff3f6a1b94ee3f4de636064979fa1d47d7a6e'],
        'filter/huge-files' => ['saved' => 'a396b0c8bfeb5867966e1e8d5997d3b9efe1882dd376464cbb301d821256e7e7', 'template' => 'e4d67f94a01c340408ec04a7ef6eb7c03758778c611768de91b33cec2a58914c'],
        'filter/image-files' => ['saved' => 'df55f3e20542410b384c1481544669c6add40fa34b983ddd1785205a9330e6fe', 'template' => 'd98614893720bb520dba45431b703d56bceacb7c311b148b04d520da2ef4c5f2'],
        'filter/image-subtitles' => ['saved' => 'c5099f57fd4ca4c4e84222e51e95ecc0eb881c8d24406ba24ba8ae44919ed866', 'template' => 'bade35cc260914e6c24a7dfb2b867eaec054b50f67dda30ce04182214715fff2'],
        'filter/image-subtitles-only' => ['saved' => '6dfc1558ba5e9111275aa554dca56b8571cd78543674e625457f4674ca9457ad', 'template' => 'cc5d62bdc30f91625aac970565898ab1c6e5a15785fd92deea3f2195591eb770'],
        'filter/imax-edition' => ['saved' => '90445eb1a9b59633ede6d92b5bfd2fd1f2b6f08456795e7bf49a248e1ea6659f', 'template' => 'c641e486ed2adf8d3d000cbf2df0532707db1c4c339e824abd8dc84ad501cbb5'],
        'filter/in-a-plex-collection' => ['saved' => '216f94a7b3422342eabc3836cfe08f333d996536f7a33e2974275463d66a937f', 'template' => '59bae9b2b0581dad13dc1264d8febbf17c24505fe279a91b9e2d525f55c96846'],
        'filter/incomplete-seasons' => ['saved' => '949b01045c9583f9b4118b548058d28155786a193ed387d5a67914a5caf39d06', 'template' => '4afd792cae9224ddbdf67b303bd8798edd83243385598bf7830d21ea53bfc73b'],
        'filter/incomplete-series' => ['saved' => 'ae5d8b8574c767969fbcfe01e7deeb267022c74a60037f6e5347c3a716b1afeb', 'template' => '35cd31a72a498d6c5ef7b9e9e2c1507c99b918e95f5e4231ddd2015675ad0f64'],
        'filter/interlaced-video' => ['saved' => '7d65c1fd348bab6626b1ca7b0be2fa665f2097b23ea4b94a96a98e299eea574f', 'template' => '5e62d6d17dacbdb95b16d5360ba640c5053df343df85b2d90dbf58c64baba5a0'],
        'filter/large-audio-tracks' => ['saved' => '1fef4a20491b46148f1cf35d8fe59f70665351f95ef583a03391731d4930e7d0', 'template' => '183567c8c48ffc873925782910f052c32861862293052b488eab5a5535db093d'],
        'filter/long-films' => ['saved' => '0fba387f02cabc05e68e4fa248f433a2e45a3eba2876fddf5ddda4e3d79415a1', 'template' => 'cf623d2848d378d2694cf21a7d30613d4b2e64e991fa4bc38b9f13e0b739970e'],
        'filter/longer-than-title' => ['saved' => '16281772c181fa1b06ccf02358aef1ab04ec59f1da0fce3b60af6fb2523ab18c', 'template' => '794a13e538661950eb53e14ef8be957fff577b4aface156206074202aa37f97e'],
        'filter/loose-titles' => ['saved' => '1074314f1c708c0a7ef1ffd133de093632c909741940cc704637090ace2b61ba', 'template' => 'd43547a0b12768494cdb4a72cd23fb022bf90272fce39160e41baff0784b59de'],
        'filter/lossless-audio' => ['saved' => 'b5af85dfd4e8a0a4d5c08c6824026c95d40c6f71199c51866852f80d332ef070', 'template' => 'eb9a311689814f8c7b685824cf723b6078fca7e5bf6e0b184e35dc7c82d24d53'],
        'filter/lossy-audio-on-remux' => ['saved' => '1a1ae45436eb492edc1da7445aa861dac744b64a9e37ab7537976b7ddfcf5220', 'template' => '271500811b048c46ae0c50a258143ec2a45a6a20483f2fe77457f146b8e09748'],
        'filter/low-bitrate-1080p' => ['saved' => '85691faafa278c9c5357106e8d83fa389affe8f8370490e99748606941693e75', 'template' => 'ab0875e61b1eaab14708ef223146d37b691984610a1223b689988ebf00c07467'],
        'filter/low-rated' => ['saved' => '4ca56d57848a74d33f02b398cccc6037bd20aaa28165c52e04655f5a56e2782a', 'template' => '8d9d72b2c07221e9f60a733b32bd9588175733cc91d47e18858134e057f8be1a'],
        'filter/low-video-bitrate' => ['saved' => '4cdf7a6ec92e27e0e123a4392864bdf844bcf6036529624a6faf13db8bbd4498', 'template' => '309bb5be5457c06fe8555486f3d80b4fcff31d4542657f1974216252f0cb69ab'],
        'filter/many-audio-tracks' => ['saved' => '8f194fb1452587693358ad01016cf1c38a94904a652fabc647f2ccb12065cad1', 'template' => 'da3382c43155876df42df0dd982b500af116f9a35ea4ee046eaae0105024831e'],
        'filter/media-server-another-work' => ['saved' => '25faf3645e0d227a754510c7b8dbcf720fde02858f49cf2919e97070d47bac84', 'template' => 'aba514f5b670837631d2a806eaf6870aa29c51873a8caf34effd884b02ad97ca'],
        'filter/missing-cover-art' => ['saved' => '899c39c5a42e4f188410903018b02b66eba33a2b0ac47ab54dc123d0f4c0b3d0', 'template' => '4a0e2b189950781bbba8522c11b3262e6d9900ff28280ad043c917a152758b7e'],
        'filter/missing-forced-subtitles' => ['saved' => 'abe5cbac78885b90ee95b24805a3074e31e89223e4f0217c64d51cadb2cd97bd', 'template' => '973606d8e9b0ce1d3415b89241bd524cb445ec6f29730eedc323881480135a78'],
        'filter/missing-from-plex' => ['saved' => 'd6b1911b19ec7474d5bbf579fb8e15cd58decbcb95494611c7fb49e0a90ba004', 'template' => 'bc0732ca90d5e8aa6aaa5811fd8b6f806304eb437265628d42d09504a7bf0844'],
        'filter/missing-imdb-id' => ['saved' => '15ad06bc0294c288df3a6b98e31cdf7e9e9640827d4354a367a297308f8ff0ff', 'template' => '7eaa8b3323b74eed84a5e45cf451cc19b081a4150f7391dbcac01a69fc75b151'],
        'filter/missing-mediainfo' => ['saved' => '8cbdb1714ff08cd1797fc4ac1ff5a188d907534ba810ed0f4d65dc034ab1e080', 'template' => '5ad44ec5261bc9f883225b8f092410215978814ce6dea6fd5f0a98a71635c613'],
        'filter/missing-musicbrainz-id' => ['saved' => '41e9d005b27e7a85830e045c7f14510184a2679cfe37e09eeafa517c400b4592', 'template' => '6e9f6751bd7cc223c11a6a73dcac89b3c3457c580792dc796efe7e2ae1a3f2e5'],
        'filter/missing-plex-thumbnails' => ['saved' => 'ceb4180183735a97a71aa9fcfd4cd708c12e86b7adf2236e1bc22983f771e7e9', 'template' => '2c4504c4b32da0fc30de204eb0ebb6fe887ae9e66f61f6ba36fbcb8921a3d326'],
        'filter/missing-tmdb-id' => ['saved' => 'bbed5d48c536f65e8b1a113d4c24f929f78bab10683bf31cb8c9f1f00623b531', 'template' => '0d662953c7ca2eff4a16d93bbd9c7978b0a12bc0dc74cdc497e0c6d3fe7b640f'],
        'filter/mixed-season-audio' => ['saved' => '0e4a87c6b35785b3a02e2fbe58ddf3c2b17d806a191694a474ac64e6510d84bc', 'template' => '76f9577352068019f3d0d8341b452efafe295699fba89c072794a9f3072fb469'],
        'filter/mixed-season-quality' => ['saved' => 'e4bc721af465bbcfff3c5c01b9e2318f4bd06f09a1413c4f1947e13612254609', 'template' => '153c4001dead96ceafc66b96abbdce7da941a9b3bc57367d8a0bded1e220c579'],
        'filter/mkv-files' => ['saved' => '1f7c62a44a4b651969341bbef19c8a6dd6e702d81106ce38e51bdd73bfdd3e1a', 'template' => '7f20817eae41b6444c01110042ad8d5b5e34ad4c20193db2caf68661ff4d219c'],
        'filter/modified-after-encoding' => ['saved' => 'f423cc69538641c52b02243c3e46461e4fd978c86686b2d2fcb98010b158c08c', 'template' => '85ad5d9438be3e52ad28dee7938fcb687cac18ea37f9984703d1c2377ffce75e'],
        'filter/mono-or-stereo-only-on-4k' => ['saved' => 'a64aec19f47f57b6fe47ce34358a656e82c7b755b71e4a8c3b617f935111bbbd', 'template' => '0b0476d23dae1a393d39b2f9a8ffe020ddeac1c2ac3a051efe633d8bcebf5635'],
        'filter/mono-video' => ['saved' => '3704ef71d33dd74e36b46983de33daa0b63046c5b42860a0f9aa0415726638e6', 'template' => '82e405d40966258e0be0b75efc5f3212d23d5c9edb222fb357b438b236ee378e'],
        'filter/more-audio-than-subtitles' => ['saved' => '09452d2a6b26cb1b89b37ac095e8cad6371933be6d3ceedcdf52926fb45dc9af', 'template' => '070da6ed3bcf470aeb12e8c6cb1803600d8db646390c34d3fca29a45ac3846a2'],
        'filter/movies' => ['saved' => '35163747caf494716d8aa2b031b6b16c3dd966a322b1ed2bd7a9959dc02b3ec2', 'template' => '402003733324e59d565d25798699a0fe0c4ce659b31bf2711350323c7f9fb608'],
        'filter/movies-not-in-radarr' => ['saved' => 'bd2657021c1af35afa32d1d51bfaea70ee027271474c3896296aa08d54989e6b', 'template' => 'ba82be4f1153e473eaf180bd1240a6536532dfcd33647c2b3e79ab75a18d9b34'],
        'filter/mp4-files' => ['saved' => '4105c3c780700002366eb93dd506da21a1f35ddca208ef0686eebf052df49272', 'template' => 'e4aa32543fe7734bd70d35de8e1c82cb4f881a774d02c616d12a93281074e8b6'],
        'filter/multiple-audio-languages' => ['saved' => '27542ea580f07ddbe5f0bdb5d2ac2d235973b5663301fdbeda294351f58d2eb7', 'template' => 'a1d8c5168392644b5480eb2c4777c853155dc895026321ef087d7705d2c75058'],
        'filter/multiple-audio-tracks' => ['saved' => '79d55a8e302c8bf31c7903e736fc0a50fb3968e4a98a5e7cb279f40e4a120e75', 'template' => '037522b0a99200dd5f0cc5b9ce4b1813c13987f702ddb0596c436249ea7503eb'],
        'filter/multiple-episode-files' => ['saved' => '985478b1f45156d69955d921632de7865cd1f3097e038fda7592586336f036b2', 'template' => '4a67909491c11861a2add3afb9ce2d0e081a990c763d8a45b1c62ed56c0c0f79'],
        'filter/multiple-subtitle-languages' => ['saved' => 'f655381b7c2959286648010ae212115b39648ff074e801c64e5fde7cffda54ee', 'template' => '23616e1516db41fd9f773da28420929617417daa8699ab983defde73448ab4f2'],
        'filter/multiple-video-tracks' => ['saved' => '0e743072416a0ba6fb2ddf72a273226cb1928b03b479ca2cca63b727b6f492bf', 'template' => 'eba24f4230148fe2403bc585301975060606a63632325c564da0084f6c2786be'],
        'filter/no-english-audio' => ['saved' => '0a757b87eb0cbda5208030bc26cb115807112bbd4e99fd03d28623e8e1895cfe', 'template' => '1b5a36b537e6db75bad55815cdfae4c3d8c4eada34bb6ca107a621c470fded79'],
        'filter/no-english-audio-or-subtitles' => ['saved' => '13021bd46ab5a24cf970c57d85fcdec084ccb67f8532af6012a2d778b243c9f8', 'template' => 'fd448bbc634b2c3b6a24aeec2493105b41b70eb3505a374c252616da4a468e52'],
        'filter/no-english-subtitles' => ['saved' => 'ddc77053ceb8a2395d2005fa939b0638b7624be60ad8e219ffe0e5e5c35ae7f7', 'template' => 'c0cf359d412a07876527b8cfccd0e2ba47de4b3a78dd89010c7b5ca1018fb441'],
        'filter/no-subtitles' => ['saved' => '729b472bf5f0a7abc95ee4a69ee08b96fb12b89f6e5b235e093a44c5f9890409', 'template' => 'b35191d15e0252211754a93bcf1f8e246818330b2cb41c24b09f97b2c20ab0ff'],
        'filter/not-streamable' => ['saved' => 'fed47457dbc32c7d1f662963517e10d064919115b856bbb8d1089c5167758527', 'template' => '80c01293e738fefb797e70b6d083dbfacff56b17af0f94eb0e22d73ef1bf1920'],
        'filter/older-video-codecs' => ['saved' => '44ca795f635e1b58a04e426b851e1200114b6291ad7fd4f4aa05982650a46f50', 'template' => '0ff14d429334937e5c8a8e18e65228f9cb5ba3e0418e251df5905d432ca65cf8'],
        'filter/open-gop-encodes' => ['saved' => '24a7d683a8085e2c8b4a7c25486b6a4ab60326614789d8b0529cc89fc7fff99d', 'template' => '6fdaf60e6cb68ad56561a22cb16b5423b54cd1a8f7076e3cdcf51ca294cd0df2'],
        'filter/oversized-episodes' => ['saved' => '71017f8b9b9a1197c52fbd2208912795f07dd5dadb7ee4a7d435c76424d7bb08', 'template' => 'bb6ed8c4ef9314f69f5a9c4ba3c3a3ea3c03c77ddda4122a95aae048cb383cdc'],
        'filter/plex-credits-markers' => ['saved' => '574cee8ad6bf0d8036e4f29c811cdbaa187303b52b3e1b20cfc6583c107e8e06', 'template' => '227660796630aaf465c07275131e389ec4872b6f4060685f29ce8a4d8338df90'],
        'filter/plex-file-inaccessible' => ['saved' => '8a4286ed3c54cd4b9712812dd118500197c6b76a13889cc0b55ecda833d5ceb0', 'template' => 'b93e3dba34f81f315e4fcd538c4ba32a5029e9db12eade140f81d833e618e7b5'],
        'filter/plex-file-missing' => ['saved' => '6971867098342831c82468250b6fd56873f614c55bd4243a7708b0b006543483', 'template' => '28f3d812fd348fadecc19e1492da5b4c74a770e9cb7e5deb88a675bec3a33255'],
        'filter/plex-intro-markers' => ['saved' => 'f9835f6a4c4b4d73b2e967db3b96fb16f489522ee85b75ffb971ee2a148ddd32', 'template' => '2f2dc288c1f3a4fd1b874c57d326d3bcb6362b9b1c55749c07d8d0bd158ee575'],
        'filter/plex-title-mismatch' => ['saved' => 'cd63c28e770733f6aea5012f2e15a299e51e6d1c5fe6b8219ebb3437813c4284', 'template' => 'd44a3b7644dbc7571a3a51c95c8914eab88f6cdf5accecc0830d9cc06850a809'],
        'filter/plex-trailers' => ['saved' => '92ee4ac2974e284c4065b5473b4b2ca12749280ed83763af23d73eca0ac898f6', 'template' => 'ab94f3e0b56d567a883c224a42e3f18580e05d1004f2e5bd79227672d1af8dfd'],
        'filter/plex-year-mismatch' => ['saved' => 'b270fb284c8827cbe9f58f848b8e1258964ac6f4f64bd17c4d852fde61c74229', 'template' => 'f653ea8d138f50f78e95e219832b891815cf784bac6a7464f81fe37b125520b3'],
        'filter/pq-transfer' => ['saved' => 'eee6ded65c0db469ccdef6e87e511073fdc6a86064ecca418d3fb261a1373137', 'template' => 'f9f4ffce39d53ca61e5f028f1795ce7650f904b334fa55b09adb445a6bad0e1d'],
        'filter/proper-releases' => ['saved' => '556aae5f1340d26a0ad62bcc25e0329b838b7fb8a6cf70a6efb654e49043647e', 'template' => '14524e3e7558c61798b50d46f75f805d449d81eca201ff408d35a457493078e9'],
        'filter/recent-movies' => ['saved' => '697f9d7970a8daf7f3f59900f360a390947f29a13f4b34b9cfcfe9c1bfbdd2a5', 'template' => 'b44c6b5e6ec3ca81303225f10cbf2935f5a8a8f1c4e86161b4a59a5771d30e1d'],
        'filter/release-group' => ['saved' => '088bca861bf4d63d25bb1f9aeec063a693d761fe7295a8685dfbc7b0fa3ef0f6', 'template' => 'ccd0fbf01f6ef5be1468440e187eb4f6e985ff67c7c293b19882e897c03cae10'],
        'filter/release-group-mismatch' => ['saved' => 'f7a85272785549462e8702094c86cf1191a813fe21032eeda25c83a71331bf3a', 'template' => 'f6eae4ff7c60fb13cee390c3b7ac635713bd35321bf63b2c9e651568392233a7'],
        'filter/release-resolution-mismatch' => ['saved' => '600c96a136252e0bc29f5330b9e42864f5b6a0e01b42bd8e30be2fe9146778f6', 'template' => '35c6fff70594c86fc178abea72c0a537ca7b94a8e12dc506bd613a7074025abc'],
        'filter/remux-releases' => ['saved' => '05e781924c6f9bef004d6ff27fadd03f692b7a29da7c16a693b889ed6d4f1c2a', 'template' => 'b85e3c16dcf2c4822067a19bd12fef42482c3db6c252e8a90faf87dfdd5d4325'],
        'filter/repack-releases' => ['saved' => '14b3d68bc3cd566bb654ef5b527084ffb4f2f5bfad9248d750d92e5b34665700', 'template' => 'dd71c0f520cdefd7277ad0a0a5406a7aedf0d22230e48bf9ac658db7708b1020'],
        'filter/sample-filenames' => ['saved' => '6ccf8387af8a4357438f2330d329a17f696af6aa2ef3a782609d5143ff9b4ddc', 'template' => '809a6d2497700cc0ba1e3aa2bc373743454ad9a8e6931203c6ecb9e660c656c9'],
        'filter/sd-video' => ['saved' => '38b7c7cd5d6612ebf194975eaea9b7f13c60568ae81c8394d3ccc425116cc602', 'template' => '6f34b644184d0193b1f785267847dee68a2df47e95b203fabe1d67925de654d9'],
        'filter/sdh-subtitles' => ['saved' => 'f3badb42ee6b0e77aeda6d40895dd56131f71103e544bb063939a20596a3243d', 'template' => '1eaafde44d8f6b559f6f5dea8ec3c7134ab6553c4987d1e7b41e5207d62b573c'],
        'filter/series' => ['saved' => 'e9c3ff13e386fa88ce6115cbc9d1f910cb7424f6c9cddca07d6d82891a7abd4f', 'template' => '66fdbe850f737aa67d9d0810dc82891595b403542fd91ce6a870c4ec0405080c'],
        'filter/series-not-in-sonarr' => ['saved' => 'c917b0cf2a609772fecdc39bb0a24a9b63ab7da962fd1f37e48f5350a2ec1a29', 'template' => '461b09412f2e4a67ce97065d0d83e55c765d2ec724bfbd8237e48ed33d858100'],
        'filter/several-item-files' => ['saved' => '143c50a0c9877a45443d1a7aac8d3050ea81682d520efd767d2d200baf21bc17', 'template' => 'fc4ab52b26a23971a2e05b634886f5a66248157b0a119fedf7bcaddd501f6efc'],
        'filter/short-films' => ['saved' => 'e95e15b05627428c658bfa350a608638cec33e7a9ebdea8e44a85ac58d2620df', 'template' => 'd7ab2e8dd7f4a31391950a081a50ad70b7663fb942fd3540bbeba83b731fdb9a'],
        'filter/shorter-than-title' => ['saved' => '209959b523002b8702fe97564cfc4a2fe6437a3f200a5db8ec6f96292931aeab', 'template' => '21eae65190ef6d77a19a9584b25430a039c7c36b8fa627f0ae818b2631563fa0'],
        'filter/sidecar-subtitles' => ['saved' => '215817c79ebfcc876e49e134d248e5537774287020358b8c12dd0053824a31cf', 'template' => 'b525b9919a3b4afdcb36f58b31d161601c7837b9ac624f2b5a58fc4163ad3880'],
        'filter/silent-video' => ['saved' => 'c76dcd0098d40907ce81e23bc97c7b11b098b284079b555b4d79d76e2019e21d', 'template' => 'a02eae03d7d3478ad14c02609183b881c8cdc2edff2ab5c4b1ce40b49fd3cb75'],
        'filter/srt-subtitles' => ['saved' => '4253b7517b8231ca2fc893b4c8405b81ef3c29bebc35cf874775db2ca3c331eb', 'template' => '1b42f51b532d0a1d2f32d119e57c71b70746fe928929e70560abc7b405867c65'],
        'filter/stereo-video' => ['saved' => '2d50cf626c81349fb1e223e3025d0671fed7e06d6af7ac44a995ec170f9fb408', 'template' => '23422bd0dc323675580174f0daf1e5395a7bb7ab95fc399da39f5d047e1754bb'],
        'filter/streaming-service' => ['saved' => '37098fc81a34fd761f45d85c5618405de5f9805a5e08328a82253bd8f6ce3946', 'template' => 'b373f2090f57799d3e2e1c9571cd6b5563bf7ea274a91fa6619e3c3ded58f9d6'],
        'filter/strong-imdb-scores' => ['saved' => '9e17ed36d37c9201ab011fca4349b9e0a0ed5f599cc480585e5aadb18a25ce98', 'template' => '3f697c6ed1e3f49bdad5240a07f3d5b5b44b28499c479c717c372042e03793a7'],
        'filter/subtitle-files' => ['saved' => '6b8da308558ea60cee7cf1e10fd6657a36eb594315c49dabb007ee8d7757c211', 'template' => 'b90be9a79f72196d8462155a173af7baf656341b9d595d676a77935e959fd34c'],
        'filter/surround-audio' => ['saved' => '9529e27dcb65501cc57672d2b0e69d72bbf6a2ccc479b2f7e7d13145f87aa38e', 'template' => '9dbdfa595dfe1b594e23200d0a216127a62441c93d50740eb946986e240ed3f5'],
        'filter/text-files' => ['saved' => '7aff5e5a32e9040a0a0e61a1caac6e1af6992c501f82978ea2ec15c4da9d89e8', 'template' => 'd028d4f1d281880678c3a9e420cbbe4d21ed13c974853eaec564b80cc7b42efa'],
        'filter/tmdb-match-review' => ['saved' => '2844e93042ff1ff0730578ba2e5d212e0b30e1fa07f65a8c5a963e730b970f6a', 'template' => '5f5ba2e3ec8ca812650cb9b8c89d96f68a257a2ad850d119f87f24ffa875876f'],
        'filter/tmdb-original-language-mismatch' => ['saved' => '8d751909af427a6cb2a19a8e7b2fc6a75a8ab571be725a76e223018c21d43ee8', 'template' => '9803329918b0231c40c966b5ad8d774d778b7aa7ebd7db7d10ce13cc9c666c75'],
        'filter/tmdb-year-mismatch' => ['saved' => 'c3475bf6eaefa64a00c85b4f34c3f0f53d6dcdfc724b72d05ee5787767943d54', 'template' => '90574407f75d6f5dc1600cdfbab4d36c750182c7eeb5b761c3e28a4ac579f7a1'],
        'filter/truehd-audio' => ['saved' => 'dedf21ce5c2f5fb4e123fe096c3f0da35ccf1dc78fd07b8c87cb1c0beef8b536', 'template' => '4b459d06730daa266f65cd76d0fcf09cf3213707ec6a1e56fe9554404ef30c7d'],
        'filter/truncated-files' => ['saved' => '19ac0fdd550d70d588657e5d6d11f824f21aed7d1d8e1b20d4f8797963c8d673', 'template' => 'cba9a67e8e8e87b9dd81c9e271050f6aaec12b8911c2b9e0b78d80e3b08d5888'],
        'filter/undersized-episodes' => ['saved' => 'f38a2d6dc31223467aee7eba243beca8da648bde66da665209e0d708294ed324', 'template' => '3c9b41c63fcc12b8ead4bac938b25d846784f2b030fda655f52803a1826e373d'],
        'filter/unmonitored-episodes' => ['saved' => '06376c0bfdec130b9cf7a6065d40e83a1aab383eac248c83f1f79af39f4915af', 'template' => '98ea708e6beaf843a51348a348669e4bc4a3d03d6131d630b7b5a0e3e800f7c7'],
        'filter/unmonitored-titles' => ['saved' => '0df75d4c24edfda7a187fd73b909d98f5fb09c57cb86783c7bf8416fd7ee7151', 'template' => '49c86c5b316c0e5af692b4880ef4b8fc276ae6f2b43192b7e6bd57229eef5bc6'],
        'filter/unparsed-files' => ['saved' => 'ca56c3c28d0d72cf2642082df87fc8b949c6bcc64583fc56574babb77848250b', 'template' => '528e1158baf7a6244ad545626250fdcb7bc327758d75c50ea169362055820ff7'],
        'filter/untagged-audio-language' => ['saved' => '73733cb382f07fd24fb09a08c8697efd6385bb49842b96c2dbbf9fac6de91d05', 'template' => '80152774e250ec9ec8f1fdc7e0df855274fbcdee38bfb9f66eafd50f1bd04e93'],
        'filter/untagged-subtitles' => ['saved' => '310d582aeae887fe8b90db94738cd855e3eb91acc5c4ce7a26a458855053f00f', 'template' => '2b6682ff3e535de13c4cbd85436723ed1d307d9083fcf7d190b918c463fdac55'],
        'filter/untouched-files' => ['saved' => 'c1c3c22c52949620b244d5a1ad89900ef268979a74e0236fb9eefceefa9637a9', 'template' => 'edd805ca8d44e0f0842b26fe1fd4565a58cb770bea0909bbc5043d67a8ce0ca2'],
        'filter/variable-frame-rate' => ['saved' => '30f395c29e30ae363cf88ea6c28514a1168a9f611ece86bad6aaa70cde6d4fdc', 'template' => 'b38fbaade096dd5d8070330b79d00eee93c86bfedde510e36244faf3b6e667ac'],
        'filter/video-files' => ['saved' => '5169493076f9cc4070f40155fbbe0d329ff36ce2629163ebd123d2e93f43a660', 'template' => 'd030b7331661e3b0d37452b0ec450ea18f53833f0a9f5af03069eb3bb86c9cfb'],
        'filter/volume-size-outliers' => ['saved' => 'fb39ea30db49962ffcddbe627b46ccdca1c507637cf3844c5e0a90a777c5b367', 'template' => '8897665cde952ae2d32767f76e94d63a054494898dd628386803cc6d8e194a2c'],
        'filter/webdl-releases' => ['saved' => '8900c30fd3c6d7a83b4b8bd05471c1650bdc3c86a5c7238fcd11535ec5c6ceab', 'template' => '449f9e4cbb0d8395d2b0a380eda4d63c097c9d5ed85eb2114052b021e94c0888'],
        'filter/webrip-releases' => ['saved' => 'b697a401e31e68ffb87f0e92e8995cbbb4eac6d46b388b92f7f7768c7da8e684', 'template' => 'ed78344094763898e2463359ce9b4a35ebe5ea531b815c9c8fa4038e2a315e2e'],
        'filter/x264-encodes' => ['saved' => '22b5326181747f4506caf9f75dc9f2c3eef5f17b962323144971761970cf847d', 'template' => '6d790e0c121669b6de7901bf9f4ca2e7076c369f64f109c9231c5c00ce411707'],
        'filter/x265-encodes' => ['saved' => 'e7c69c4f8464c6600b6db4c7e565b5f9a0dbc4b1b72418cb5e46f18170acfd4e', 'template' => '9a01041e0bb2c87a15e0ed732bbd305c1ce2cbf14b0af37741ef44af82c16212'],
        'style/4k-highlight' => ['saved' => 'd6740d48aa102744c63b7834a651569f952a6b804647f2d18868035dfa904277', 'template' => '3f17291c8d8c85c9f77a65b8ec583bd67989624d94fa4e06269ad360ddcd227a'],
        'style/audio-and-subtitles' => ['saved' => '9309adc59af30b410237d09eb707feedcaf4dc2c4782e6ccad85db3205d92d05', 'template' => 'd5fdffbf41bc87fb088f09b9a25f42cb43615aa86ada7212eaa3c97401785f38'],
        'style/audio-codec-colors' => ['saved' => '2a364bbf459bccf3da44048544f14c335bebc4f39125fcf5a4cfc02feb110e01', 'template' => '2fe1ffc3ff971a500839077a7c7e009674b6ff20e9e6c2df0a88a0eb40312b9b'],
        'style/audio-count-marks' => ['saved' => 'be5e1b356dce34de9d615faed9741501764bf0f3a0894a26901d56120c462844', 'template' => 'd1ffb10c89eb95854f024d795f02313eae09744ad9cb9734cedc1004d01ae227'],
        'style/bit-depth-colors' => ['saved' => '839e2ecd55e33fb3919066f6c76f4e9afc732615638bea471339011dfee910a7', 'template' => '0d3023c46c692f6203eb859b8cf7019d377268444678d91e8365e6d311beb6e7'],
        'style/bitrate-bars' => ['saved' => '57be3516fe0f02df3518eaf277b5c74c5766ef8c906ec2c062cbd5d621e84614', 'template' => '2932c318d0ddbd7848f50bfc117393ee9704e45b7afb600c00afaccb715fc347'],
        'style/bitrate-colors' => ['saved' => '31a48127f2353a54e49e4221d29a4edfbf20b35aad94ebd0ffbd8e003eda30f9', 'template' => '0ef9437eed456729a2b4b02646b5186f5d9c48eebbbe185541fe8ac1113d2c56'],
        'style/certification-colors' => ['saved' => 'e47408f0f2ed0e4a9107d1a0e08511bb7ce84ab362c38faf8003a6248e860d02', 'template' => '45e42b15804f3e61bf27ecb2266f8d4229a911e3ddfbdacc94150f9c5eb7a4dd'],
        'style/channel-colors' => ['saved' => '0f392aef9937c56906791bc357c8316ceb5cc905ddca0bca8bdfdb3e076d70d4', 'template' => 'ef092df4e89d65ec4c665cb10d7395209b1877f17030a1d64e962995935c181c'],
        'style/collection-health' => ['saved' => '68683905fdfb520f1b44c8fa759184c8542112dc2857dc32d134e655f6f59d16', 'template' => 'bec3f6a04e2315b1286faec21de38ad7b60415aaefedabd88474c1150d54b6a8'],
        'style/completion-colors' => ['saved' => 'a1403c92fe3b0990232e02c46236f638376be149f2f335eddb57757b19a9ff82', 'template' => '19cac4873221b8e4646ba13559621e4c5ef53edd557b5304b3864ab1c2e8a503'],
        'style/completion-meter' => ['saved' => 'a086f54a2aef89475dd7064f6034db71610e853f145b9d0628510a500044a30b', 'template' => '09c7ef8d9aca74ebab068f76fd767d8da75c7443e388f1a7bd6922f1c55af109'],
        'style/container-colors' => ['saved' => '703827e2ab22554debee71910dd7f006f51ac13b5f01d34e17d6dc0dcf847a80', 'template' => 'c3f6ce37d72c6e305398a8f0169f05423b9be40524ebacfba2473608214983ef'],
        'style/country-flags' => ['saved' => 'b37bad37d8cddfd52bc1fcda88bba2deb733e2fd96fd32060d7c2b461f259e67', 'template' => '97b00ffe334ed5bd5564bff790a342ecc38dcf5822a4a24373b1e9f1009babe2'],
        'style/custom-format-score' => ['saved' => 'b0afa7ca7d70fc33f3c13c9d86b0cda1828fa34327d097315f90812261fa7db3', 'template' => 'c17de2109cdbc580e4934b1fed073ccafd3eef26e0e8ddd16cf10b6deda812de'],
        'style/custom-format-score-scale' => ['saved' => 'ad18faa7d34814eeee1cfcc0d698428348e071d256aebfd960f5e38ee70032f8', 'template' => '13f0400481bf3d9b8141afc22ba59d30602682254fbac2634fb9c0882057a8a2'],
        'style/deviation-colors' => ['saved' => '358bdca70b8647938aead85f1bc18d8f339cc56b37e1ab4447dbfdb1a9bfccef', 'template' => '830dbffe9dda320d8a8ecfe3c16ed837645a714110a66c5f21128dd275cb5132'],
        'style/duplicate-marks' => ['saved' => '255c68d450e8bc3acb6c01428052dd0af7ac083dad1c5c953a9e2faaea5b02bd', 'template' => 'b8ead425bed4c4361cceebd078e7688d578c44090709677b732c56f508010012'],
        'style/duration-bars' => ['saved' => '0126633436d1cb2525507956a280b11d3e59ca1eb0e99b269b6a488c9335d183', 'template' => 'fdeef1c39ba8951f462ad403d0e6c9b8007213644b821127adb888131c71419f'],
        'style/duration-colors' => ['saved' => '0b31ddd680369372d5d47e11905fbdb1738afab5bc9d4675a09d3a422af73552', 'template' => '9773e291c64142a8bc44fc19a04b0c622097d544d01a3ccea59531894c0402db'],
        'style/encoder-colors' => ['saved' => '453bf516737b2e1be2d581b91cf0b3428b0460d186d7aefa24e8d337928dc2c9', 'template' => '93b478d0086adaad5516d483f78d623bca606dfd005a7516b9b662eb841673ed'],
        'style/essentials' => ['saved' => 'fb8c833e69962336d2485346ccfbaaff960500174af6f577cf5b91a645334bc3', 'template' => '53eaa4ed1b09103ba1fadfec414c2818b7740e8c61aee208a4c75e47f529e3e3'],
        'style/extension-colors' => ['saved' => 'fc430df47ea31ee49a37526aefc6ca5661bbf5e2581fdcdc2cb7e89ceaf11f2c', 'template' => 'c1938ae92560c144539f102dbb6c9c0de7366f4682052a82cf80aa6d875f3dde'],
        'style/file-size-bars' => ['saved' => '76a68bfe1d61da632dfce2d881763e48cec7c7879868fa23ffc9c642dd60899b', 'template' => 'd2bd7f17a980b181989c43098790354a0955c3607e666a053912dc35545c8dbb'],
        'style/file-size-colors' => ['saved' => 'b7fe8efe1eed14a31dd63bd1fbe6b6ab9cac1396a00660d6ec40a6b8454054c3', 'template' => '0a31a4cb46c3967c1355d71129349aff588e990a1f83350ef13d42d3b134081c'],
        'style/file-type-icons' => ['saved' => '483d1d6b44afc7270da2465f20a05fafea6d2105b2f2b32d907152ebf98c88c8', 'template' => '7f2f89dc5d35900fb67cc5b1319a0eb1b6415f24da97facb44078bf54492f802'],
        'style/frame-rate-colors' => ['saved' => 'f1b9978b8c96bb8c5b96edd2b735231676efdba450bc76ac7137e5da282d2312', 'template' => 'a7fa015bcba9e1580e4ecd40faf7c462ddd4f58ff77cccadd310c4ed5dbc6449'],
        'style/genre-mood-dots' => ['saved' => 'bdca028fb5a49d889a2905330ab2dc1c14c5bc87b747ed5ea5b80eb76983067d', 'template' => '564ff555af4b2986739ad164a023693ba6144daca0c0fec85beb84fe8c43068a'],
        'style/hdr-colors' => ['saved' => 'a65b71b893cce301bf914183086b992e6fd8fea776ad474c5a58e2363daec837', 'template' => '602ec299efbdfc18911c39ffe3c5b26a425c182d992c4c6dcd3e4f042d664ca9'],
        'style/height-colors' => ['saved' => '9c027d20aa1a72e87b4004f11edc4447e7528d2ce51eddd89124246148b905ad', 'template' => 'cb1eb39e003ef12903dc550ceeca84c2eb15c791b886822c484e024919fffbb2'],
        'style/hevc-badge' => ['saved' => '58c514d0684982b1c3a7be0fecb743f6dd04f862385559fbe2b0284221ed0edb', 'template' => '8beaacb2d2a007803d15a9ea77b5ea01e0f8075f8042c11f454b520fcd7c6f94'],
        'style/kind-colors' => ['saved' => 'dfc1b242488cb0d4e42638ea9e320e28487410538524ab0a0650191d27993eb0', 'template' => 'c1fe67b41704fc33a4961923976221b378af8b5a65c973abbfe386bb8bf94ea2'],
        'style/language-flags' => ['saved' => 'e0ed988b3a546775a33b892670d4aba14192ac3e53e8e73105250944dcb2537c', 'template' => 'bbbb23f0fcf933d4909e816ea25381854115acfdf851672ade5a8a614f1649af'],
        'style/lossy-on-remux' => ['saved' => '8b13b5cf49fb3ddf26110772605023982b91b8263e2874f26b31d808472c1c6f', 'template' => 'a2963261fb24bba2cf62870a8335a8fd416b9d5406a181bd7f3c901a01672669'],
        'style/match-score-meter' => ['saved' => '186917c4872e8f9ebea13c7829e6858b3fdb2a28ff8e97419f7ea9a740dd52c2', 'template' => '0dd2fa076b6057ff6000a2002f28b6ed038fddfa75950e0dbc341adf6b654635'],
        'style/missing-ids' => ['saved' => 'c640648c51b73e70f521b77ba353b4bbead79a2cc41eaf3edb6ac837fe268c92', 'template' => '91911129b32a22892e42ab87133cd01790b184f5c68a9249680f0b442b26d596'],
        'style/monitor-colors' => ['saved' => '9aab78ed708acd56437a91d64564b3ac43e27a807281e9bd105f37b5bf41a6b5', 'template' => 'c94454ecd9ccdf9294111ca87c72286415a1c6b10b5b9808330ca05c4336d4a6'],
        'style/nfo-status-pills' => ['saved' => 'f2d1a04945dc48b05ef99a15a80e45d2cfa04db7d101fd543daef84980f2af1c', 'template' => '3988bc76f2148332f4663a9e4dcb9fd17c84432fc559a577d51843a99a4e4c8a'],
        'style/original-language-audio' => ['saved' => '42c4634b94694f55574aa7cf398a832d0558f0edb8c1f6952711d438ae9bca5b', 'template' => '8a161b711f1307d0fc4798413ea90df000032d71d41e8182ccbb0565630c8a52'],
        'style/parse-state-colors' => ['saved' => '13f053c39f7d507d6d60785b853075063e815c64809910dea5c67f7625819a60', 'template' => '08600b03d345d59e063b37a8b21caab4c9598e05f583825c0cfe5d2923c533c7'],
        'style/plex-health-marks' => ['saved' => '0264e56dcf469906151ea72ade807cf49f34b7a42335a58d2a3d10c420d59ce5', 'template' => '0d66637e034f058306c9f09e94fff64e17c5e17310ce9d63310e13f3adae5220'],
        'style/premium-audio-marks' => ['saved' => '7dd226ccdb35eac512a4a6ec8805e2b2714384750e75a1dc61cf42a6c1d1b0d7', 'template' => '7aae9dc1b46923f0a85630e3ca3072a90004a5d838b15922959effe97f6ef092'],
        'style/problem-marks' => ['saved' => '915caf733234e293ed99234bb29fd1d22f29fb394339eb8792abe0276728dc0a', 'template' => '45bf0037ff43052318ac65349e114fd06f943b7d94a1974685c347ee44eccdec'],
        'style/quality-profile-pills' => ['saved' => '4c08f3496e670af1db7e3dfa82bec1d37f52708b43baa055e078d32f5bb6fdf4', 'template' => '34637d12b3bd8342bbd38fc3a1ded875de26d929c67761562cffe549c4cc80cf'],
        'style/rating-colors' => ['saved' => '8d310169a85e895f87e2573c9bf7523206f6739359c6bf37985a2e13dd89ffea', 'template' => '14a31c5570024ab8e7e43c7d113277931b79b4c38ee7f305847decdf0bba2edb'],
        'style/rating-scale' => ['saved' => '51709e5ca920c8fac815e72ec2e6a2558c16121dac1d442bbe1b1f8ed22e6507', 'template' => 'afc6ad94e85f768b9b4c160b9babb42ec3f0c23f8c0ffe7c0281be702a77c001'],
        'style/rating-stars' => ['saved' => 'c3c23eb24bf5f44cf6f3a5a204f4e75f274a0af79ba35c6fb2da2454cae06d62', 'template' => '2760bc728a59aaa95da6cc7f6e68ecf5b9dd38d08bb7a335585c50bcc4b0d12d'],
        'style/recently-added' => ['saved' => 'c659c945d6b05ad202e174e657620f370fcbc09bd1279ee9b9e1014165a42462', 'template' => '7727b9552da45cf6fc1c1b4eba0da00b471281a5ad8ea18b81310473a85aa77e'],
        'style/release-flag-marks' => ['saved' => '31dbdd6f707c035889239bd09bc5fe879286e26ea18dbf6c79df2fa915362664', 'template' => 'ce104643bb332d73f4c10c81b32225fe3ae9dc2b4e0d4a2b3065a93c2fb0d6fa'],
        'style/release-source-colors' => ['saved' => 'a8953cfb36998bfccde06a73f179f5ea30d81c110345d0e616bdfa7b1e725e83', 'template' => '80d3fb1162d1948fde3fb2166da2914a698e7ef7f6e3440f0a69f5186cc4d3ce'],
        'style/release-year-scale' => ['saved' => '1ea8fc6122ff8f6de2b4a02ca45b07ca1c6037002b66145a7ee1ca6d5fb50a87', 'template' => '002ecad2bee935e9bce3b4c98b1e0496738fc1578b12262655c415e711e5cf33'],
        'style/series-status-colors' => ['saved' => '7b8cc4c42b08982cea114668623dc7fe60b307f94b3764101409b7fe1ae1347d', 'template' => '32c4626d66faf0e0e432260d4b52607063e3d33c467bdace2fe603b5b2c5c68f'],
        'style/size-deviation' => ['saved' => '10a7ea3ecddf5990f82bc37a525332860058a8ace3641de89eb8a4e3abdf4a0d', 'template' => 'f4c900799f637d705a4eb12c572dd88c11a9e205d5d7c5bea5164e101868c691'],
        'style/streamable-status' => ['saved' => 'ac9e901a9cf22e5bede96c7b282cc6e28815ac0f1389c4939aaffb0f53c42d0f', 'template' => 'ac9e901a9cf22e5bede96c7b282cc6e28815ac0f1389c4939aaffb0f53c42d0f'],
        'style/subtitle-format-colors' => ['saved' => '26f72bd28420bfabdf835bae3a7edd4522b8678b08fdf6b2bedb2ed861135c24', 'template' => '30b9a4d38441c63612ad6d8f7f1e39aee3fe5e4a14167ba40218f930d75d0a43'],
        'style/tabularr-default' => ['saved' => 'a7dc31220db65cd51490fb3a68f617d657dc24e103b057a366b5dcf9b45b40aa', 'template' => 'c97b2fc16f267b73ae9b2d3e6d86070cb9d7fd506b83d598a55dc2bd55b1e91b'],
        'style/tag-pills' => ['saved' => '21bc73a03a4a49ed6de4bc0b8813dcc1719e49c6cf7d3d4a5fd92ad74c2ba7c2', 'template' => 'b475be18e2f434bb760721459ab5ee19890e412fec66e6addd10c36d44798b2b'],
        'style/title-size-bars' => ['saved' => '7cfa19f32668825c2d67672379c9bf37f0825aefe6b6a42dd01a3e5811a96e0a', 'template' => 'c3bc8706c50ab88128ce318f1531b9dac0975430c13b0c096dbb8ee05184ce65'],
        'style/track-flag-dots' => ['saved' => '1ea95267a06713260d61a1df65fc71c66b1e61cb557a4e1e57b7ab89c7f8ec76', 'template' => 'f2c56875de3b2e6e63aa72942d85e9195e08e9d440cce7972d0c74db46ed2d04'],
        'style/track-flag-marks' => ['saved' => '3fb7e70e4651cd790c4793c46bc95d936007acf060e7582f754eb8be0080348e', 'template' => '4aa018ad0031c9bc9b377d1e43c82719b5bc82be57651728fc5ec52cfe55f707'],
        'style/video-codec-colors' => ['saved' => '17de353b1e65d700881d6ac3ce6cb754ef0d2132fa9808e9cedbcdd470c4ec25', 'template' => '2766a738e51c808007c5eecc8ad3d954d758bc0debc8e14fa3cc6213077db34e'],
        'style/video-quality' => ['saved' => '567672f5e90e76e059321704233de90ec9e1e4494081caf0b75c7d09887d1efe', 'template' => '907cb5b5839a6669204709945b6b27cb3c222f9f006bc7ec5a2efc5fb306c51c'],
        'style/yes-and-no-dots' => ['saved' => '7b182cada6474e3de56c7d6ab69ac11c34bc387f14db6eaf0d3305387d8d0215', 'template' => 'c0213e014095ddae37a14d213182c73c058a7f3e2e6982584e0069044ff15929'],
        'style/yes-and-no-marks' => ['saved' => '15404dc9a906d2ea6fd11b60bab790233df76eb5dcf478562bb86df2e415882a', 'template' => '86b38d8e06d18088233198671da598d1cded48dc8e574ac71a5313704f00dd87'],
    ];

    public function targetVersion(): int
    {
        return 349;
    }

    public function describe(): string
    {
        return 'Noting which saved copies of templates nobody changed, so that each one follows its template';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin noting the templates of the saved presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $counts = $this->note(new SqliteStatementRunner($db, $logger), $category);
        if ($counts->isFailure()) {
            $db->exec('ROLLBACK');

            return $counts;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the templates of the saved presets: ' . $error)->withCategory($category);
        }
        ['followed' => $followed, 'starters' => $starters, 'own' => $own] = $counts->getValue();
        if ($followed + $starters + $own > 0) {
            $logger->info(sprintf(
                'Saved copies of templates that follow their template from now on: %d, of which %d are starter presets. Presets named as a template that are a person\'s own: %d.',
                $followed + $starters,
                $starters,
                $own,
            ), $category);
        }

        return Result::success('Every unchanged copy of a template follows its template.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The fingerprint of a config, as {@see \App\MediaTable\Presets\PresetSource::fingerprint()} computes it in this version: every
     * `id` left out, because a save makes the IDs of rules and styles, the keys of each object in order,
     * and a whole number without a fraction.
     *
     * @param array<array-key, mixed> $value
     */
    public static function fingerprint(array $value): string
    {
        return hash('sha256', Json::encodeDisplayValue(self::comparable($value)) ?? '');
    }

    /**
     * Gives each unchanged copy its record, and counts the copies that follow, the starter presets among
     * them, and the presets named as a template that are a person's own.
     *
     * @return Result<array{followed: int, starters: int, own: int}>
     */
    private function note(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, kind, name, config_json, description, source_json FROM ui_presets WHERE kind IN ('column', 'filter', 'style') AND is_system = 0 ORDER BY id",
            [],
            'Read the column, filter, and style presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }
        $followed = 0;
        $starters = 0;
        $own = 0;
        foreach ($read->getValue() as $row) {
            $kind = RowCast::string($row['kind'] ?? null);
            $name = RowCast::string($row['name'] ?? null);
            $stored = RowCast::string($row['source_json'] ?? null);
            $decoded = $stored === '' ? null : Json::decodeValue($stored, $problem);
            $source = is_array($decoded) ? $decoded : null;
            if ($source !== null && array_key_exists(self::RECORD_KEY, $source)) {
                continue;
            }
            $config = Json::decodeValue(RowCast::string($row['config_json'] ?? null), $problem);
            $config = is_array($config) ? $config : [];
            $description = RowCast::string($row['description'] ?? null);
            $outcome = $source !== null && array_key_exists(self::STARTER_KEY, $source)
                ? self::fromStarter($kind, $name, $config, $description, $source)
                : self::fromCopy($kind, $name, $config, $description, $source);
            if ($outcome === null) {
                continue;
            }
            ['source' => $next, 'counted' => $counted] = $outcome;
            $followed += $counted === 'followed' ? 1 : 0;
            $starters += $counted === 'starters' ? 1 : 0;
            $own += $counted === 'own' ? 1 : 0;
            if ($next === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET source_json = :source WHERE id = :id AND source_json = :stored',
                [
                    ':source' => [Json::encodeValue($next) ?? '', SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Note the template of a saved preset',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
        }

        return Result::successWithArray(['followed' => $followed, 'starters' => $starters, 'own' => $own], 'Noted the templates of the saved presets.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The source a starter preset keeps: its earlier record in the new form while it still holds what it
     * was saved with and a name its template had, and else the source without the record.
     *
     * @param array<array-key, mixed> $config
     * @param array<array-key, mixed> $source
     * @return array{source: array<array-key, mixed>, counted: ?string}
     */
    private static function fromStarter(string $kind, string $name, array $config, string $description, array $source): array
    {
        $starter = $source[self::STARTER_KEY];
        unset($source[self::STARTER_KEY]);
        $template = is_array($starter) && is_string($starter['template'] ?? null) ? $starter['template'] : '';
        $forms = self::FORMS[$kind . '/' . $template] ?? null;
        $unchanged = $forms !== null
            && ($source['origin'] ?? null) === self::INCLUDED
            && ($source['changed'] ?? false) !== true
            && is_array($starter)
            && ($starter['saved_fingerprint'] ?? null) === self::fingerprint(['config' => $config, 'description' => $description])
            && in_array($name, $forms['names'], true);
        if (!$unchanged) {
            return ['source' => $source, 'counted' => $forms === null ? null : 'own'];
        }

        return ['source' => $source + [self::RECORD_KEY => self::record($kind, $template, $config, $description, $name)], 'counted' => 'starters'];
    }

    /**
     * The source of a copy at a form its template had, with its record, no source for a preset named as a
     * template that is a person's own, or null for every other preset, both of which this step leaves as
     * they are.
     *
     * @param array<array-key, mixed> $config
     * @param array<array-key, mixed>|null $source
     * @return array{source: ?array<array-key, mixed>, counted: ?string}|null
     */
    private static function fromCopy(string $kind, string $name, array $config, string $description, ?array $source): ?array
    {
        $named = false;
        foreach (self::FORMS as $key => $forms) {
            [$formKind, $template] = explode('/', $key, 2);
            if ($formKind !== $kind || !in_array($name, $forms['names'], true)) {
                continue;
            }
            $named = true;
            $id = substr(hash('sha256', $key), 0, 8);
            $fromTemplate = $source === null
                || (($source['origin'] ?? null) === self::INCLUDED && ($source['changed'] ?? false) !== true && ($source['id'] ?? $id) === $id);
            if ($fromTemplate
                && in_array(hash('sha256', $description), $forms['descriptions'], true)
                && in_array(self::fingerprint($config), $forms['configs'], true)) {
                return [
                    'source' => ($source ?? self::includedSource($id)) + [self::RECORD_KEY => self::record($kind, $template, $config, $description, $name)],
                    'counted' => 'followed',
                ];
            }
        }

        // A preset named as a template whose form none of its templates had is counted and left as it is.
        return $named ? ['source' => null, 'counted' => 'own'] : null;
    }

    /**
     * The record of a copy as it is, with fingerprints as
     * {@see \App\MediaTable\Presets\TemplateRecord::fingerprintOf()} computes them in this version. The
     * template fingerprint is that of this version's template file when the copy holds the form that file
     * saves as, and that of the copy otherwise.
     *
     * @param array<array-key, mixed> $config
     * @return array{template: string, template_fingerprint: string, saved_fingerprint: string, template_name: string}
     */
    private static function record(string $kind, string $template, array $config, string $description, string $name): array
    {
        $fingerprint = self::fingerprint(['config' => $config, 'description' => $description, 'name' => $name]);
        $present = self::PRESENT[$kind . '/' . $template] ?? null;
        $templateFingerprint = $present !== null && $present['saved'] === $fingerprint ? $present['template'] : $fingerprint;

        return ['template' => $template, 'template_fingerprint' => $templateFingerprint, 'saved_fingerprint' => $fingerprint, 'template_name' => $name];
    }

    /**
     * The source of a preset that comes with the app, for a copy saved before sources were kept.
     *
     * @return array{id: string, author: string, license: string, number: int, changed: bool, description: string, category: string, words: string, origin: string}
     */
    private static function includedSource(string $id): array
    {
        return ['id' => $id, 'author' => self::AUTHOR, 'license' => self::LICENSE, 'number' => 1, 'changed' => false, 'description' => '', 'category' => '', 'words' => '', 'origin' => self::INCLUDED];
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function comparable(array $value): array
    {
        unset($value['id']);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn(mixed $part): mixed => match (true) {
            is_array($part)                                                        => self::comparable($part),
            is_float($part) && floor($part) === $part && abs($part) < PHP_INT_MAX => (int) $part,
            default                                                                => $part,
        }, $value);
    }
}
