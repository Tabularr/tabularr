<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoMercureTopicLiteralRule;

/**
 * @extends RuleTestCase<NoMercureTopicLiteralRule>
 */
final class NoMercureTopicLiteralRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoMercureTopicLiteralRule(
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\AllowedMercureTopics',
            ],
        );
    }

    public function testFlagsHardcodedTopicStrings(): void
    {
        $buildMessage = static fn(string $literal): string => \sprintf(
            'Hardcoded Mercure topic string %s is not allowed. Use MercureTopics::*() '
            . 'instead — every topic must come from the MercureTopics registry.',
            \var_export($literal, true),
        );

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-mercure-topic-literal.php'],
            [
                /** @phpstan-ignore mercure.hardcodedTopic */
                [$buildMessage('/tasks'), 15],
                /** @phpstan-ignore mercure.hardcodedTopic */
                [$buildMessage('/mem'), 27],
                /** @phpstan-ignore mercure.hardcodedTopic */
                [$buildMessage('/tasks/'), 40],
                /** @phpstan-ignore mercure.hardcodedTopic */
                [$buildMessage('/media/scan/abc123'), 52],
                /** @phpstan-ignore mercure.hardcodedTopic */
                [$buildMessage('/tasks/42/files'), 64],
                /** @phpstan-ignore mercure.hardcodedTopic */
                [$buildMessage('/media/scan/'), 76],
            ],
        );
    }
}
