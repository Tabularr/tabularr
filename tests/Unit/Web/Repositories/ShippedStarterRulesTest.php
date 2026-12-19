<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\State\TitleTagSends;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableTitleTagRuleMatcher;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\StarterRuleRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StarterRuleCopyFollow;
use App\Web\Services\StarterRuleInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\InMemoryTitleTagPinStore;
use Tests\Support\MediaInfo\WorksOutStoredMediaInfo;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TitleTagStackFactory;

/**
 * Every starter Auto Tagging rule the app ships reads, saves off with its tag, and tags exactly
 * the titles it should of an invented library.
 *
 * | title | file | video | audio | subtitles |
 * |---|---|---|---|---|
 * | 1 Alpha, a movie | Alpha (2020) Remux-2160p.mkv | 4K HEVC, Dolby Vision | TrueHD Atmos EN, AC-3 FR | EN |
 * | 2 Beta, a movie | Beta (2019) WEBDL-1080p.mkv | 1080p AVC at 1.5 Mbps, HDR10+ | AC-3 EN, a commentary EN | none |
 * | 3 Gamma, a series under Anime | Gamma - S01E01.mkv | 1080p AVC | AAC JA | EN |
 * | 4 Delta, a movie | Delta (2018) Bluray-1080p.mkv | 1080p AVC with a 4K PNG cover | AC-3 EN | FR |
 * | 5 Epsilon, a movie | Epsilon (2017) WEBDL-720p.mkv | 720p AVC at 1 Mbps | AC-3 EN | en-US |
 * | 6 Zeta, a series under Animes Dubladas | Zeta - S01E01.mkv | 1080p AVC, SMPTE ST 2094 App 3 | AAC PT | EN, forced |
 * | 7 Eta, a series under ANIME | Eta - S01E01.mkv | 1080p HEVC, Dolby Vision with HDR10+ | AAC JA | en-GB |
 * | 8 Theta, an album | 01 - Theta.flac | none | FLAC | none |
 * | 9 Iota, a movie | Iota (2016) WEBDL-1080p.mkv | 1080p AVC | AAC EN | none |
 * | 10 Kappa, a movie | Kappa (2015).iso, a disc image | 4K HEVC | AC-3 EN, DTS FR | FR |
 *
 * Epsilon's and Eta's English subtitles carry a region, Zeta's only English track is forced,
 * Zeta's folder holds the word Anime inside another name, and Theta has no video, so it needs no
 * subtitles. No title has a season that misses
 * episodes or a media server's row, so those two starters tag none.
 *
 * Beside them, which MediaInfo never reads: a `folder.jpg` in Beta, a `cover.jpg` in Theta, and a
 * `Delta.en.srt` in Delta, files 11 to 13. Iota's one file was read and has no subtitle track.
 * Kappa's disc image was read like a video, so the starters on a video's tracks find it through
 * `@disc`.
 */
