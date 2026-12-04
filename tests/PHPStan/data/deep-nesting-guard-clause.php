<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Fixture for DeepNestingGuardClauseRule.
 *
 * Each method is labeled FLAGGED (arrow anti-pattern: sole-child, else-free
 * nested ifs 3+ deep) or ALLOWED (nesting that should not be flagged).
 */
final class DeepNestingGuardClauseFixture
{
    //  FLAGGED 

    // FLAGGED: three sole-child, else-free nested ifs
    public function threeDeep(int $a, int $b, int $c): string
    {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    return 'all positive';
                }
            }
        }

        return 'nope';
    }

    // FLAGGED: four deep, reported once at the head
    public function fourDeep(int $a, int $b, int $c, int $d): string
    {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    if ($d > 0) {
                        return 'all positive';
                    }
                }
            }
        }

        return 'nope';
    }

    // FLAGGED: a sibling statement precedes the chain, but the chain itself
    // (if $a → if $b → if $c → if $d) is still a 4-deep sole-child arrow.
    public function chainAfterStatement(int $a, int $b, int $c, int $d): string
    {
        echo 'start';
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    if ($d > 0) {
                        return 'deep';
                    }
                }
            }
        }

        return 'nope';
    }

    //  ALLOWED 

    // ALLOWED: already flat guard clauses. The happy path
    public function flatGuards(int $a, int $b, int $c): string
    {
        if ($a <= 0) {
            return 'nope';
        }
        if ($b <= 0) {
            return 'nope';
        }
        if ($c <= 0) {
            return 'nope';
        }

        return 'all positive';
    }

    // ALLOWED: only two deep. Below threshold
    public function twoDeep(int $a, int $b): string
    {
        if ($a > 0) {
            if ($b > 0) {
                return 'both positive';
            }
        }

        return 'nope';
    }

    // ALLOWED: nested if has a sibling statement. Not a pure arrow chain
    public function siblingStatements(int $a, int $b, int $c): string
    {
        if ($a > 0) {
            $x = $a * 2;
            if ($b > 0) {
                if ($c > 0) {
                    return (string)$x;
                }
            }
        }

        return 'nope';
    }

    // ALLOWED: an else branch means both outcomes are handled explicitly
    public function withElse(int $a, int $b, int $c): string
    {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    return 'deep';
                }
            }
        } else {
            return 'a not positive';
        }

        return 'nope';
    }

    // ALLOWED: loops introduce necessary nesting, not counted as if-depth
    public function loopNesting(array $rows): int
    {
        $total = 0;
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                if ($cell > 0) {
                    $total += $cell;
                }
            }
        }

        return $total;
    }
}
