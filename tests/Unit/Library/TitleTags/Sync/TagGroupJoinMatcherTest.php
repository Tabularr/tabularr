<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Core\Utils\NameMark;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Sync\TagGroupJoinMatcher;
use PHPUnit\Framework\TestCase;

final class TagGroupJoinMatcherTest extends TestCase
{
    public function testTheFirstMatchingGroupInTheGivenOrderWins(): void
    {
        $matcher = TagGroupJoinMatcher::fromGroups([
            self::group(4, 'Request users', '[{"field":"name","operator":"ends_with","value":"-req"}]'),
            self::group(2, 'Release Groups', '[{"field":"name","operator":"starts_with","value":"-"}]'),
            self::group(9, 'Popular', '[{"field":"titles","operator":"more_than","value":1000}]'),
        ]);
        self::assertTrue($matcher->isSuccess());

        $both = $matcher->getValue()->groupFor('-bob-req', 3);
        $second = $matcher->getValue()->groupFor('-rawr', 188);
        $byTitles = $matcher->getValue()->groupFor('dont-dl-x265', 8375);
        $none = $matcher->getValue()->groupFor('nf', 12);

        self::assertTrue($both->isSuccess() && $second->isSuccess() && $byTitles->isSuccess() && $none->isSuccess());
        self::assertSame(4, $both->getValue()?->id);
        self::assertSame(2, $second->getValue()?->id);
        self::assertSame(9, $byTitles->getValue()?->id);
        self::assertNull($none->getValue());
    }

    public function testAGroupWithNoJoinFiltersTakesNoNewTags(): void
    {
        $matcher = TagGroupJoinMatcher::fromGroups([self::group(1, 'Kometa', '[]')]);
        self::assertTrue($matcher->isSuccess());

        $match = $matcher->getValue()->groupFor('kometa', 9);

        self::assertTrue($match->isSuccess());
        self::assertNull($match->getValue());
    }

    public function testAStoredInvalidFilterFailsNamingItsGroup(): void
    {
        $matcher = TagGroupJoinMatcher::fromGroups([
            self::group(1, 'Kometa', '[]'),
            self::group(2, 'Release Groups', '[{"field":"name","operator":"sounds_like","value":"-"}]'),
        ]);

        self::assertTrue($matcher->isFailure());
        self::assertSame(
            NameMark::fromStars('The group Release Groups has an invalid join filter. Filter 1 has an unsupported *Name* operator.'),
            $matcher->getMessage(),
        );
    }

    public function testANegativeTitleCountFails(): void
    {
        $matcher = TagGroupJoinMatcher::fromGroups([
            self::group(1, 'Release Groups', '[{"field":"name","operator":"starts_with","value":"-"}]'),
        ]);
        self::assertTrue($matcher->isSuccess());

        self::assertTrue($matcher->getValue()->groupFor('-rawr', -1)->isFailure());
    }

    private static function group(int $id, string $name, string $joinFiltersJson): TagGroup
    {
        return new TagGroup($id, $name, mb_strtolower($name), null, $id, $joinFiltersJson, '2026-09-27 00:00:00', '2026-09-27 00:00:00');
    }
}
