<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Contracts;

use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\FixtureSampler;

/**
 * {@see FixtureSampler} decides what a committed recording keeps. Two properties matter and
 * they pull in opposite directions:
 *
 *  - it must make a library-sized payload small enough to commit and read;
 *  - it must not delete the evidence. Object keys survive whether or not this app reads
 *    them, because a field the app ignores today is exactly the field a product upgrade
 *    will stop sending tomorrow.
 */
final class FixtureSamplerTest extends TestCase
{
    public function testAListIsCutToTheConfiguredLengthAndItsOriginalSizeIsReported(): void
    {
        $sampler = new FixtureSampler(maxListItems: 2);

        $sampled = $sampler->sample([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]]);

        self::assertSame([['id' => 1], ['id' => 2]], $sampled->value);
        self::assertSame(['/' => 4], $sampled->trimmed, 'The original length is what a pagination assertion needs.');
    }

    public function testAListShortEnoughToKeepIsNotReportedAsTrimmed(): void
    {
        $sampled = (new FixtureSampler(maxListItems: 3))->sample([1, 2, 3]);

        self::assertSame([1, 2, 3], $sampled->value);
        self::assertSame([], $sampled->trimmed);
    }

    /**
     * Nested lists are cut too. An item's `MediaStreams` or `customFormats` is where the
     * bulk of a payload actually lives. And each cut is reported at its own JSON pointer.
     */
    public function testNestedListsAreCutAndReportedAtTheirOwnPointer(): void
    {
        $sampler = new FixtureSampler(maxListItems: 2);

        $sampled = $sampler->sample(['Items' => [
            ['formats' => ['a', 'b', 'c']],
            ['formats' => ['d']],
            ['formats' => ['e']],
        ]]);

        self::assertSame(
            ['Items' => [['formats' => ['a', 'b']], ['formats' => ['d']]]],
            $sampled->value,
        );
        self::assertSame(['/Items' => 3, '/Items/0/formats' => 3], $sampled->trimmed);
    }

    /**
     *  A list INSIDE a list can be cut harder than the outer one.
     *
     * The pages the `Fields=` contract is measured on need 25 items, so that "the server
     * delivered this field" is measured rather than drawn from three. What is NOT being
     * measured is how many chapters or media streams an item has. And keeping 25 of each
     * of those turned one recording into 481 KB of JSON nobody was going to read.
     */
    public function testAListInsideAListTakesItsOwnTighterCap(): void
    {
        $sampler = new FixtureSampler(maxListItems: 4, maxStringLength: 400, maxNestedListItems: 1);

        $sampled = $sampler->sample(['Items' => [
            ['chapters' => ['a', 'b', 'c']],
            ['chapters' => ['d', 'e']],
            ['chapters' => ['f']],
        ]]);

        self::assertSame(
            ['Items' => [['chapters' => ['a']], ['chapters' => ['d']], ['chapters' => ['f']]]],
            $sampled->value,
            'Three items survive the outer cap of four; each keeps one chapter.',
        );
        self::assertSame(['/Items/0/chapters' => 3, '/Items/1/chapters' => 2], $sampled->trimmed);
    }

    /**
     * Left unset, a nested list is capped exactly like a top-level one. The behavior every
     * other recording relies on.
     */
    public function testWithoutANestedCapEveryListIsTreatedAlike(): void
    {
        $sampled = (new FixtureSampler(maxListItems: 2))->sample(['Items' => [
            ['tags' => ['a', 'b', 'c']],
        ]]);

        self::assertSame(['Items' => [['tags' => ['a', 'b']]]], $sampled->value);
    }

    /**
     *  Object keys are never dropped, however many there are. The value of a recording is
     * that it carries every field the server sends. Including the ones this app does not
     * read, which are the ones a shape change is noticed through.
     */
    public function testObjectKeysAreAllKeptHoweverManyThereAre(): void
    {
        $item = [];
        foreach (range(1, 40) as $index) {
            $item['field' . $index] = $index;
        }

        $sampled = (new FixtureSampler(maxListItems: 2))->sample($item);

        self::assertSame($item, $sampled->value);
        self::assertSame([], $sampled->trimmed);
    }

    public function testLongFreeTextIsTruncatedWithAMarkerRatherThanDropped(): void
    {
        $sampler = new FixtureSampler(maxListItems: 3, maxStringLength: 10);

        $sampled = $sampler->sample(['overview' => 'abcdefghijklmnop']);

        self::assertSame(['overview' => 'abcdefghij…'], $sampled->value);
    }

    public function testAStringAtTheLimitIsLeftAlone(): void
    {
        $sampled = (new FixtureSampler(maxListItems: 3, maxStringLength: 10))->sample('abcdefghij');

        self::assertSame('abcdefghij', $sampled->value);
    }

    /**
     * Truncation counts characters, not bytes. Cutting a multi-byte character in half
     * would produce a file that is not valid UTF-8.
     */
    public function testTruncationCountsCharactersSoMultiByteTextStaysValid(): void
    {
        $sampled = (new FixtureSampler(maxListItems: 3, maxStringLength: 3))->sample('日本語テスト');

        self::assertSame('日本語…', $sampled->value);
    }

    public function testScalarsOtherThanStringsPassThroughUntouched(): void
    {
        $sampled = (new FixtureSampler())->sample(['size' => 1_890_973_252, 'ok' => false, 'nothing' => null]);

        self::assertSame(['size' => 1_890_973_252, 'ok' => false, 'nothing' => null], $sampled->value);
    }

    /**
     * A map is a map after sampling: re-indexing a string-keyed array to a list would turn
     * every object in the payload into an array and break every reader.
     */
    public function testAMapKeepsItsKeysRatherThanBecomingAList(): void
    {
        $sampled = (new FixtureSampler(maxListItems: 1))->sample(['b' => 2, 'a' => 1, 'c' => 3]);

        self::assertSame(['b' => 2, 'a' => 1, 'c' => 3], $sampled->value);
    }
}
