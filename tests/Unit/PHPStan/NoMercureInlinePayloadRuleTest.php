<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoMercureInlinePayloadRule;

/**
 * @extends RuleTestCase<NoMercureInlinePayloadRule>
 */
final class NoMercureInlinePayloadRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoMercureInlinePayloadRule(
            allowlistedPrefixes: [
                'Tests\\PHPStan\\data\\AllowedEventFactory',
            ],
        );
    }

    public function testFlagsInlineMercurePayloadArrays(): void
    {
        $message = 'Inline Mercure event payload array with \'event_type\' key is not allowed. '
            . 'Use a typed event factory from App\\Realtime\\Mercure\\Events instead '
            . '(e.g. TaskProgressEvent, RowMutationEvent, MemSummaryEvent).';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-mercure-inline-payload.php'],
            [
                [$message, 15], // InlineTaskProgressPayload. Hand-built task.progress
                [$message, 32], // InlineFileUpdatedPayload. Hand-built file.updated
                [$message, 48], // InlineMinimalPayload. Hand-built mem.summary
            ],
        );
    }
}
