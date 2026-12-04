<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Library\TitleTags\Remote\RemoteAutoTagRule;
use PHPUnit\Framework\TestCase;

/** A rule carries what the app reported for it, unchanged. */
final class RemoteAutoTagRuleTest extends TestCase
{
    public function testItCarriesTheReportedValues(): void
    {
        $rule = new RemoteAutoTagRule(4, 'NOT X265', true, [3, 8]);

        self::assertSame([4, 'NOT X265', true, [3, 8]], [$rule->remoteRuleId, $rule->name, $rule->removeAutomatically, $rule->tagIds]);
    }
}
