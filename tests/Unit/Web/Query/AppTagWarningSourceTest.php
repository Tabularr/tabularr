<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Library\TitleTags\Remote\RemoteTagRole;
use App\Web\Query\AppTagWarningSource;
use PHPUnit\Framework\TestCase;

/** Checks the typed boundary for stored warning sources. */
final class AppTagWarningSourceTest extends TestCase
{
    public function testTheRowKeepsItsRuleNameAndRemovalFlag(): void
    {
        $source = AppTagWarningSource::fromRow(['role' => 'auto_tag_rule', 'name' => 'NOT X265', 'remove_automatically' => 1]);

        self::assertEquals(new AppTagWarningSource(RemoteTagRole::AutoTagRule, 'NOT X265', true), $source);
    }

    public function testAnUnnamedSettingHasNoRuleFlag(): void
    {
        self::assertEquals(new AppTagWarningSource(RemoteTagRole::DelayProfile, '', false), AppTagWarningSource::fromRow(['role' => 'delay_profile']));
        self::assertNull(AppTagWarningSource::fromRow(['role' => 'unknown']));
    }
}
