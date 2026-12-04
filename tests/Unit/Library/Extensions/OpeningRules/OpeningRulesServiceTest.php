<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions\OpeningRules;

use App\Config\AppSettingsRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Extensions\OpeningRules\OpeningChoice;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Library\Extensions\OpeningRules\OpeningRule;
use App\Library\Extensions\OpeningRules\OpeningRulesService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class OpeningRulesServiceTest extends TestCase
{
    private AppSettingsRepository&MockObject $appSettingsRepo;
    private ExtensionGroupService&Stub $extensionGroupService;
    private VersionedCache&Stub $cache;
    private ResultHandler&Stub $resultHandler;
    private LoggerInterface&MockObject $logger;
    private OpeningRulesService $service;

    protected function setUp(): void
    {
        $this->appSettingsRepo = $this->createMock(AppSettingsRepository::class);
        $this->extensionGroupService = self::createStub(ExtensionGroupService::class);
        $this->extensionGroupService->method('getMergedGroups')->willReturn(ExtensionGroupDefaults::BUILT_IN_GROUPS);
        $this->cache = self::createStub(VersionedCache::class);
        $this->cache->method('bump')->willReturn(Result::success());
        $this->cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader) => $loader(),
        );
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->service = new OpeningRulesService(
            $this->appSettingsRepo,
            $this->extensionGroupService,
            $this->cache,
            $this->resultHandler,
            $this->logger,
        );
    }

    private function choice(OpeningChoiceKind $kind, ?OpeningChoiceKind $fallback = null, string $userApp = ''): OpeningChoice
    {
        return OpeningChoice::validated($kind, $userApp, $fallback)->getValue();
    }

    // getRules()

    public function testGetRulesReturnsTheSeedWhenNothingIsStored(): void
    {
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => []]));

        $rules = $this->service->getRules();

        self::assertEquals(OpeningRulesService::seedRules(), $rules);
    }

    public function testGetRulesDecodesWhatWasStored(): void
    {
        $stored = [
            ['id' => 'r1', 'group' => 'video', 'choice' => ['kind' => 'preview']],
            ['id' => OpeningRule::EVERYTHING_ELSE, 'group' => OpeningRule::EVERYTHING_ELSE, 'choice' => ['kind' => 'default_app']],
        ];
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => $stored]));

        $rules = $this->service->getRules();

        self::assertCount(2, $rules);
        self::assertSame('video', $rules[0]->group);
        self::assertSame(OpeningChoiceKind::Preview, $rules[0]->choice->kind);
    }

    public function testGetRulesFallsBackToTheSeedAndWarnsWhenStoredRulesHaveNoEverythingElse(): void
    {
        $stored = [['id' => 'r1', 'group' => 'video', 'choice' => ['kind' => 'preview']]];
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => $stored]));

        $this->logger->expects(self::once())->method('warning');

        $rules = $this->service->getRules();

        self::assertEquals(OpeningRulesService::seedRules(), $rules);
    }

    public function testGetRulesKeepsEveryRuleWhenAGroupNoLongerExists(): void
    {
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => self::storedWithADeletedGroup()]));
        $this->logger->expects(self::never())->method('warning');

        $rules = $this->service->getRules();

        self::assertSame(['deleted-group', 'video', OpeningRule::EVERYTHING_ELSE], array_map(static fn(OpeningRule $rule): string => $rule->group, $rules));
    }

    public function testARuleWhoseGroupNoLongerExistsOpensNothingAndTheOthersKeepTheirs(): void
    {
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => self::storedWithADeletedGroup()]));

        $rows = $this->service->resolvedRows();

        self::assertFalse($rows[0]['group_exists']);
        self::assertSame([], $rows[0]['extensions']);
        self::assertTrue($rows[1]['group_exists']);
        self::assertSame(ExtensionGroupDefaults::BUILT_IN_GROUPS['video'], $rows[1]['extensions']);
        self::assertSame('r2', $this->service->resolveForExtension('mkv')->id);
    }

    public function testSaveRulesKeepsAStoredRuleWhoseGroupNoLongerExists(): void
    {
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => self::storedWithADeletedGroup()]));
        $this->appSettingsRepo->expects(self::once())->method('upsertJson')->willReturn(Result::success());

        $rules = $this->service->getRules();
        $moved = [$rules[1], $rules[0], $rules[2]];

        self::assertTrue($this->service->saveRules($moved)->isSuccess());
    }

    public function testSaveRulesRefusesToMoveAnotherRuleToAGroupThatNoLongerExists(): void
    {
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => self::storedWithADeletedGroup()]));
        $this->appSettingsRepo->expects(self::never())->method('upsertJson');

        $rules = $this->service->getRules();
        $changed = [$rules[0], new OpeningRule('r2', 'deleted-group', $rules[1]->choice), $rules[2]];

        self::assertTrue($this->service->saveRules($changed)->isInvalidArgumentFailure());
    }

    /** @return list<array<string, mixed>> */
    private static function storedWithADeletedGroup(): array
    {
        return [
            ['id' => 'r1', 'group' => 'deleted-group', 'choice' => ['kind' => 'preview']],
            ['id' => 'r2', 'group' => 'video', 'choice' => ['kind' => 'default_app', 'browser_fallback' => 'preview']],
            ['id' => OpeningRule::EVERYTHING_ELSE, 'group' => OpeningRule::EVERYTHING_ELSE, 'choice' => ['kind' => 'default_app']],
        ];
    }

    // resolvedRows()

    public function testResolvedRowsClaimsExtensionsInOrderAndTheLastRowIsEverythingElseWithNoExtensions(): void
    {
        $stored = [
            ['id' => 'r1', 'group' => 'video', 'choice' => ['kind' => 'preview']],
            ['id' => OpeningRule::EVERYTHING_ELSE, 'group' => OpeningRule::EVERYTHING_ELSE, 'choice' => ['kind' => 'default_app']],
        ];
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => $stored]));

        $rows = $this->service->resolvedRows();

        self::assertCount(2, $rows);
        self::assertSame(ExtensionGroupDefaults::BUILT_IN_GROUPS['video'], $rows[0]['extensions']);
        self::assertTrue($rows[1]['rule']->isEverythingElse());
        self::assertSame([], $rows[1]['extensions']);
    }

    public function testResolvedRowsDoesNotLetALaterRuleReclaimAnExtensionAnEarlierRuleAlreadyClaimed(): void
    {
        // Two rules both naming "video" is an odd but legal state the service does not
        // forbid; the second gets nothing, because the first already claimed every extension.
        $stored = [
            ['id' => 'r1', 'group' => 'video', 'choice' => ['kind' => 'preview']],
            ['id' => 'r2', 'group' => 'video', 'choice' => ['kind' => 'default_app']],
            ['id' => OpeningRule::EVERYTHING_ELSE, 'group' => OpeningRule::EVERYTHING_ELSE, 'choice' => ['kind' => 'default_app']],
        ];
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => $stored]));

        $rows = $this->service->resolvedRows();

        self::assertSame(ExtensionGroupDefaults::BUILT_IN_GROUPS['video'], $rows[0]['extensions']);
        self::assertSame([], $rows[0]['taken']);
        self::assertSame([], $rows[1]['extensions']);
        self::assertCount(count(ExtensionGroupDefaults::BUILT_IN_GROUPS['video']), $rows[1]['taken']);
        self::assertSame(['extension' => '3g2', 'group' => 'video'], $rows[1]['taken'][0]);
    }

    // resolveForExtension()

    public function testResolveForExtensionFindsTheFirstMatchingRule(): void
    {
        $stored = [
            ['id' => 'r1', 'group' => 'subtitle', 'choice' => ['kind' => 'subtitle_manager']],
            ['id' => OpeningRule::EVERYTHING_ELSE, 'group' => OpeningRule::EVERYTHING_ELSE, 'choice' => ['kind' => 'default_app']],
        ];
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => $stored]));

        $rule = $this->service->resolveForExtension('.SRT');

        self::assertSame('r1', $rule->id);
    }

    public function testResolveForExtensionFallsBackToEverythingElse(): void
    {
        $stored = [
            ['id' => 'r1', 'group' => 'video', 'choice' => ['kind' => 'preview']],
            ['id' => OpeningRule::EVERYTHING_ELSE, 'group' => OpeningRule::EVERYTHING_ELSE, 'choice' => ['kind' => 'default_app']],
        ];
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => $stored]));

        $rule = $this->service->resolveForExtension('exe');

        self::assertTrue($rule->isEverythingElse());
    }

    public function testResolveForExtensionDoesNotMatchAnExtensionAnEarlierRuleAlreadyClaimed(): void
    {
        $stored = [
            ['id' => 'r1', 'group' => 'video', 'choice' => ['kind' => 'preview']],
            ['id' => 'r2', 'group' => 'video', 'choice' => ['kind' => 'default_app']],
            ['id' => OpeningRule::EVERYTHING_ELSE, 'group' => OpeningRule::EVERYTHING_ELSE, 'choice' => ['kind' => 'default_app']],
        ];
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => $stored]));

        $rule = $this->service->resolveForExtension('mkv');

        self::assertSame('r1', $rule->id, 'The second video rule must never win once the first already claimed mkv.');
    }

    // saveRules()

    public function testSaveRulesFailsOnAnEmptyList(): void
    {
        $result = $this->service->saveRules([]);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('At least one rule', $result->getMessage());
    }

    public function testSaveRulesFailsWithNoEverythingElseRule(): void
    {
        $rules = [new OpeningRule('r1', 'video', $this->choice(OpeningChoiceKind::Preview))];

        $result = $this->service->saveRules($rules);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('exactly one "Everything Else"', $result->getMessage());
    }

    public function testSaveRulesFailsWhenEverythingElseIsNotLast(): void
    {
        $rules = [
            new OpeningRule(OpeningRule::EVERYTHING_ELSE, OpeningRule::EVERYTHING_ELSE, $this->choice(OpeningChoiceKind::DefaultApp)),
            new OpeningRule('r1', 'video', $this->choice(OpeningChoiceKind::Preview)),
        ];

        $result = $this->service->saveRules($rules);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('must be the last rule', $result->getMessage());
    }

    public function testSaveRulesFailsOnADuplicateId(): void
    {
        $rules = [
            new OpeningRule('r1', 'video', $this->choice(OpeningChoiceKind::Preview)),
            new OpeningRule('r1', 'audio', $this->choice(OpeningChoiceKind::Preview)),
            new OpeningRule(OpeningRule::EVERYTHING_ELSE, OpeningRule::EVERYTHING_ELSE, $this->choice(OpeningChoiceKind::DefaultApp)),
        ];

        $result = $this->service->saveRules($rules);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('used twice', $result->getMessage());
    }

    public function testSaveRulesFailsOnAnUnknownGroup(): void
    {
        $this->appSettingsRepo->method('getByKey')->willReturn(Result::successWithArray(['value' => []]));
        $rules = [
            new OpeningRule('r1', 'not-a-real-group', $this->choice(OpeningChoiceKind::Preview)),
            new OpeningRule(OpeningRule::EVERYTHING_ELSE, OpeningRule::EVERYTHING_ELSE, $this->choice(OpeningChoiceKind::DefaultApp)),
        ];

        $result = $this->service->saveRules($rules);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('does not exist', $result->getMessage());
    }

    public function testSaveRulesPersistsAndBumpsTheCacheOnSuccess(): void
    {
        $rules = [
            new OpeningRule('r1', 'video', $this->choice(OpeningChoiceKind::DefaultApp, OpeningChoiceKind::Preview)),
            new OpeningRule(OpeningRule::EVERYTHING_ELSE, OpeningRule::EVERYTHING_ELSE, $this->choice(OpeningChoiceKind::DefaultApp)),
        ];

        $saved = null;
        $this->appSettingsRepo->expects(self::once())->method('upsertJson')
            ->with('opening_rules', self::callback(static function (array $payload) use (&$saved): bool {
                $saved = $payload;
                return true;
            }))
            ->willReturn(Result::success());

        $result = $this->service->saveRules($rules);

        self::assertTrue($result->isSuccess());
        self::assertIsArray($saved);
        $firstRow = $saved[0];
        self::assertIsArray($firstRow);
        self::assertSame('r1', $firstRow['id'] ?? null);
        $choiceData = $firstRow['choice'];
        self::assertIsArray($choiceData);
        self::assertSame('preview', $choiceData['browser_fallback'] ?? null);
    }
}
