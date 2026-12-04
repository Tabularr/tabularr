<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\TagSets;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetGroup;
use App\Library\TitleTags\TagSets\TagSetTag;
use App\Web\Repositories\StarterRuleRepository;
use PHPUnit\Framework\TestCase;

/**
 * Every tag set that comes with the app reads as a stranger's would, so none is left out, and the
 * Starter Rules set holds the twelve starters in four groups.
 */
final class IncludedTagSetsTest extends TestCase
{
    private function sets(): IncludedTagSets
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('debug');

        return new IncludedTagSets($config, $logger);
    }

    public function testEveryIncludedSetReadsWithItsTemplateWords(): void
    {
        $listed = $this->sets()->list();

        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        $files = glob(dirname(__DIR__, 5) . '/' . IncludedTagSets::FOLDER . '/*.json');
        self::assertIsArray($files);
        self::assertCount(count($files), $listed->getValue(), 'A file the reader refuses is left out.');
        foreach ($listed->getValue() as $set) {
            self::assertNotSame('', $set['category'], $set['id']);
            self::assertNotSame('', $set['description'], $set['id']);
            self::assertNotSame([], $set['keywords'], $set['id']);
        }
    }

    public function testTheStarterRulesSetHoldsTwelveRulesInFourGroups(): void
    {
        $found = $this->sets()->find(StarterRuleRepository::SET);

        self::assertTrue($found->isSuccess(), $found->getMessage());
        $set = $found->getValue()['set'] ?? null;
        self::assertNotNull($set);
        self::assertSame('Starter Rules', $set->name);
        self::assertSame(['Video', 'Audio', 'Subtitles', 'Library'], array_map(static fn(TagSetGroup $group): string => $group->name, $set->groups));
        self::assertCount(12, $set->rules);
        self::assertCount(12, $set->tags);
        self::assertTrue(array_all($set->tags, static fn(TagSetTag $tag): bool => $tag->group !== null && $tag->color !== null && $tag->icon !== null));
        self::assertSame(['Commentary'], array_values(array_map(static fn(TagSetTag $tag): string => $tag->label, array_filter($set->tags, static fn(TagSetTag $tag): bool => !$tag->showInMediaPanel))));
    }
}
