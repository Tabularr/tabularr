<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags hand-built Mercure event payload arrays outside of the typed event
 * factories. Enforcing the "Never hand-build a payload" rule from
 * CODING_STANDARDS.
 *
 * Event payloads carry a shared fingerprint: the `'event_type'` key. Any
 * array literal (``[...]`` or ``array(...)``) that contains this key is a
 * Mercure event payload and must be constructed by a typed event factory
 * in {@see \App\Realtime\Mercure\Events}, not hand-built inline at the
 * call site.
 *
 * @implements Rule<Array_>
 */
final class NoMercureInlinePayloadRule implements Rule
{
    /**
     * @param string[] $allowlistedPrefixes Namespace prefixes where inline
     *                                      Mercure payload arrays are permitted
     *                                      (the typed event factories).
     */
    public function __construct(
        private readonly array $allowlistedPrefixes = [],
    ) {}

    public function getNodeType(): string
    {
        return Array_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof Array_);

        // Only flag arrays that contain an 'event_type' key. The shared
        // fingerprint of every Mercure event payload.
        if (!$this->hasEventTypeKey($node)) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Inline Mercure event payload array with \'event_type\' key is not allowed. '
                . 'Use a typed event factory from App\\Realtime\\Mercure\\Events instead '
                . '(e.g. TaskProgressEvent, RowMutationEvent, MemSummaryEvent).',
            )
                ->identifier('mercure.inlinePayload')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * Check whether the array literal contains an explicit 'event_type' key.
     */
    private function hasEventTypeKey(Array_ $array): bool
    {
        foreach ($array->items as $item) {
            if (!$item instanceof ArrayItem) {
                continue;
            }

            $key = $item->key;
            if ($key instanceof String_ && $key->value === 'event_type') {
                return true;
            }
        }

        return false;
    }

    private function isAllowlisted(string $className): bool
    {
        foreach ($this->allowlistedPrefixes as $prefix) {
            if (\str_starts_with($className, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