final class ShippedStarterRulesTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;

    private const string NOW = '2026-11-26 00:00:00';

    private SqliteConnection $db;
    private StarterRuleRepository $starters;
    private TitleTagRuleService $rules;
    private StarterRuleInstaller $installer;
    private TitleTagRuleRepository $ruleRepository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();

        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        $this->starters = new StarterRuleRepository(new IncludedTagSets($config, $logger));

        $tagRepository = new TitleTagRepository($main, $logger, $factory);
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $owedPushes = new TitleTagSends($main, $logger, $factory);
        $stack = new TitleTagStackFactory($main, $logger, $factory, $transaction);
        $tags = $stack->tagService($tagRepository, new TitleTagAssignmentRepository($main, $logger, $factory, $stack->changes), new UiPresetRepository($main, $logger, new ResultHandler($logger), $factory), new InMemoryTitleTagPinStore());
        $lookups = self::createStub(MediaManagerLookupRepository::class);
        $lookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([]));
        $lookups->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([]));
        $matcher = new MediaTableTitleTagRuleMatcher(
            $main,
            $logger,
            $factory,
            new MediaTableQueryBuilder(new FilterConditionBuilder()),
            new MediaFilterRuleResolver(
                $lookups,
                $logger,
                $this->extensionGroups(),
                new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
                $tagRepository,
            ),
            FixedLibraryRegistry::of([new Library('work', 'work', '', [new LibraryPath('/work', 'unknown', 1, null, false)], LibraryKind::WorkFolder)]),
        );
        $this->ruleRepository = new TitleTagRuleRepository($main, $logger, $factory, resultHandler: new ResultHandler($logger));
        $this->rules = new TitleTagRuleService($this->ruleRepository, $tagRepository, $matcher, $transaction, $stack->changes, $this->extensionGroups());
        $this->installer = new StarterRuleInstaller(
            $this->starters,
            $tagRepository,
            $tags,
            $this->rules,
            $this->ruleRepository,
            new TitleTagRuleConditionValidator(),
            new StarterRuleCopyFollow($this->ruleRepository, $this->starters, $transaction, new ResultHandler($logger), $logger),
            new ResultHandler($logger),
        );

        $this->seedLibrary();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTwelveStartersShipAndEachReads(): void
    {
        $listed = $this->starters->listStarters();

        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        self::assertCount(12, $listed->getValue());
        self::assertSame(array_keys(self::expectedMatches()), array_values(array_map(static fn(array $starter): string => $starter['id'], self::sortedById($listed->getValue()))));
    }

    /** @return iterable<string, array{0: string, 1: list<int>}> */
    public static function starterMatches(): iterable
    {
        foreach (self::expectedMatches() as $id => $titles) {
            yield $id => [$id, $titles];
        }
    }

    /** @param list<int> $titles */
    #[DataProvider('starterMatches')]
    public function testEachStarterTagsTheTitlesItShould(string $id, array $titles): void
    {
        $found = $this->starters->find($id);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $starter = $found->getValue();
        self::assertNotNull($starter);
        self::assertTrue((new TitleTagRuleConditionValidator())->validateStored($starter['conditions'])->isSuccess());

        $preview = $this->rules->previewConditions($starter['conditions'], $starter['file_match_mode'], fileExtensions: $starter['file_extensions']);

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        $matching = $preview->getValue()->matchingTitleIds;
        sort($matching);
        self::assertSame($titles, $matching);
        // A starter looks only at the files its conditions are about, so the cover images and the
        // subtitle file MediaInfo never reads leave no title undecided.
        self::assertSame([], $preview->getValue()->unknownTitleIds, 'undecided titles');
    }

    /**
     * A file MediaInfo has read and that has no subtitle track has none, so a rule on subtitles
     * decides its title: Iota is a known non-match of a rule that asks for an English subtitle
     * track, not an undecided title. Beta's and Theta's covers and Delta's subtitle file were
     * never read, so a rule that looks at every file cannot decide Theta, which no other file
     * matches, while Beta and Delta are decided by their videos.
     */
    public function testAReadFileWithNoTrackOfAKindHasNoneAndAnUnreadFileIsUnknown(): void
    {
        $english = [['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN']]];

        $preview = $this->rules->previewConditions($english, 'any_file');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([1, 3, 5, 6, 7], $preview->getValue()->matchingTitleIds);
        self::assertSame([2, 4, 8], $preview->getValue()->unknownTitleIds);
        self::assertSame([9, 10], array_values(array_diff($preview->getValue()->nonMatchingTitleIds, [])));
        self::assertSame(['MediaInfo has not read every file of the title yet'], $preview->getValue()->unknownReasons);
    }

    /**
     * 762 2 WAITING-VALUES: a file whose language codes Tabularr is working out again matches neither
     * a rule on them nor its negation, so its title is undecided and a tag it holds stays. Iota, a
     * known non-match of a rule that asks for an English subtitle track, is undecided while its file
     * waits, and the preview names the reason. A rule on a value no rule works out still decides it.
     */
    public function testATitleWhoseFileWaitsForTheValueARuleReadsIsUndecided(): void
    {
        $this->exec('UPDATE mediainfo_general_tracks SET derivation_version = 0 WHERE media_file_id = 9');
        $english = [['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['EN']]];

        $preview = $this->rules->previewConditions($english, 'any_file');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([2, 4, 8, 9], $preview->getValue()->unknownTitleIds);
        self::assertSame([10], $preview->getValue()->nonMatchingTitleIds);
        self::assertContains(MediaTableTitleTagRuleMatcher::WAITING_REASON, $preview->getValue()->unknownReasons);
        self::assertSame([9], $preview->getValue()->waitingTitleIds, 'The preview counts the title whose file waits apart from the other unknown titles.');
        $format = $this->rules->previewConditions([['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AVC']]], 'any_file');
        self::assertTrue($format->isSuccess(), $format->getMessage());
        self::assertNotContains(9, $format->getValue()->unknownTitleIds, 'No rule works out the video format.');
    }

    /**
     * File extensions take the files a rule does not name out of it. With `@video, @disc` the No
     * English Subtitles starter decides every title, the album Theta, which has neither, as a
     * title it does not tag, and the disc image Kappa as one it does. `@video` alone leaves Kappa
     * out. The same rule saved before rules had file extensions looks at every file, so Theta's
     * unread cover leaves Theta undecided and a tag it holds stays.
     */
    public function testFileExtensionsLeaveTheOtherFilesOutOfTheRule(): void
    {
        $starter = $this->starters->find('no-english-subtitles')->getValue();
        self::assertNotNull($starter);
        self::assertSame('@video, @disc', $starter['file_extensions']);

        $scoped = $this->rules->previewConditions($starter['conditions'], 'any_file', fileExtensions: $starter['file_extensions']);
        $videoOnly = $this->rules->previewConditions($starter['conditions'], 'any_file', fileExtensions: '@video');
        $everyFile = $this->rules->previewConditions($starter['conditions'], 'any_file');

        self::assertTrue($scoped->isSuccess(), $scoped->getMessage());
        self::assertTrue($videoOnly->isSuccess(), $videoOnly->getMessage());
        self::assertTrue($everyFile->isSuccess(), $everyFile->getMessage());
        self::assertSame([[2, 4, 6, 9, 10], [], [1, 3, 5, 7, 8]], [$scoped->getValue()->matchingTitleIds, $scoped->getValue()->unknownTitleIds, $scoped->getValue()->nonMatchingTitleIds]);
        self::assertSame([[2, 4, 6, 9], []], [$videoOnly->getValue()->matchingTitleIds, $videoOnly->getValue()->unknownTitleIds]);
        self::assertSame([[2, 4, 6, 9, 10], [8]], [$everyFile->getValue()->matchingTitleIds, $everyFile->getValue()->unknownTitleIds]);

        // An extension of its own takes Delta's English subtitle file in, and Every File Matches then
        // reads it, but no rule decides a file MediaInfo has not read.
        $withSubtitles = $this->rules->previewConditions([['source' => 'text', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['FR']]], 'every_file', fileExtensions: 'MKV, .srt');
        self::assertTrue($withSubtitles->isSuccess(), $withSubtitles->getMessage());
        self::assertSame([[], [4]], [$withSubtitles->getValue()->matchingTitleIds, $withSubtitles->getValue()->unknownTitleIds]);
    }

    /** A group Tabularr does not have, or a word that is no extension, refuses the preview and the save. */
    public function testFileExtensionsTabularrCannotReadAreRefused(): void
    {
        $starter = $this->starters->find('no-english-subtitles')->getValue();
        self::assertNotNull($starter);

        self::assertSame(
            NameMark::fromStars('Tabularr has no extension group named @vidoe. The *Extension Groups* section of the *Scanning* settings page lists the groups, such as @video and @audio.'),
            $this->rules->previewConditions($starter['conditions'], 'any_file', fileExtensions: '@vidoe')->getMessage(),
        );
        self::assertSame(
            '“*.mkv” is not a file extension. Write an extension the way it ends a file name, such as mkv, or an extension group, such as @video.',
            $this->rules->save(null, 'Wrong', false, 'maintain', 'any_file', '@video, *.mkv', $starter['conditions'], [1])->getMessage(),
        );
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definitions WHERE kind = 'rule'"));
    }

    /** A starter arrives off with its tag, which a second add reuses, and its name takes a number. */
    public function testAStarterArrivesOffWithItsTag(): void
    {
        $first = $this->installer->addRule('dolby-vision');
        $second = $this->installer->addRule('dolby-vision');

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame([false, 'Dolby Vision', 'maintain'], [$first->getValue()->enabled, $first->getValue()->name, $first->getValue()->assignmentMode]);
        self::assertSame('Dolby Vision 2', $second->getValue()->name);
        self::assertSame($first->getValue()->tagIds, $second->getValue()->tagIds);
        self::assertSame(['Dolby Vision', 'style-violet', 'fa-sun'], [
            $this->db->querySingle('SELECT label FROM tags'),
            $this->db->querySingle('SELECT color FROM tags'),
            $this->db->querySingle('SELECT icon FROM tags'),
        ]);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'));
        self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM tag_definition_titles WHERE kind = 'queued'"));
        self::assertSame('That starter rule is not in this version of Tabularr.', $this->installer->addRule('nothing-here')->getMessage());
    }

    /** Every shipped starter's tag is one the app saves, and reading a starter's fields makes none. */
    public function testEveryStartersTagSaves(): void
    {
        foreach (array_keys(self::expectedMatches()) as $id) {
            $fields = $this->installer->fields($id);
            self::assertTrue($fields->isSuccess(), $id . ': ' . $fields->getMessage());
        }
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tags'));

        foreach (array_keys(self::expectedMatches()) as $id) {
            $tag = $this->installer->tagForSave($id);
            self::assertTrue($tag->isSuccess(), $id . ': ' . $tag->getMessage());
        }
        self::assertSame(12, (int) $this->db->querySingle('SELECT COUNT(DISTINCT id) FROM tags'));
    }

    /**
     * Wrong Media Server Match tags a series that any media server shows as another episode: Zeta,
     * whose episode Jellyfin shows wrong, and Eta, whose episode Emby shows wrong, while Plex shows
     * Eta's right and Gamma's as no episode at all, which is another finding.
     */
    public function testWrongMediaServerMatchTagsASeriesEveryServerShowsWrong(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (1, 'plex_main', 'Plex', 'plex', 1), (2, 'jellyfin_main', 'Jellyfin', 'jellyfin', 1), (3, 'emby_main', 'Emby', 'emby', 1)");
        foreach ([3 => [['plex', 'unmatched']], 6 => [['jellyfin', 'another']], 7 => [['plex', null], ['emby', 'another']]] as $title => $servers) {
            $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$title}, {$title}, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$title}, {$title}, {$title}, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, created_at) VALUES ({$title}, {$title}, {$title}, '" . self::NOW . "')");
            foreach ($servers as [$service, $shown]) {
                $value = $shown === null ? 'NULL' : "'{$shown}'";
                $connection = ['plex' => 1, 'jellyfin' => 2, 'emby' => 3][$service];
                $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, shown_episode, created_at, updated_at) VALUES ({$title}, {$connection}, '{$service}', 'r{$title}', {$value}, '" . self::NOW . "', '" . self::NOW . "')");
            }
        }
        $found = $this->starters->find('wrong-media-server-match');
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $starter = $found->getValue();
        self::assertNotNull($starter);

        $preview = $this->rules->previewConditions($starter['conditions'], $starter['file_match_mode'], fileExtensions: $starter['file_extensions']);

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([6, 7], $preview->getValue()->matchingTitleIds);
    }

    /**
     * A starter's tag names what its rule checks, so a tag that reaches a title through the 1080p rule
     * says 1080p, and a person reading it on a title does not take it for every low bitrate.
     */
    public function testTheLowBitrateTagSaysItChecks1080p(): void
    {
        $found = $this->starters->find('low-bitrate-1080p');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame('Low Bitrate 1080p', $found->getValue()['tag']['label'] ?? null);
    }

    /**
     * The No English Subtitles filter template finds the titles the starter of the same name tags:
     * Beta with no subtitles, Delta with French ones, and Zeta whose only English track is forced.
     * Gamma's English track has no Forced value, so it counts as English subtitles in both, and
     * the album Theta has no video, so neither finds it. The starter's conditions are the
     * template's rules, so the two cannot drift apart.
     */
    public function testTheNoEnglishSubtitlesFilterFindsWhatTheStarterTags(): void
    {
        $template = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/templates/filter/no-english-subtitles.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        $rules = Cast::toList(Cast::toStringKeyedArray($template['config'] ?? null)['rules'] ?? null);
        self::assertNotSame([], $rules);
        self::assertTrue((new TitleTagRuleConditionValidator())->validateStored($rules)->isSuccess());

        $preview = $this->rules->previewConditions($rules, 'any_file');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        $matching = $preview->getValue()->matchingTitleIds;
        sort($matching);
        self::assertSame(self::expectedMatches()['no-english-subtitles'], $matching);

        $starter = $this->starters->find('no-english-subtitles')->getValue();
        self::assertNotNull($starter);
        self::assertSame(['any_file', TitleTagRuleService::normalizeConditions($rules)], [$starter['file_match_mode'], TitleTagRuleService::normalizeConditions($starter['conditions'])]);
    }

    /**
     * The No English Audio or Subtitles filter template reads a subtitle track as the No English
     * Subtitles one does, so it finds Zeta, whose audio is Portuguese and whose only English
     * subtitle track is forced. Gamma and Eta have Japanese audio with English subtitles, and the
     * album Theta has no video.
     */
    public function testTheNoEnglishAudioOrSubtitlesFilterReadsASubtitleTrackAlike(): void
    {
        $template = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/templates/filter/no-english-audio-or-subtitles.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        $rules = Cast::toList(Cast::toStringKeyedArray($template['config'] ?? null)['rules'] ?? null);
        self::assertTrue((new TitleTagRuleConditionValidator())->validateStored($rules)->isSuccess());

        $preview = $this->rules->previewConditions($rules, 'any_file');

        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame([6], $preview->getValue()->matchingTitleIds);
    }

    /** @return array<string, list<int>> by starter id, in id order */
    private static function expectedMatches(): array
    {
        return [
            '4k' => [1, 10],
            'anime-by-folder' => [3, 7],
            'atmos' => [1],
            'commentary-track' => [2],
            'dolby-vision' => [1, 7],
            'dual-audio' => [1, 10],
            'hdr10' => [2, 7],
            'low-bitrate-1080p' => [2],
            'missing-episodes' => [],
            'no-english-subtitles' => [2, 4, 6, 9, 10],
            'remux-by-file-name' => [1],
            'wrong-media-server-match' => [],
        ];
    }

    /**
     * @param list<array{id: string}> $starters
     * @return list<array{id: string}>
     */
    private static function sortedById(array $starters): array
    {
        usort($starters, static fn(array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $starters;
    }

    private function seedLibrary(): void
    {
        $now = self::NOW;
        $titles = [
            1 => ['movie', '/media/Movies/Alpha', 'Alpha (2020) Remux-2160p.mkv'],
            2 => ['movie', '/media/Movies/Beta', 'Beta (2019) WEBDL-1080p.mkv'],
            3 => ['series', '/media/Anime/Gamma', 'Gamma - S01E01.mkv'],
            4 => ['movie', '/media/Movies/Delta', 'Delta (2018) Bluray-1080p.mkv'],
            5 => ['movie', '/media/Movies/Epsilon', 'Epsilon (2017) WEBDL-720p.mkv'],
            6 => ['series', '/media/Animes Dubladas/Zeta', 'Zeta - S01E01.mkv'],
            7 => ['series', '/media/ANIME/Eta', 'Eta - S01E01.mkv'],
            8 => ['album', '/media/Music/Theta', '01 - Theta.flac'],
            9 => ['movie', '/media/Movies/Iota', 'Iota (2016) WEBDL-1080p.mkv'],
            10 => ['movie', '/media/Movies/Kappa', 'Kappa (2015).iso'],
        ];
        foreach ($titles as $id => [$kind, $path, $filename]) {
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'T{$id}', '{$path}', '{$kind}', '{$now}', '{$now}')");
            $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, {$id}, '{$now}', '{$now}')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, {$id}, '{$path}/{$filename}', '{$filename}', '{$extension}', 10, 1, '{$now}')");
        }
        foreach ([11 => [2, '/media/Movies/Beta', 'folder.jpg'], 12 => [8, '/media/Music/Theta', 'cover.jpg'], 13 => [4, '/media/Movies/Delta', 'Delta.en.srt']] as $id => [$item, $path, $filename]) {
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, {$item}, '{$path}/{$filename}', '{$filename}', '{$extension}', 10, 1, '{$now}')");
        }
        $this->exec("INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, stream_kind_order, format, width, height, bit_rate, hdr_format) VALUES
            (1, 0, 0, 'HEVC', 3840, 2160, 50000000, 'Dolby Vision / SMPTE ST 2086'),
            (2, 0, 0, 'AVC', 1920, 1080, 1500000, 'SMPTE ST 2094 App 4'),
            (3, 0, 0, 'AVC', 1920, 1080, 8000000, NULL),
            (4, 0, 0, 'AVC', 1920, 1080, 8000000, NULL),
            (4, 3, 1, 'PNG', 3840, 2160, NULL, NULL),
            (5, 0, 0, 'AVC', 1280, 720, 1000000, NULL),
            (6, 0, 0, 'AVC', 1920, 1080, 8000000, 'SMPTE ST 2094 App 3'),
            (7, 0, 0, 'HEVC', 1920, 1080, 8000000, 'Dolby Vision / SMPTE ST 2094 App 4'),
            (9, 0, 0, 'AVC', 1920, 1080, 8000000, NULL),
            (10, 0, 0, 'HEVC', 3840, 2160, 40000000, NULL)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, format_commercial_if_any, language, language_normalized, title) VALUES
            (1, 1, 0, 'MLP FBA', 'Dolby TrueHD with Dolby Atmos', 'en', 'EN', NULL),
            (1, 2, 1, 'AC-3', 'Dolby Digital', 'fr', 'FR', NULL),
            (2, 1, 0, 'AC-3', 'Dolby Digital', 'en', 'EN', NULL),
            (2, 2, 1, 'AC-3', 'Dolby Digital', 'en', 'EN', 'Commentary with the Director'),
            (3, 1, 0, 'AAC', NULL, 'ja', 'JA', NULL),
            (4, 1, 0, 'AC-3', 'Dolby Digital', 'en', 'EN', NULL),
            (5, 1, 0, 'AC-3', 'Dolby Digital', 'en', 'EN', NULL),
            (6, 1, 0, 'AAC', NULL, 'pt', 'PT', NULL),
            (7, 1, 0, 'AAC', NULL, 'ja', 'JA', NULL),
            (8, 0, 0, 'FLAC', NULL, NULL, NULL, NULL),
            (9, 1, 0, 'AAC', NULL, 'en', 'EN', NULL),
            (10, 1, 0, 'AC-3', 'Dolby Digital', 'en', 'EN', NULL),
            (10, 2, 1, 'DTS', NULL, 'fr', 'FR', NULL)");
        $this->exec("INSERT INTO mediainfo_text_tracks (media_file_id, stream_order, stream_kind_order, format, language, language_normalized, \"forced\") VALUES
            (1, 3, 0, 'UTF-8', 'en', 'EN', 0), (3, 2, 0, 'ASS', 'en', 'EN', NULL), (4, 2, 0, 'UTF-8', 'fr', 'FR', 0),
            (5, 2, 0, 'UTF-8', 'en-US', 'EN', 0), (6, 2, 0, 'PGS', 'en', 'EN', 1), (7, 2, 0, 'ASS', 'en-GB', 'EN', 0),
            (10, 3, 0, 'PGS', 'fr', 'FR', 0)");
        foreach ([1 => [1, 2, 1], 2 => [1, 2, 0], 3 => [1, 1, 1], 4 => [1, 1, 1], 5 => [1, 1, 1], 6 => [1, 1, 1], 7 => [1, 1, 1], 8 => [0, 1, 0], 9 => [1, 1, 0], 10 => [1, 2, 1]] as $id => [$video, $audio, $text]) {
            $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, video_count, audio_count, text_count, created_at, updated_at)
                VALUES ({$id}, 1, 10, {$video}, {$audio}, {$text}, '{$now}', '{$now}')");
        }
        // Each video track's bitrate as Tabularr reads it, which the Bitrate field reads, as the
        // background runner works it out for a library read before it.
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        WorksOutStoredMediaInfo::all($main, self::createStub(LoggerInterface::class));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
