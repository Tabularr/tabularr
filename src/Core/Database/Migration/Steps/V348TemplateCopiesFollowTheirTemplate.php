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
 * v347 to v348: every saved copy of a column, filter, or style template that nobody changed keeps the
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
 * The record's two fingerprints are both that of the copy as it is, so a copy that already holds its
 * template's present form stays as it is, and every other one takes the present form at the next start.
 * The fingerprint and the forms are written here as this version computes them, so a later change of the
 * live code leaves this step as it is.
 */
final class V348TemplateCopiesFollowTheirTemplate implements MigrationStep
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
     * with, and the fingerprint of each config an unchanged copy of it can hold at schema 347, as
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

    public function targetVersion(): int
    {
        return 348;
    }

    public function describe(): string
    {
        return 'Noting the template of each saved copy of a template that nobody changed';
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
                '%d saved copies of templates follow their template from now on, %d of them starter presets, and %d presets named as a template are a person\'s own.',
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

        return ['source' => $source + [self::RECORD_KEY => self::record($template, $config, $description, $name)], 'counted' => 'starters'];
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
                    'source' => ($source ?? self::includedSource($id)) + [self::RECORD_KEY => self::record($template, $config, $description, $name)],
                    'counted' => 'followed',
                ];
            }
        }

        // A preset named as a template whose form none of its templates had is counted and left as it is.
        return $named ? ['source' => null, 'counted' => 'own'] : null;
    }

    /**
     * The record of a copy as it is, whose two fingerprints are equal, as
     * {@see \App\MediaTable\Presets\TemplateRecord::fingerprintOf()} computes them in this version.
     *
     * @param array<array-key, mixed> $config
     * @return array{template: string, template_fingerprint: string, saved_fingerprint: string, template_name: string}
     */
    private static function record(string $template, array $config, string $description, string $name): array
    {
        $fingerprint = self::fingerprint(['config' => $config, 'description' => $description, 'name' => $name]);

        return ['template' => $template, 'template_fingerprint' => $fingerprint, 'saved_fingerprint' => $fingerprint, 'template_name' => $name];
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
