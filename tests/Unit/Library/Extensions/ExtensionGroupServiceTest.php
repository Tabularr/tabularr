<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions;

use App\Config\AppSettingsRepository;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroupService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class ExtensionGroupServiceTest extends TestCase
{
    private AppSettingsRepository&MockObject $appSettingsRepo;
    private VersionedCache&Stub $cache;
    private ResultHandler&Stub $resultHandler;
    private ExtensionGroupService $service;

    protected function setUp(): void
    {
        $this->appSettingsRepo = $this->createMock(AppSettingsRepository::class);
        $this->cache = self::createStub(VersionedCache::class);
        $this->cache->method('bump')->willReturn(Result::success());
        $this->cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader) => $loader(),
        );
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->service = new ExtensionGroupService($this->appSettingsRepo, $this->cache, $this->resultHandler);
    }

    public function testParseExtensionsKeepsZeroAndRemovesBlanks(): void
    {
        self::assertSame(['0', 'mkv'], $this->service->parseExtensions(', .0, MKV, 0, .,'));
    }

    // parseExtensions()

    public function testParseExtensionsSplitsCommaSeparatedList(): void
    {
        $result = $this->service->parseExtensions('mkv,mp4,avi');
        self::assertSame(['mkv', 'mp4', 'avi'], $result);
    }

    public function testParseExtensionsTrimsWhitespace(): void
    {
        $result = $this->service->parseExtensions(' mkv , mp4 , avi ');
        self::assertSame(['mkv', 'mp4', 'avi'], $result);
    }

    public function testParseExtensionsDeduplicates(): void
    {
        $result = $this->service->parseExtensions('mkv,mp4,mkv');
        self::assertSame(['mkv', 'mp4'], $result);
    }

    public function testParseExtensionsLowercases(): void
    {
        $result = $this->service->parseExtensions('MKV,MP4,Avi');
        self::assertSame(['mkv', 'mp4', 'avi'], $result);
    }

    public function testParseExtensionsDropsALeadingDot(): void
    {
        $result = $this->service->parseExtensions('.ASS, mkv, ..srt, .');
        self::assertSame(['ass', 'mkv', 'srt'], $result);
    }

    public function testParseExtensionsFiltersEmptyStrings(): void
    {
        $result = $this->service->parseExtensions('mkv,,mp4,');
        self::assertSame(['mkv', 'mp4'], $result);
    }

    public function testParseExtensionsEmptyInputReturnsEmptyArray(): void
    {
        $result = $this->service->parseExtensions('');
        self::assertSame([], $result);
    }

    // getMergedGroups() (no overrides)

    public function testGetMergedGroupsReturnsBuiltInWhenNoOverrides(): void
    {
        $this->appSettingsRepo->expects(self::atLeastOnce())->method('getByKey')
            ->with('extensions.groups')
            ->willReturn(Result::successWithArray(['value' => []]));

        $groups = $this->service->getMergedGroups();

        self::assertEquals(ExtensionGroupDefaults::BUILT_IN_GROUPS, $groups);
    }

    public function testGetMergedGroupsMergesOverridesOnTopOfBuiltIn(): void
    {
        $this->appSettingsRepo->expects(self::atLeastOnce())->method('getByKey')
            ->with('extensions.groups')
            ->willReturn(Result::successWithArray(['value' => ['video' => ['custom-ext']]]));

        $groups = $this->service->getMergedGroups();

        self::assertArrayHasKey('video', $groups);
        self::assertContains('custom-ext', $groups['video']);
    }

    public function testPanelCategoryOfReadsMergedGroupsNotFileTypeService(): void
    {
        $this->appSettingsRepo->expects(self::atLeastOnce())->method('getByKey')
            ->with('extensions.groups')
            ->willReturn(Result::successWithArray(['value' => ['video' => ['mkv']]]));

        self::assertSame('video', $this->service->panelCategoryOf('mkv'));
        self::assertNull($this->service->panelCategoryOf('mp4'), 'Removing mp4 from video must drop it from chips.');
        self::assertSame('audio', $this->service->panelCategoryOf('flac'));
        self::assertNull($this->service->panelCategoryOf('iso'));
    }

    // getOverrides() caching

    public function testGetOverridesCachesDbResult(): void
    {
        $this->appSettingsRepo->expects(self::atLeastOnce())->method('getByKey')
            ->with('extensions.groups')
            ->willReturn(Result::successWithArray(['value' => ['custom' => ['ext1', 'ext2']]]));

        $first = $this->service->getOverrides();
        $second = $this->service->getOverrides();

        self::assertSame($first, $second);
        self::assertArrayHasKey('custom', $first);
        self::assertSame(['ext1', 'ext2'], $first['custom']);
    }

    public function testGetOverridesReturnsEmptyArrayOnFailure(): void
    {
        $this->appSettingsRepo->method('getByKey')
            ->willReturn(Result::databaseFailure('DB error'));

        $overrides = $this->service->getOverrides();

        self::assertSame([], $overrides);
    }

    // createGroup() validation

    public function testCreateGroupFailsWithEmptyName(): void
    {
        $result = $this->service->createGroup('', 'mkv');
        // Assert the SUBTYPE + message, not bare isFailure(): the point is that the
        // NAME guard fired. A test satisfied by "any failure" passes when createGroup
        // dies for an unrelated reason (e.g. an unstubbed collaborator), masking a
        // broken guard.
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('name is required', $result->getMessage());
    }

    public function testCreateGroupFailsWithEmptyExtensions(): void
    {
        $result = $this->service->createGroup('my-group', '');
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('extension is required', $result->getMessage());
    }

    public function testCreateGroupFailsWhenNameConflictsWithBuiltIn(): void
    {
        // Built-in group "video" already exists. Return empty overrides
        $this->appSettingsRepo->method('getByKey')
            ->willReturn(Result::successWithArray(['value' => []]));

        $result = $this->service->createGroup('video', 'mkv');
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('already exists', $result->getMessage());
    }

    public function testCreateGroupSucceedsWithUniqueName(): void
    {
        // No existing overrides; name is unique
        $this->appSettingsRepo->method('getByKey')
            ->willReturn(Result::successWithArray(['value' => []]));

        // Assert the SIDE EFFECT, not just the status: the new group must actually be
        // persisted under the settings key with the parsed extension list. A test that
        // only checks isSuccess() would pass even if createGroup saved the wrong payload
        // (or an empty one).
        $saved = null;
        $this->appSettingsRepo->expects(self::once())->method('upsertJson')
            ->with('extensions.groups', self::callback(static function (array $payload) use (&$saved): bool {
                $saved = $payload;
                return true;
            }))
            ->willReturn(Result::success());

        $result = $this->service->createGroup('my-custom-group', 'mkv,mp4');

        self::assertTrue($result->isSuccess());
        self::assertIsArray($saved);
        self::assertSame(['mkv', 'mp4'], $saved['my-custom-group'] ?? null);
    }

    // updateGroup() validation

    public function testUpdateGroupFailsWithEmptyName(): void
    {
        $result = $this->service->updateGroup('', 'mkv');
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('name is required', $result->getMessage());
    }

    public function testUpdateGroupFailsWithEmptyExtensions(): void
    {
        $result = $this->service->updateGroup('video', '');
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('extension is required', $result->getMessage());
    }

    public function testUpdateGroupFailsWhenGroupNotFound(): void
    {
        // No overrides at all, "nonexistent" is not a built-in group
        $this->appSettingsRepo->method('getByKey')
            ->willReturn(Result::successWithArray(['value' => []]));

        $result = $this->service->updateGroup('nonexistent', 'mkv');
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not found', $result->getMessage());
    }

    public function testUpdateGroupSucceedsForBuiltInWithOverride(): void
    {
        // video is a built-in group, so it exists in merged view
        $this->appSettingsRepo->method('getByKey')
            ->willReturn(Result::successWithArray(['value' => []]));
        $this->appSettingsRepo->method('upsertJson')
            ->willReturn(Result::success());

        $result = $this->service->updateGroup('video', 'custom-ext');
        self::assertTrue($result->isSuccess());
    }

    // deleteGroup() validation

    public function testDeleteGroupFailsWhenGroupNotFound(): void
    {
        $this->appSettingsRepo->method('getByKey')
            ->willReturn(Result::successWithArray(['value' => []]));

        $result = $this->service->deleteGroup('nonexistent');
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('not found', $result->getMessage());
    }

    public function testDeleteGroupSucceedsForBuiltInGroup(): void
    {
        // video is a built-in group, so it exists in merged
        // We need upsertJson to save the overrides without the deleted entry
        $this->appSettingsRepo->method('getByKey')
            ->willReturn(Result::successWithArray(['value' => ['video' => ['override-ext']]]));
        $this->appSettingsRepo->method('upsertJson')
            ->willReturn(Result::success());

        $result = $this->service->deleteGroup('video');
        self::assertTrue($result->isSuccess());
    }

    // Cross-worker regression

    public function testCrossWorkerWriteVisibleAfterBeginRequest(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('PRAGMA journal_mode=WAL');
        // CacheVersionRepository reads/writes the cache_versions table (see
        // CacheSchema::ensure()); the app_settings-backed repos are mocked below.
        $db->exec('CREATE TABLE IF NOT EXISTS cache_versions (
            namespace  TEXT PRIMARY KEY,
            version    INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $versionRepo = new CacheVersionRepository($libraryDb, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        $cache = new VersionedCache($versionRepo, self::createStub(LoggerInterface::class), new DatabaseEpoch(sys_get_temp_dir() . '/versioned-cache-epoch-never-written'));
        $resultHandler = self::createStub(ResultHandler::class);

        $repoA = self::createStub(AppSettingsRepository::class);
        $repoA->method('getByKey')->willReturn(Result::successWithArray(['value' => []]));
        $repoA->method('upsertJson')->willReturn(Result::success());
        $serviceA = new ExtensionGroupService($repoA, $cache, $resultHandler);

        $repoB = self::createStub(AppSettingsRepository::class);
        $repoB->method('getByKey')->willReturn(Result::successWithArray([
            'value' => ['custom' => ['ext1', 'ext2']],
        ]));
        $serviceB = new ExtensionGroupService($repoB, $cache, $resultHandler);

        self::assertTrue($serviceA->createGroup('custom', 'ext1,ext2')->isSuccess());

        $cache->beginRequest();
        $overrides = $serviceB->getOverrides();
        self::assertArrayHasKey('custom', $overrides);
        self::assertSame(['ext1', 'ext2'], $overrides['custom']);
    }
}
