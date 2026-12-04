<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags calls to date()/gmdate()/strftime() in the display layer (App\Web\Views
 * templates and App\Web\Presenters classes). Enforcing the "Displaying dates &
 * times" rule from CODING_STANDARDS: user-visible dates go through
 * {@see \App\Core\Utils\DateFormatter} (the `$dateFormatter` template global in
 * views, {@see \App\Core\Utils\DateFormatterFactory} elsewhere) so the
 * `general.date_format` and `general.timezone` settings apply everywhere.
 *
 * @implements Rule<FuncCall>
 */
final class DateDisplayMustUseFormatterRule implements Rule
{
    private const array BANNED_FUNCTIONS = ['date', 'gmdate', 'strftime'];

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FuncCall);

        if (!$node->name instanceof Name) {
            return [];
        }

        $name = strtolower($scope->resolveName($node->name));
        if (!\in_array($name, self::BANNED_FUNCTIONS, true)) {
            return [];
        }

        if (!$this->isDisplayLayer($scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Calling %s() in the display layer is not allowed. User-visible dates go '
                . 'through DateFormatter — the $dateFormatter template global in views, '
                . 'DateFormatterFactory::create() elsewhere — so the general.date_format '
                . 'and general.timezone settings apply. '
                . 'See CODING_STANDARDS.md "Displaying dates & times".',
                $name,
            ))
                ->identifier('dateDisplay.rawFormatting')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    private function isDisplayLayer(Scope $scope): bool
    {
        // Views are classless templates, so they match by path.
        if (str_starts_with(SourceTree::relativePath($scope->getFile()) ?? '', 'Web/Views/')) {
            return true;
        }

        $classReflection = $scope->getClassReflection();
        return $classReflection !== null
            && str_starts_with($classReflection->getName(), 'App\\Web\\Presenters\\');
    }
}
