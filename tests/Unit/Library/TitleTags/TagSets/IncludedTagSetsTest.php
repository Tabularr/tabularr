<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\TagSets;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\Library\TitleTags\TagSets\TagSetGroup;
use App\Library\TitleTags\TagSets\TagSetTag;
use App\Web\Repositories\StarterRuleRepository;
use PHPUnit\Framework\TestCase;

/**
 * Every tag set that comes with the app reads as a stranger's would, so none is left out, and the
 * Starter Rules set holds the twelve starters in four groups, each with an ID of its own that a
 * set's file does not carry.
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

    /**
     * Each starter rule has an ID of its own in the shipped file, which a saved copy's record names, so a
     * copy follows its starter through a rename. The ID is read before the name, and a starter with no ID
     * or with the ID of another starter fails here rather than leave a copy following nothing.
     */
    public function testEveryStarterRuleHasAnIdOfItsOwn(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 5) . '/' . IncludedTagSets::FOLDER . '/' . StarterRuleRepository::SET . '.json');
        self::assertIsString($raw);
        $rules = Cast::toList(Cast::toStringKeyedArray(Cast::toStringKeyedArray(Json::decodeValue($raw, $error))['config'] ?? [])['rules'] ?? []);
        self::assertNull($error);
        self::assertCount(12, $rules);

        $ids = [];
        foreach ($rules as $position => $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            $id = $rule['id'] ?? null;
            self::assertIsString($id, 'Starter ' . ($position + 1) . ' has no ID.');
            self::assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $id, 'Starter ' . ($position + 1) . '\'s ID is not a key.');
            self::assertSame('id', array_key_first($rule), 'The ID stands before the name.');
            self::assertArrayNotHasKey($id, $ids, 'Two starters share the ID ' . $id . '.');
            $ids[$id] = Cast::toString($rule['name'] ?? null);
        }

        $listed = $this->starters()->listStarters();
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        $read = array_column($listed->getValue(), 'name', 'id');
        ksort($read);
        ksort($ids);
        self::assertSame($ids, $read, 'Each starter is listed by the ID its file gives it.');
    }

    /** The file of the set, which the preset website serves and Export writes, carries no rule ID, so every version reads it. */
    public function testTheFileOfTheSetCarriesNoRuleId(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 5) . '/' . IncludedTagSets::FOLDER . '/' . StarterRuleRepository::SET . '.json');
        self::assertIsString($raw);
        $file = IncludedTagSets::fileOf(Cast::toStringKeyedArray(Json::decodeValue($raw, $error)), '0.2.0');
        self::assertNull($error);

        $rules = Cast::toList(Cast::toStringKeyedArray($file['config'] ?? [])['rules'] ?? []);
        self::assertCount(12, $rules);
        self::assertTrue(array_all($rules, static fn(mixed $rule): bool => !array_key_exists('id', Cast::toStringKeyedArray($rule))));
        $read = new TagSetFileReader()->read(Json::encodeValue($file) ?? '');
        self::assertTrue($read->isSuccess(), $read->getMessage());
    }

    private function starters(): StarterRuleRepository
    {
        return new StarterRuleRepository($this->sets());
    }
}
