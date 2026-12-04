<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions\OpeningRules;

use App\Library\Extensions\OpeningRules\OpeningChoice;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Library\Extensions\OpeningRules\OpeningRule;
use PHPUnit\Framework\TestCase;

final class OpeningRuleTest extends TestCase
{
    public function testIsEverythingElse(): void
    {
        $rule = new OpeningRule(OpeningRule::EVERYTHING_ELSE, OpeningRule::EVERYTHING_ELSE, OpeningChoice::validated(OpeningChoiceKind::DefaultApp)->getValue());
        $other = new OpeningRule('r1', 'video', OpeningChoice::validated(OpeningChoiceKind::Preview)->getValue());

        self::assertTrue($rule->isEverythingElse());
        self::assertFalse($other->isEverythingElse());
    }

    public function testFromArrayReturnsNullWithNoId(): void
    {
        self::assertNull(OpeningRule::fromArray(['group' => 'video', 'choice' => ['kind' => 'preview']]));
    }

    public function testFromArrayReturnsNullWithNoGroup(): void
    {
        self::assertNull(OpeningRule::fromArray(['id' => 'r1', 'choice' => ['kind' => 'preview']]));
    }

    public function testFromArrayDefaultsAMissingChoice(): void
    {
        $rule = OpeningRule::fromArray(['id' => 'r1', 'group' => 'video']);

        self::assertNotNull($rule);
        self::assertSame(OpeningChoiceKind::DefaultApp, $rule->choice->kind);
    }

    public function testFromArrayRoundTripsThroughToArray(): void
    {
        $rule = new OpeningRule('r1', 'video', OpeningChoice::validated(OpeningChoiceKind::DefaultApp, browserFallback: OpeningChoiceKind::Preview)->getValue());

        self::assertEquals($rule, OpeningRule::fromArray($rule->toArray()));
    }

    public function testFromArrayIgnoresANonArrayRow(): void
    {
        self::assertNull(OpeningRule::fromArray([]));
    }
}
