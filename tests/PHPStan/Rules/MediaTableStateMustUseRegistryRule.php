<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags any `media_table.last_*` or `media_table.detail_shell_visible`
 * string literal appearing outside of
 * {@see \App\MediaTable\Presets\MediaControlRegistry}.
 *
 * The control registry is the single source of truth for every
 * `media_table.last_*` key. Hardcoding one outside the registry
 * silently breaks the "one descriptor entry" contract.
 *
 * @implements Rule<String_>
 */
final class MediaTableStateMustUseRegistryRule implements Rule
{
    private const string SETTING_KEY_PREFIX = 'media_table.last_';
    private const string DETAIL_SHELL_KEY = 'media_table.detail_shell_visible';

    /**
     * @param string[] $allowlistedClasses FQCNs where the key literals are permitted.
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

        if (
            !\str_starts_with($value, self::SETTING_KEY_PREFIX)
            && $value !== self::DETAIL_SHELL_KEY
        ) {
            return [];
        }

        if ($this->isAllowlisted($scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Hardcoded media_table setting key %s outside MediaControlRegistry. '
                . 'All media_table.last_* and media_table.detail_shell_* keys must '
                . 'be declared in MediaControlRegistry::descriptors().',
                \var_export($value, true),
            ))
                ->identifier('mediaTable.hardcodedSettingKey')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    private function isAllowlisted(Scope $scope): bool
    {
        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return false;
        }

        $className = $classReflection->getName();
        foreach ($this->allowlistedClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }
        return false;
    }
}
