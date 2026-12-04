<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Config\AppSettingsRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushEnqueuer;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagService;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\PathNavRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\RecordingRemoteTagGateway;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\StubConnectionRegistry;

/**
 * Exercises the production schema and repositories together so provenance,
 * transaction, and file-to-title behavior cannot drift behind mocks.
 */
final class TitleTagServiceTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    use ProvidesDefaultExtensionGroups;

    private SqliteConnection $db;
    private TitleTagRepository $tags;
    private TitleTagAssignmentRepository $assignments;
    private UiPresetRepository $presets;
    private PathNavRepository $pins;
    private TitleTagService $service;
    private RecordingRemoteTagGateway $gateway;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($this->db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        (new CurrentSchema(
            $mainDatabase,
            new SchemaDdlOperations($mainDatabase, $logger),
        ))->create();

        $this->tags = new TitleTagRepository($mainDatabase, $logger, $runnerFactory);
        $this->assignments = new TitleTagAssignmentRepository($mainDatabase, $logger, $runnerFactory);
        $this->presets = new UiPresetRepository(
            $mainDatabase,
            $logger,
            new ResultHandler($logger),
            $runnerFactory,
        );
        $transaction = new MediaWriteTransaction(
            $mainDatabase,
            $logger,
            $runnerFactory,
        );
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(0));
        // A pin is a reference to a tag, so the merge moves it the way it moves a
        // saved preset. The production store is what answers here, not a double.
        $this->pins = new PathNavRepository(new AppSettingsRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $versionedCache,
            new ResultHandler($logger),
        ), $this->webSettings());
        $this->gateway = new RecordingRemoteTagGateway();
        $this->service = new TitleTagService(
            $this->tags,
            $this->assignments,
            $this->presets,
            $this->pins,
            $transaction,
            new TitleTagPushEnqueuer(
                $mainDatabase,
                $logger,
                $runnerFactory,
                new TitleTagOwedPushRepository($mainDatabase, $logger, $runnerFactory),
            ),
            RemoteTagPushFixture::drainer(
                $mainDatabase,
                $logger,
                $runnerFactory,
                $transaction,
                gateway: $this->gateway,
                connections: StubConnectionRegistry::withTypes('sonarr'),
            ),
            new ResultHandler($logger),
        );

        $this->seedTitle(1, 10, 100, '/media/Movie.mkv');
        $this->seedTitle(2, 20, 200, '/media/Show/S01E01.mkv');
    }

    public function testPanelVisibilityPersistsAndMetadataUpdatesPreserveIt(): void
    {
        $created = $this->service->save(null, 'Operational', showInMediaPanel: false);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        self::assertFalse($created->getValue()->showInMediaPanel);
        $id = $created->getValue()->id;

        $updated = $this->service->save($id, 'Renamed');
        self::assertTrue($updated->isSuccess(), $updated->getMessage());
        self::assertFalse($updated->getValue()->showInMediaPanel);
        $shown = $this->service->save($id, 'Renamed', showInMediaPanel: true);
        self::assertTrue($shown->isSuccess(), $shown->getMessage());
        self::assertTrue($shown->getValue()->showInMediaPanel);
    }

    public function testBulkVisibilityChangesSelectedActiveTagsAndRefusesEmptySelections(): void
    {
        $first = $this->service->save(null, 'First')->getValue();
        $second = $this->service->save(null, 'Second')->getValue();
        $archived = $this->service->save(null, 'Archived')->getValue();
        self::assertTrue($this->service->setArchived($archived->id, true)->isSuccess());

        $hidden = $this->service->setPanelVisibilityMany([$first->id, $first->id, $archived->id, -1], false);
        self::assertTrue($hidden->isSuccess(), $hidden->getMessage());
        self::assertSame(1, $hidden->getValue());
        foreach ([[$first->id, false], [$second->id, true], [$archived->id, true]] as [$id, $shown]) {
            $tag = $this->tags->findById($id)->getValue();
            self::assertInstanceOf(TitleTag::class, $tag);
            self::assertSame($shown, $tag->showInMediaPanel);
        }
        self::assertSame(0, $this->service->setPanelVisibilityMany([$first->id], false)->getValue());
        self::assertSame(1, $this->service->setPanelVisibilityMany([$first->id], true)->getValue());
        self::assertTrue($this->service->setPanelVisibilityMany([], false)->isFailure());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testBulkAppearanceFollowsGroupChangesAndKeepsTheOtherDimension(): void
    {
        $now = '2026-09-29 00:00:00';
        self::assertTrue($this->db->exec("INSERT INTO tag_groups (id, name, name_normalized, color, icon, created_at, updated_at)
            VALUES (1, 'First', 'first', 'style-blue', 'fa-star', '{$now}', '{$now}'),
                   (2, 'Second', 'second', 'style-red', 'fa-heart', '{$now}', '{$now}')"));
        $tag = $this->service->save(null, 'For group', '', 'style-violet', 'fa-circle')->getValue();
        self::assertTrue($this->db->exec("UPDATE tags SET group_id = 1 WHERE id = {$tag->id}"));

        $result = $this->service->setAppearanceMany([$tag->id], 'group', null, 'keep', null);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $appearance = $this->db->querySingle(
            "SELECT color, icon, follow_group_color, follow_group_icon FROM tags WHERE id = {$tag->id}",
            true,
        );
        self::assertIsArray($appearance);
        self::assertSame(['style-blue', 'fa-circle', 1, 0], array_values($appearance));

        self::assertTrue($this->db->exec("UPDATE tag_groups SET color = 'style-green', icon = 'fa-moon' WHERE id = 1"));
        $appearance = $this->db->querySingle("SELECT color, icon FROM tags WHERE id = {$tag->id}", true);
        self::assertIsArray($appearance);
        self::assertSame(['style-green', 'fa-circle'], array_values($appearance));

        self::assertTrue($this->service->setAppearanceMany([$tag->id], 'keep', null, 'group', null)->isSuccess());
        self::assertTrue($this->db->exec("UPDATE tags SET group_id = 2 WHERE id = {$tag->id}"));
        $appearance = $this->db->querySingle("SELECT color, icon FROM tags WHERE id = {$tag->id}", true);
        self::assertIsArray($appearance);
        self::assertSame(['style-red', 'fa-heart'], array_values($appearance));
        self::assertTrue($this->db->exec("UPDATE tags SET group_id = NULL WHERE id = {$tag->id}"));
        self::assertSame(['color' => 'style-red', 'icon' => 'fa-heart', 'follow_group_color' => 0, 'follow_group_icon' => 0], $this->db->querySingle(
            "SELECT color, icon, follow_group_color, follow_group_icon FROM tags WHERE id = {$tag->id}",
            true,
        ));
    }

    public function testBulkAppearanceChangesVisibilityIndependentlyAndRefusesInvalidChoices(): void
    {
        $first = $this->service->save(null, 'First', '', 'style-blue', 'fa-star')->getValue();
        $second = $this->service->save(null, 'Second')->getValue();
        self::assertTrue($this->service->setArchived($second->id, true)->isSuccess());
        $hidden = $this->service->setAppearanceMany([$first->id, $second->id], 'keep', null, 'keep', null, 'hidden');
        self::assertTrue($hidden->isSuccess(), $hidden->getMessage());
        self::assertSame(1, $hidden->getValue());
        $tag = $this->tags->findById($first->id)->getValue();
        self::assertNotNull($tag);
        self::assertFalse($tag->showInMediaPanel);
        self::assertSame('style-blue', $tag->color);
        self::assertSame('fa-star', $tag->icon);
        self::assertTrue($this->tags->findById($second->id)->getValue()?->showInMediaPanel);

        self::assertTrue($this->service->setAppearanceMany([$first->id], 'set', 'style-red', 'keep', null)->isSuccess());
        self::assertFalse($this->tags->findById($first->id)->getValue()?->showInMediaPanel);
        self::assertTrue($this->service->setAppearanceMany([$first->id], 'keep', null, 'keep', null, 'shown')->isSuccess());
        self::assertTrue($this->tags->findById($first->id)->getValue()?->showInMediaPanel);
        self::assertTrue($this->service->setAppearanceMany([$first->id], 'keep', null, 'keep', null)->isFailure());
        self::assertTrue($this->service->setAppearanceMany([$first->id], 'set', 'style-violet', 'keep', null, 'invalid')->isFailure());
        self::assertSame('style-red', $this->tags->findById($first->id)->getValue()?->color);
    }

    public function testAnArchiveRecordsWhenAndWhyAndARestoreClearsBoth(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'radarr-main', 'Radarr Main', 'radarr')");
        $tag = $this->service->save(null, 'Kids');
        self::assertTrue($tag->isSuccess(), $tag->getMessage());
        $id = $tag->getValue()->id;
        $row = fn(): string => RowCast::string($this->db->querySingle(
            "SELECT is_archived || ':' || COALESCE(archive_kind, '-') || ':' || COALESCE(archive_connection_id, '-')
                    || ':' || (archived_at IS NOT NULL) FROM tags WHERE id = {$id}",
        ));

        self::assertTrue($this->service->setArchived($id, true)->isSuccess());
        self::assertSame('1:user:-:1', $row());

        self::assertTrue($this->service->setArchived($id, false)->isSuccess());
        self::assertSame('0:-:-:0', $row());

        self::assertTrue($this->tags->archiveAsRemoteDeleted($id, 3)->isSuccess());
        self::assertSame('1:remote_deleted:3:1', $row());

        self::assertTrue($this->service->setArchived($id, true)->isSuccess());
        self::assertSame('1:user:-:1', $row(), 'archiving it again by hand makes it an archive by the user');
    }

    public function testASelectionIsArchivedAndRestoredTogetherAndAnAppsDeletionKeepsItsReason(): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'radarr-main', 'Radarr Main', 'radarr')");
        $ids = [];
        foreach (['Kids', 'Anime', 'Gone'] as $label) {
            $tag = $this->service->save(null, $label);
            self::assertTrue($tag->isSuccess(), $tag->getMessage());
            $ids[$label] = $tag->getValue()->id;
        }
        self::assertTrue($this->tags->archiveAsRemoteDeleted($ids['Gone'], 3)->isSuccess());
        $state = fn(): array => array_map(
            fn(int $id): string => RowCast::string($this->db->querySingle(
                "SELECT label || ':' || is_archived || ':' || COALESCE(archive_kind, '-') || ':' || COALESCE(archive_connection_id, '-')
                   FROM tags WHERE id = {$id}",
            )),
            array_values($ids),
        );

        $archived = $this->service->setArchivedMany(array_values($ids), true);

        self::assertTrue($archived->isSuccess(), $archived->getMessage());
        self::assertSame(2, $archived->getValue());
        self::assertSame('2 tags archived.', $archived->getMessage());
        self::assertSame(['Kids:1:user:-', 'Anime:1:user:-', 'Gone:1:remote_deleted:3'], $state(), 'the app deletion keeps its reason');

        $again = $this->service->setArchivedMany([$ids['Kids']], true);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame(0, $again->getValue());
        self::assertSame('The selected tags were already archived.', $again->getMessage());

        $restored = $this->service->setArchivedMany([$ids['Kids'], $ids['Gone'], $ids['Kids'], 0], false);
        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(2, $restored->getValue());
        self::assertSame('2 tags restored.', $restored->getMessage());
        self::assertSame(['Kids:0:-:-', 'Anime:1:user:-', 'Gone:0:-:-'], $state());

        self::assertTrue($this->service->setArchivedMany([0, -4], true)->isFailure(), 'a selection with no tag is refused');
    }

    public function testCatalogIdentityIsStableAcrossRenameAndLabelsAreCaseInsensitive(): void
    {
        $controlCharacter = $this->service->save(null, "Bad\x1FLabel");
        self::assertTrue($controlCharacter->isFailure());

        $created = $this->service->save(null, 'Needs Review');
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $tag = $created->getValue();
        self::assertSame('needs-review', $tag->tagKey);

        $duplicate = $this->service->save(null, '  NEEDS   REVIEW  ');
        self::assertTrue($duplicate->isFailure());

        $renamed = $this->service->save($tag->id, 'Review Queue');
        self::assertTrue($renamed->isSuccess(), $renamed->getMessage());
        self::assertSame('needs-review', $renamed->getValue()->tagKey);
        self::assertSame('Review Queue', $renamed->getValue()->label);
    }

    /**
     * Theme tokens follow the selected theme. Hex and CSS named colors stay fixed.
     */
    public function testColorAcceptsPaletteTokensHexAndCssNames(): void
    {
        $token = $this->service->save(null, 'Anime', '', 'style-violet');
        self::assertTrue($token->isSuccess(), $token->getMessage());
        self::assertSame('style-violet', $token->getValue()->color);

        $hex = $this->service->save(null, 'Keep', '', '#7c3aed');
        self::assertTrue($hex->isSuccess(), $hex->getMessage());
        self::assertSame('#7c3aed', $hex->getValue()->color);

        $named = $this->service->save(null, 'Ocean', '', 'aquamarine');
        self::assertTrue($named->isSuccess(), $named->getMessage());
        self::assertSame('aquamarine', $named->getValue()->color);

        // A token that is not in the palette resolves to no CSS variable at all,
        // so it must be rejected at the door rather than silently painting the
        // chip with the accent color.
        self::assertTrue($this->service->save(null, 'Bogus', '', 'style-chartreuse')->isFailure());
        self::assertTrue($this->service->save(null, 'Short hex', '', '#abc')->isFailure());
        self::assertTrue($this->service->save(null, 'Freeform', '', 'notacolor')->isFailure());
    }

    public function testIconAcceptsOnlyOptionalBareFontAwesomeSolidClassShapes(): void
    {
        $none = $this->service->save(null, 'No icon', '', null, null);
        self::assertTrue($none->isSuccess(), $none->getMessage());
        self::assertNull($none->getValue()->icon);

        $valid = $this->service->save(
            null,
            'Accessible icon',
            '',
            null,
            'fa-hands-american-sign-language-interpreting',
        );
        self::assertTrue($valid->isSuccess(), $valid->getMessage());
        self::assertSame('fa-hands-american-sign-language-interpreting', $valid->getValue()->icon);

        self::assertTrue($this->service->save(null, 'Wrong prefix', '', null, 'solar-star-bold')->isFailure());
        self::assertTrue($this->service->save(null, 'Uppercase', '', null, 'fa-Star')->isFailure());
        self::assertTrue($this->service->save(null, 'Bad separator', '', null, 'fa-star--half')->isFailure());
        self::assertTrue($this->service->save(null, 'Too long', '', null, 'fa-' . str_repeat('a', 62))->isFailure());
    }

    /**
     * The one place a stored color becomes CSS. Mirrors colorCssValue() in
     * web/assets/js/app/color-picker.js, if these two ever disagree, a chip
     * renders one color on the server and another after a client re-render.
     */
    public function testCssColorResolvesTokensAndPassesHexThrough(): void
    {
        self::assertSame('var(--style-violet)', TitleTag::cssColor('style-violet'));
        self::assertSame('#7c3aed', TitleTag::cssColor('#7c3aed'));
        self::assertSame('aquamarine', TitleTag::cssColor('Aquamarine'));
        self::assertNull(TitleTag::cssColor('notacolor'));
        self::assertNull(TitleTag::cssColor('#f00;color:red'));
        self::assertNull(TitleTag::cssColor(null));
        self::assertNull(TitleTag::cssColor(''));
        self::assertNull(TitleTag::cssColor('   '));

        $tag = $this->service->save(null, 'Rescan', '', 'style-red')->getValue();
        self::assertSame('var(--style-red)', $tag->colorCssValue());

        // Every palette entry must resolve to a variable, never to a raw string
        // that would land verbatim in a style attribute.
        foreach (TitleTag::COLOR_TOKENS as $palette) {
            self::assertSame('var(--' . $palette . ')', TitleTag::cssColor($palette));
        }
    }

    public function testReplacingManualOwnershipPreservesRuleAndIntegrationSources(): void
    {
        $tag = $this->createTag('Anime');
        $this->insertAssignment(1, $tag->id, 'rule', 'rule-7');
        $this->insertAssignment(1, $tag->id, 'integration', 'plex-label');

        $manual = $this->service->saveManualForTitle(1, [$tag->id]);
        self::assertTrue($manual->isSuccess(), $manual->getMessage());
        $effective = $this->assignments->listEffectiveForTitle(1)->getValue();
        self::assertCount(1, $effective);
        self::assertTrue($effective[0]->hasManualAssignment);
        self::assertEqualsCanonicalizing(
            ['rule:rule-7', 'integration:plex-label', 'manual:manual'],
            $effective[0]->sources,
        );

        $cleared = $this->service->saveManualForTitle(1, []);
        self::assertTrue($cleared->isSuccess(), $cleared->getMessage());
        $remaining = $this->assignments->listEffectiveForTitle(1)->getValue();
        self::assertCount(1, $remaining);
        self::assertFalse($remaining[0]->hasManualAssignment);
        self::assertEqualsCanonicalizing(
            ['rule:rule-7', 'integration:plex-label'],
            $remaining[0]->sources,
        );
    }

    public function testMergeDeduplicatesOverlappingProvenanceRowsTransactionally(): void
    {
        $source = $this->createTag('Source');
        $target = $this->createTag('Target');
        $this->insertAssignment(1, $source->id, 'rule', 'shared');
        $this->insertAssignment(1, $target->id, 'rule', 'shared');
        $this->insertAssignment(2, $source->id, 'manual', 'manual');

        $merged = $this->service->merge($source->id, $target->id);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
        self::assertNull($this->tags->findById($source->id)->getValue());
        self::assertSame(
            2,
            (int) $this->db->querySingle(
                'SELECT COUNT(*) FROM media_title_tags WHERE tag_id = ' . $target->id,
            ),
        );
    }

    /**
     *  A path-nav pin names a tag by the same stable key a saved filter preset does,
     * so the merge moves it rather than dropping it. Merging "anime" into "animation"
     * otherwise silently unpins the tag the user cared about, and the only sign is a
     * shorter list the next time the panel opens.
     */
    public function testMergeRepointsAPathNavPinAtTheTargetTag(): void
    {
        $source = $this->createTag('Source');
        $target = $this->createTag('Target');
        self::assertTrue($this->pins->persistTagPins(['kept', $source->tagKey])->isSuccess());

        $merged = $this->service->merge($source->id, $target->id);

        self::assertTrue($merged->isSuccess(), $merged->getMessage());
        self::assertSame(['kept', $target->tagKey], $this->pins->loadTagPins());
    }

    /** Merging into a tag that is already pinned leaves one pin, not two. */
    public function testMergeDoesNotPinTheTargetTwice(): void
    {
        $source = $this->createTag('Source');
        $target = $this->createTag('Target');
        self::assertTrue(
            $this->pins->persistTagPins([$target->tagKey, $source->tagKey])->isSuccess(),
        );

        self::assertTrue($this->service->merge($source->id, $target->id)->isSuccess());

        self::assertSame([$target->tagKey], $this->pins->loadTagPins());
    }

    /** A merge of a tag nobody pinned leaves the pins alone. */
    public function testMergeLeavesUnrelatedPinsAlone(): void
    {
        $source = $this->createTag('Source');
        $target = $this->createTag('Target');
        self::assertTrue($this->pins->persistTagPins(['kept'])->isSuccess());

        self::assertTrue($this->service->merge($source->id, $target->id)->isSuccess());

        self::assertSame(['kept'], $this->pins->loadTagPins());
    }

    public function testMergeRewritesSavedFiltersStylesAndWorkspaceReferences(): void
    {
        $source = $this->createTag('Source');
        $target = $this->createTag('Target');
        $filter = $this->presets->saveFilterPreset('Source filter', [[
            'id' => 'filter-rule',
            'source' => 'title',
            'field' => 'title_tags',
            'operator' => 'has_all',
            'values' => [$source->tagKey, $target->tagKey],
            'enabled' => true,
        ]]);
        self::assertTrue($filter->isSuccess(), $filter->getMessage());
        $style = $this->presets->saveStylePreset('Source style', [
            'version' => 1,
            'styles' => [[
                'id' => 'style-rule',
                'columns' => [['source' => 'title', 'field' => 'title_tags']],
                'operator' => 'has_any',
                'values' => [$source->tagKey],
                'enabled' => true,
                'decoration' => [],
            ]],
        ]);
        self::assertTrue($style->isSuccess(), $style->getMessage());
        $workspace = $this->presets->saveTagWorkspace(
            'Source workspace',
            $source->tagKey,
            null,
            [],
            'flat',
        );
        self::assertTrue($workspace->isSuccess(), $workspace->getMessage());

        $merged = $this->service->merge($source->id, $target->id);

        self::assertTrue($merged->isSuccess(), $merged->getMessage());
        self::assertStringContainsString('3 saved preset reference(s)', $merged->getMessage());
        $sourceReferences = $this->presets->countTitleTagReferences($source->tagKey);
        self::assertTrue($sourceReferences->isSuccess(), $sourceReferences->getMessage());
        self::assertSame(0, $sourceReferences->getValue());
        $targetReferences = $this->presets->countTitleTagReferences($target->tagKey);
        self::assertTrue($targetReferences->isSuccess(), $targetReferences->getMessage());
        self::assertSame(3, $targetReferences->getValue());

        $filterRows = $this->presets->getFilterPresets();
        self::assertTrue($filterRows->isSuccess(), $filterRows->getMessage());
        $savedPresets = $filterRows->getValue()['presets'] ?? null;
        self::assertIsArray($savedPresets);
        $savedFilter = $savedPresets[0] ?? null;
        self::assertInstanceOf(UiPreset::class, $savedFilter);
        $savedRule = $savedFilter->filterRules()[0] ?? null;
        self::assertIsArray($savedRule);
        self::assertSame([$target->tagKey], $savedRule['values'] ?? null);

        $workspaceRows = $this->presets->getTagWorkspaces();
        self::assertTrue($workspaceRows->isSuccess(), $workspaceRows->getMessage());
        $savedWorkspace = $workspaceRows->getValue()[0] ?? null;
        self::assertInstanceOf(UiPreset::class, $savedWorkspace);
        self::assertSame($target->tagKey, $savedWorkspace->config['tag_key'] ?? null);
    }

    public function testFilterResolutionKeepsStableKeysAndSeparatesUnknownKeys(): void
    {
        $tag = $this->createTag('Anime');
        $servarrLookups = self::createStub(MediaManagerLookupRepository::class);
        $servarrLookups->method('loadTagMapsByType')->willReturn(Result::successWithArray([]));
        $servarrLookups->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray([]));
        $servarrLookups->method('loadConnectionTypeMap')->willReturn(Result::successWithArray([]));
        $resolver = new MediaFilterRuleResolver(
            $servarrLookups,
            self::createStub(LoggerInterface::class),
            $this->extensionGroups(),
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
            $this->tags,
        );

        $rules = $resolver->resolveFilterRulesWithErrorsFromContext([
            'filter_presets' => [],
            'resolved_filter_preset_id' => MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
            'temp_filter_rules' => [[
                'source' => 'title',
                'field' => 'title_tags',
                'operator' => 'has_all',
                'values' => [$tag->tagKey, 'missing-key', $tag->tagKey],
                'enabled' => true,
            ]],
        ])['rules'];

        self::assertCount(1, $rules);
        self::assertSame([$tag->tagKey, 'missing-key'], $rules[0]['values']);
        self::assertSame(
            ['tag_ids' => [$tag->id], 'unresolved' => ['missing-key']],
            $rules[0]['resolved_lookup'],
        );
    }

    /**
     * A merge whose source tag carries an outbound mapping with a queued push.
     *
     * The mapping moves to the target tag whole and keeps its id. Its queued pushes
     * were owed against the source tag, so they go, and the difference pass queues what
     * the target owes.
     */
    public function testAMergeSucceedsWhileTheSourceTagsMappingStillHasAQueuedPush(): void
    {
        $now = '2026-07-29 00:00:00';
        $source = $this->createTag('Source');
        $target = $this->createTag('Target');
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, address, port, api_key, created_at, updated_at)
             VALUES (1, 'sonarr', 'Sonarr', 'sonarr', 1, NULL, 'localhost', 1, 'test', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, enabled, created_at, updated_at)
             VALUES (7, 'outbound', 1, '208', 'source', {$source->id}, 1, '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_owed_pushes (mapping_id, media_title_id, operation, available_at, created_at, updated_at)
             VALUES (7, 1, 'add', '{$now}', '{$now}', '{$now}')",
        ));

        $merged = $this->service->merge($source->id, $target->id);

        self::assertTrue($merged->isSuccess(), $merged->getMessage());
        self::assertNull($this->tags->findById($source->id)->getValue());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_owed_pushes'));
        // The mapping itself is carried over to the surviving tag, so the reconcile's
        // difference pass queues whatever it still owes.
        self::assertSame(
            1,
            (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_mappings WHERE tag_id = ' . $target->id),
        );
    }

    public function testAMergeMovesFormerLinks(): void
    {
        $now = '2026-07-29 00:00:00';
        $source = $this->createTag('Source');
        $target = $this->createTag('Target');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'radarr-main', 'Radarr Main', 'radarr')"));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at) VALUES
                (3, 'source', {$source->id}, '{$now}')",
        ));

        self::assertTrue($this->service->merge($source->id, $target->id)->isSuccess());

        self::assertSame(
            'source:' . $target->id,
            $this->db->querySingle("SELECT group_concat(remote_name || ':' || tag_id) FROM tag_former_links"),
        );
    }

    /** A manual edit sends additions and removals after the last file is soft-deleted. */
    public function testManualReplacementPushesTheWholeSelectionAfterSoftDeletion(): void
    {
        $previous = $this->createTag('Previous');
        $selected = $this->createTag('Selected');
        $this->seedPushMapping($previous->id, 1);
        $this->seedPushMapping($selected->id, 2);
        $this->insertAssignment(1, $previous->id, 'manual', 'manual');
        self::assertTrue($this->db->exec("UPDATE media_files SET deleted_at = '2026-10-01' WHERE id = 100"));

        $result = $this->service->saveManualForTitle(1, [$selected->id]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue());
        self::assertSame([
            ['operation' => 'remove', 'tag' => '1', 'title_ids' => [1], 'connection_id' => 1],
            ['operation' => 'add', 'tag' => '2', 'title_ids' => [1], 'connection_id' => 1],
        ], $this->gateway->applied);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_owed_pushes'));
        self::assertSame('[2]', $this->db->querySingle('SELECT tags_json FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** A refused enqueue restores the manual selection and sends nothing. */
    public function testARefusedPushEnqueueRollsBackTheManualReplacement(): void
    {
        $previous = $this->createTag('Previous');
        $selected = $this->createTag('Selected');
        $this->seedPushMapping($selected->id, 2);
        $this->insertAssignment(1, $previous->id, 'manual', 'manual');
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse_push BEFORE INSERT ON tag_owed_pushes
            BEGIN SELECT RAISE(ABORT, 'push refused'); END"));

        $result = $this->service->saveManualForTitle(1, [$selected->id]);

        self::assertTrue($result->isFailure());
        self::assertSame(\App\Core\Models\ResultSubtype::DatabaseFailure, $result->getSubtype());
        self::assertSame($previous->id, $this->db->querySingle("SELECT tag_id FROM media_title_tags WHERE media_title_id = 1 AND source_kind = 'manual'"));
        self::assertSame([], $this->gateway->applied);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_owed_pushes'));
    }

    /** A remote refusal preserves the committed selection and its queued intent. */
    public function testARemoteRefusalDoesNotUndoTheCommittedAssignment(): void
    {
        $selected = $this->createTag('Selected');
        $this->seedPushMapping($selected->id, 2);
        $this->gateway->refuseTitleIds = [1];

        $result = $this->service->saveManualForTitle(1, [$selected->id]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue());
        self::assertSame($selected->id, $this->db->querySingle("SELECT tag_id FROM media_title_tags WHERE media_title_id = 1 AND source_kind = 'manual'"));
        self::assertSame(1, $this->db->querySingle('SELECT attempts FROM tag_owed_pushes WHERE media_title_id = 1'));
        self::assertSame('add', $this->db->querySingle('SELECT operation FROM tag_owed_pushes WHERE media_title_id = 1'));
        self::assertCount(1, $this->gateway->applied);
    }

    /** Builds an outbound link and a reachable title over the test database. */
    private function seedPushMapping(int $tagId, int $mappingId): void
    {
        self::assertTrue($this->db->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type)
            VALUES (1, 'sonarr', 'Sonarr', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT OR IGNORE INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, tags_json, created_at, updated_at)
            VALUES (1, 1, 'sonarr', '1', '[1]', '2026-01-01', '2026-01-01')"));
        self::assertTrue($this->db->exec("INSERT INTO tag_mappings
            (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES ({$mappingId}, 'outbound', 1, '{$mappingId}', 'Remote {$mappingId}', {$tagId}, '2026-01-01', '2026-01-01')"));
    }

    private function createTag(string $label): TitleTag
    {
        $result = $this->service->save(null, $label);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $result->getValue();
    }

    private function seedTitle(int $titleId, int $itemId, int $fileId, string $path): void
    {
        $now = '2026-07-29 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles
                (id, title, title_path, kind, created_at, updated_at)
             VALUES
                ({$titleId}, 'Title {$titleId}', '/media/title-{$titleId}', 'movie', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_items
                (id, media_title_id, created_at, updated_at)
             VALUES
                ({$itemId}, {$titleId}, '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_files
                (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES
                ({$fileId}, {$itemId}, '{$path}', '{$fileId}.mkv', 'mkv', 1, 1, '{$now}')",
        ));
    }

    /**
     * The chip tooltip used to read "Rule: 4" and "Integration: mapping:7". Row
     * ids nothing in the UI shows and nobody can look up. The names are resolved
     * in SQL so the lane, the tooltip and the editor's locked tokens all say the
     * same thing without three lookups.
     */
    public function testAssignmentSourcesResolveToNamesRatherThanRowIds(): void
    {
        $now = '2026-07-29 00:00:00';
        $tag = $this->createTag('Anime');
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json, created_at, updated_at)
             VALUES (4, 'rule', 'Anime titles', 'anime titles', 1, '{}', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr')"));
        self::assertTrue($this->db->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id) VALUES (208, 'sonarr', 'anime', 1)",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name,
                                       tag_id, enabled, created_at, updated_at)
             VALUES (7, 'inbound', 1, '208', '', {$tag->id}, 1, '{$now}', '{$now}')",
        ));

        $this->insertAssignment(1, $tag->id, 'rule', '4');
        $this->insertAssignment(1, $tag->id, 'integration', 'mapping:7');
        self::assertTrue($this->service->saveManualForTitle(1, [$tag->id])->isSuccess());

        $effective = $this->assignments->listEffectiveForTitle(1)->getValue();
        self::assertCount(1, $effective);
        self::assertEqualsCanonicalizing(
            ['Rule: Anime titles', 'Sonarr: anime', 'Manual'],
            $effective[0]->sourceLabels,
        );
    }

    /**
     * A rule deleted after it assigned the tag resolves to nothing. The label then
     * falls back to the raw key rather than to blank. An assignment that plainly
     * has an owner must not read as having none.
     */
    public function testADeletedRuleFallsBackToItsRawKey(): void
    {
        $tag = $this->createTag('Anime');
        $this->insertAssignment(1, $tag->id, 'rule', '99');

        $effective = $this->assignments->listEffectiveForTitle(1)->getValue();

        self::assertSame(['rule:99'], $effective[0]->sourceLabels);
    }

    /** A rejected insert rolls back removal of the title's previous manual selection. */
    public function testRejectedAssignmentRestoresThePreviousManualTag(): void
    {
        $previous = $this->createTag('Previous');
        $selected = $this->createTag('Selected');
        $this->insertAssignment(1, $previous->id, 'manual', 'manual');
        $this->db->exec("CREATE TRIGGER refuse_assignment BEFORE INSERT ON media_title_tags BEGIN SELECT RAISE(ABORT, 'assignment refused'); END");

        $result = $this->service->saveManualForTitle(1, [$selected->id]);
        self::assertTrue($result->isFailure());
        self::assertSame($previous->id, $this->db->querySingle("SELECT tag_id FROM media_title_tags WHERE media_title_id = 1 AND source_kind = 'manual'"));
    }

    /** A title keeps its manual tags when its last file is soft-deleted. */
    public function testManualAssignmentAndRemovalAfterTheLastFileIsSoftDeleted(): void
    {
        $tag = $this->createTag('Retained');
        $this->insertAssignment(1, $tag->id, 'rule', '99');
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-10-01 00:00:00' WHERE id = 100");

        $assigned = $this->service->saveManualForTitle(1, [$tag->id]);
        self::assertTrue($assigned->isSuccess(), $assigned->getMessage());
        self::assertSame(1, $assigned->getValue());
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM media_title_tags WHERE media_title_id = 1 AND source_kind = 'manual'"));

        $removed = $this->service->saveManualForTitle(1, []);
        self::assertTrue($removed->isSuccess(), $removed->getMessage());
        self::assertSame(1, $removed->getValue());
        self::assertSame('rule:99', $this->db->querySingle("SELECT source_kind || ':' || source_key FROM media_title_tags WHERE media_title_id = 1"));
    }

    /** Stale title selections cannot insert an assignment after identity is purged. */
    public function testPurgedTitleAssignmentAndRemovalAreNoOps(): void
    {
        $tag = $this->createTag('Retained');
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (3, '/purged', 'movie', '2026-01-01', '2026-01-01')");
        $this->db->exec('DELETE FROM media_titles WHERE id = 3');

        foreach (['add', 'remove', 'replace', 'clear'] as $operation) {
            $result = $this->assignments->applyManualOperation([3], [$tag->id], $operation);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame(0, $result->getValue());
        }
        $result = $this->service->saveManualForTitle(3, [$tag->id]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'));
    }

    /** Assignment tooltips use a remote rename and retain a name after catalog deletion. */
    public function testIntegrationSourceUsesRenamedCatalogThenMappingThenRawOwner(): void
    {
        $tag = $this->createTag('Retained');
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr')");
        $this->db->exec("INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id) VALUES ('7', 'sonarr', 'Renamed|Tag', 1)");
        $this->db->exec("INSERT INTO tag_mappings (id, direction, connection_id, remote_key, remote_name, tag_id, created_at, updated_at)
            VALUES (7, 'inbound', 1, '7', 'Original', {$tag->id}, '2026-01-01', '2026-01-01')");
        $this->insertAssignment(1, $tag->id, 'integration', 'mapping:7');

        foreach (['Sonarr: Renamed Tag', 'Sonarr: Original', 'integration:mapping:7'] as $index => $label) {
            $result = $this->assignments->listEffectiveForTitle(1);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame([$label], $result->getValue()[0]->sourceLabels);
            if ($index === 0) {
                $this->db->exec('DELETE FROM mediamanager_tags WHERE connection_id = 1');
            } elseif ($index === 1) {
                $this->db->exec('DELETE FROM tag_mappings WHERE id = 7');
            }
        }
    }

    private function insertAssignment(int $titleId, int $tagId, string $sourceType, string $sourceKey): void
    {
        $now = '2026-07-29 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags
                (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
             VALUES
                ({$titleId}, {$tagId}, '{$sourceType}', '{$sourceKey}', '{$now}', '{$now}')",
        ));
    }
}
