<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a string in `src/` that says by hand what connection a piece of work needs, such as
 * "Needs a media server", outside `ConnectionNeed`, which words it.
 *
 * Whether a schedule, a feature, a notification event, or a row of Setup has the connection it
 * needs is `ProviderAvailability::meets()`' answer, and what a page says while it does not is
 * `ProviderAvailability::unmetSentence()`. A page that writes the sentence itself also decides by
 * itself when to show it, which is how Setup once said "Needs a media server" under a file count
 * one step after the folders were counted. The rule reads the classes of `App\` and the view
 * templates under `src/Web/Views`, which have no namespace. A docblock is no string, so it may
 * quote the sentence.
 *
 * @implements Rule<Node\Scalar>
 */
final class ConnectionNeedMustUseAuthorityRule implements Rule
{
    /** The class that words every need. */
    public const string AUTHORITY = 'App\Connections\Registry\ConnectionNeed';

    private const string NEED = '/\bNeeds\s+an?\s+(?:media\s+manager|media\s+server|metadata\s+provider|subtitle\s+manager|encoder)\b/i';

    public function getNodeType(): string
    {
        return Node\Scalar::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $text = self::textOf($node);
        if ($text === null || preg_match(self::NEED, $text) !== 1 || !self::isChecked($scope)) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'What a piece of work needs is worded by hand. Give it a ConnectionNeed and show ProviderAvailability::unmetSentence(), which decides when it is said.',
        )->identifier('connection.needSpelled')->build()];
    }

    private static function textOf(Node $node): ?string
    {
        if ($node instanceof String_) {
            return $node->value;
        }
        if (!$node instanceof InterpolatedString) {
            return null;
        }
        $text = '';
        foreach ($node->parts as $part) {
            $text .= $part instanceof InterpolatedStringPart ? $part->value : ' ';
        }

        return $text;
    }

    private static function isChecked(Scope $scope): bool
    {
        if ($scope->getClassReflection()?->getName() === self::AUTHORITY) {
            return false;
        }
        $namespace = $scope->getNamespace() ?? '';

        return str_starts_with($namespace . '\\', 'App\\')
            || str_contains(str_replace('\\', '/', $scope->getFile()), '/src/Web/Views/');
    }
}
