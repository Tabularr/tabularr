<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags hardcoded Mercure topic strings outside of
 * {@see \App\Realtime\Mercure\MercureTopics}. Enforcing the
 * "Never hardcode a topic. Use MercureTopics" rule from
 * CODING_STANDARDS.
 *
 * Every Mercure topic must come from the {@see \App\Realtime\Mercure\MercureTopics}
 * registry. No literal `'/tasks'`, `'/mem'`, `'/tasks/...'`,
 * or the retired `'/media/scan/...'` is allowed anywhere else. Not in
 * publishers, not in subscribe-URL builders, not in controllers.
 *
 * HTTP routes in TaskRoutes and page destinations in AppDestination share some topic paths.
 * Their allowlist entries permit those URLs because they name pages rather than subscriptions.
 *
 * @implements Rule<String_>
 */
final class NoMercureTopicLiteralRule implements Rule
{
    /**
     * Exact topic string literals that must only appear in MercureTopics.
     *
     * @var list<string>
     */
    private const array EXACT_TOPICS = [
        // @phpstan-ignore mercure.hardcodedTopic
        '/tasks',
        // @phpstan-ignore mercure.hardcodedTopic
        '/mem',
        // @phpstan-ignore mercure.hardcodedTopic
        '/media/rows',
        // @phpstan-ignore mercure.hardcodedTopic
        '/events',
    ];

    /**
     * Topic prefixes. Any string literal starting with one of these is
     * a hardcoded topic and must only appear in MercureTopics.
     *
     * @var list<string>
     */
    private const array TOPIC_PREFIXES = [
        // @phpstan-ignore mercure.hardcodedTopic
        '/tasks/',
        // @phpstan-ignore mercure.hardcodedTopic
        '/media/scan/',
    ];

    /**
     * @param string[] $allowlistedClasses Fully-qualified class names where
     *                                     topic string literals are permitted
     *                                     (the topic registry and web routing).
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return String_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof String_);

        $value = $node->value;

        if (!$this->matchesTopic($value)) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Hardcoded Mercure topic string %s is not allowed. Use MercureTopics::*() '
                . 'instead — every topic must come from the MercureTopics registry.',
                \var_export($value, true),
            ))
                ->identifier('mercure.hardcodedTopic')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * Returns true if the value matches a known Mercure topic pattern.
     */
    private function matchesTopic(string $value): bool
    {
        foreach (self::EXACT_TOPICS as $topic) {
            if ($value === $topic) {
                return true;
            }
        }

        foreach (self::TOPIC_PREFIXES as $prefix) {
            if (\str_starts_with($value, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isAllowlisted(string $className): bool
    {
        foreach ($this->allowlistedClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }
        return false;
    }
}
