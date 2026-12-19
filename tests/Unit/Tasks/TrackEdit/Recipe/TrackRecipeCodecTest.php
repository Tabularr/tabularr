<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use PHPUnit\Framework\TestCase;

final class TrackRecipeCodecTest extends TestCase
{
    private const string RULE_ID = '11111111-1111-4111-8111-111111111111';

    public function testTheEmptyRecipeIsAVersionTwoRecipeWithEverySettingOnLeave(): void
    {
        $recipe = TrackRecipeCodec::emptyRecipe();

        self::assertSame(['version' => 2], $recipe);
        $parsed = $this->parser()->parse($recipe);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        self::assertEquals(TrackRecipeV2Factory::empty(), $parsed->getValue());
    }

    public function testNormalizeOptionsStoresTheCanonicalShapeAndIsIdempotent(): void
    {
        $options = [
            'skip_processed' => true,
            'file_time_limit_seconds' => 30,
            'track_recipe' => $this->recipeWithRule(self::RULE_ID),
        ];

        $first = TrackRecipeCodec::normalizeOptions($options, $this->parser());
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $encoded = $first->getValue();

        $second = TrackRecipeCodec::normalizeOptions($encoded, $this->parser());
        self::assertTrue($second->isSuccess());
        self::assertSame($encoded, $second->getValue());

        self::assertTrue($encoded['skip_processed']);
        self::assertSame(30, $encoded['file_time_limit_seconds']);
        $parsed = $this->parser()->parse($this->recipeWithRule(self::RULE_ID));
        self::assertTrue($parsed->isSuccess());
        self::assertSame($parsed->getValue()->toArray(), $encoded['track_recipe']);
    }

    public function testNormalizeDropsAFieldTheChosenModeDoesNotRead(): void
    {
        $result = TrackRecipeCodec::normalizeOptions(['track_recipe' => [
            'version' => 2,
            'audio' => ['keep' => ['mode' => 'leave', 'languages' => ['en']]],
        ]], $this->parser());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['mode' => 'leave'], $this->path($result->getValue(), 'track_recipe', 'audio', 'keep'));
    }

    public function testMissingRecipeStoresTheEmptyRecipe(): void
    {
        $result = TrackRecipeCodec::normalizeOptions([], $this->parser());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(TrackRecipeV2Factory::empty()->toArray(), $result->getValue()['track_recipe']);
    }

    public function testNormalizeCoercesScalarTypes(): void
    {
        $result = TrackRecipeCodec::normalizeOptions([
            'skip_processed' => '1',
            'file_time_limit_seconds' => '45',
            'track_recipe' => TrackRecipeCodec::emptyRecipe(),
        ], $this->parser());

        self::assertTrue($result->isSuccess());
        $value = $result->getValue();
        self::assertTrue($value['skip_processed']);
        self::assertSame(45, $value['file_time_limit_seconds']);
    }

    public function testUnknownOptionKeyIsRejected(): void
    {
        $result = TrackRecipeCodec::normalizeOptions(
            ['bogus' => 1, 'track_recipe' => TrackRecipeCodec::emptyRecipe()],
            $this->parser(),
        );
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(NameMark::fromStars('Unknown *Edit Tracks* option: bogus'), $result->getMessage());
    }

    public function testNegativeTimeoutIsRejected(): void
    {
        $result = TrackRecipeCodec::normalizeOptions(
            ['file_time_limit_seconds' => -1, 'track_recipe' => TrackRecipeCodec::emptyRecipe()],
            $this->parser(),
        );
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    public function testNonObjectRecipeIsRejected(): void
    {
        $result = TrackRecipeCodec::normalizeOptions(['track_recipe' => 'not-an-object'], $this->parser());
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('track_recipe must be an object.', $result->getCause()?->getMessage());
    }

    public function testAVersionOneRecipeIsRefused(): void
    {
        $result = TrackRecipeCodec::normalizeOptions(
            ['track_recipe' => ['version' => 1, 'change_steps' => []]],
            $this->parser(),
        );
        self::assertTrue($result->isFailure());
        self::assertSame('track_recipe.change_steps is not a known key.', $result->getCause()?->getMessage());
    }

    public function testRegenerateRuleIdsReplacesEveryIdButPreservesTheRest(): void
    {
        $recipe = $this->recipeWithRule(self::RULE_ID);

        $regenerated = TrackRecipeCodec::regenerateRuleIds($recipe);

        $id = $this->path($regenerated, 'custom_rules', 0, 'id');
        self::assertIsString($id);
        self::assertNotSame(self::RULE_ID, $id);
        self::assertSame($this->path($recipe, 'custom_rules', 0, 'edits'), $this->path($regenerated, 'custom_rules', 0, 'edits'));
        self::assertSame($recipe['audio'], $regenerated['audio']);
        self::assertTrue($this->parser()->parse($regenerated)->isSuccess());
    }

    public function testRegenerateRuleIdsLeavesARecipeWithoutRulesAsItIs(): void
    {
        self::assertSame(['version' => 2], TrackRecipeCodec::regenerateRuleIds(['version' => 2]));
    }

    public function testRegenerateRuleIdsProducesFreshUniqueIds(): void
    {
        $recipe = $this->recipeWithRule(self::RULE_ID);
        $a = $this->path(TrackRecipeCodec::regenerateRuleIds($recipe), 'custom_rules', 0, 'id');
        $b = $this->path(TrackRecipeCodec::regenerateRuleIds($recipe), 'custom_rules', 0, 'id');
        self::assertNotSame($a, $b);
    }

    /**
     * The version and variant nibbles are stamped over random bytes, so one id samples one
     * draw. Sixty-four draws take the chance of missing a wrong mask to 2^-64.
     */
    public function testEveryGeneratedIdIsAUuidV4WhateverTheRandomBytesWere(): void
    {
        $recipe = $this->recipeWithRule(self::RULE_ID);

        for ($draw = 0; $draw < 64; $draw++) {
            $id = $this->path(TrackRecipeCodec::regenerateRuleIds($recipe), 'custom_rules', 0, 'id');
            self::assertIsString($id);
            self::assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
                $id,
                'draw ' . $draw . ' produced ' . $id,
            );
        }
    }

    public function testObjectOrNullRejectsNonArrayAndListKeys(): void
    {
        self::assertNull(TrackRecipeCodec::objectOrNull('string'));
        self::assertNull(TrackRecipeCodec::objectOrNull([0 => 'a', 1 => 'b']));
        self::assertSame(['k' => 'v'], TrackRecipeCodec::objectOrNull(['k' => 'v']));
    }

    /** @return array<string, mixed> */
    private function recipeWithRule(string $id): array
    {
        return [
            'version' => 2,
            'audio' => ['default' => ['mode' => 'position', 'position' => 1]],
            'custom_rules' => [[
                'id' => $id,
                'enabled' => true,
                'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => []],
                'edits' => ['disposition' => 'remove'],
            ]],
        ];
    }

    /** Walks a decoded structure by keys, asserting each level is an array. */
    private function path(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    private function parser(): TrackRecipeV2Parser
    {
        return new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser());
    }
}
