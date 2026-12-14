<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Utils\DbClock;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a `gmdate()` call in the database timestamp format `Y-m-d H:i:s` anywhere but
 * {@see DbClock}, which owns that format, so every timestamp the app writes to a datetime
 * column comes from `DbClock::now()` or `DbClock::fromTimestamp()`. The format counts whether
 * it is spelled as a literal or read from a constant such as `DbClock::FORMAT`, because the
 * rule reads the argument's value rather than its spelling. The rule holds the application's own code, the `App\` namespace, so a
 * test may stamp a fixture row as it likes and the preset and feedback sites keep their own
 * databases' conventions. See CODING_STANDARDS "SQL & Database Handling".
 *
 * @implements Rule<FuncCall>
 */
final class DatabaseTimestampMustUseDbClockRule implements Rule
{
    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FuncCall);

        if (!$node->name instanceof Name || strtolower($scope->resolveName($node->name)) !== 'gmdate') {
            return [];
        }
        $format = $node->getArgs()[0] ?? null;
        if ($format === null || !str_starts_with($scope->getNamespace() ?? '', 'App\\') || $scope->getClassReflection()?->getName() === DbClock::class) {
            return [];
        }
        $values = array_map(static fn($string): string => $string->getValue(), $scope->getType($format->value)->getConstantStrings());
        if (!\in_array(DbClock::FORMAT, $values, true)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'A database timestamp comes from DbClock::now() or DbClock::fromTimestamp(), not gmdate(), '
                . 'because DbClock owns the format of every datetime column. '
                . 'See CODING_STANDARDS.md "SQL & Database Handling".',
            )
                ->identifier('dbClock.rawTimestamp')
                ->line($node->getStartLine())
                ->build(),
        ];
    }
}
