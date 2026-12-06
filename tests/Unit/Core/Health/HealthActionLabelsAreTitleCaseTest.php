<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Core\Utils\TitleCase;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The action of a health item on the Status page, such as Review Library Paths, is a link drawn as a
 * button, and a person reads it as a button, so its label is in title case as a button's is.
 *
 * The test reads every label written as a whole literal: the `actionLabel:` argument of a health
 * issue, and the `'action'` entry a health check keeps its labels in. A label built from parts, such
 * as one that names a tool, is left to the review of its own text.
 */
final class HealthActionLabelsAreTitleCaseTest extends TestCase
{
    private const string SOURCE_DIR = __DIR__ . '/../../../../src';

    /** The fewest labels the walk must find, so a walk that reads nothing cannot pass. */
    private const int MIN_LABELS = 40;

    public function testEveryHealthActionLabelIsInTitleCase(): void
    {
        $labels = $this->labels();

        self::assertGreaterThanOrEqual(self::MIN_LABELS, count($labels));
        $wrong = array_filter($labels, static fn(array $label): bool => !TitleCase::holds($label[1]));
        self::assertSame([], array_map(
            static fn(array $label): string => $label[0] . ': "' . $label[1] . '" should read "' . TitleCase::apply($label[1]) . '"',
            array_values($wrong),
        ));
    }

    /** @return list<array{string, string}> The file and the label. */
    private function labels(): array
    {
        $labels = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::SOURCE_DIR, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file instanceof \SplFileInfo ? $file->getPathname() : '';
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (!str_contains($source, 'actionLabel') && !str_ends_with($path, 'HealthCheck.php')) {
                continue;
            }
            foreach ($this->labelsIn($source, str_ends_with($path, 'HealthCheck.php')) as $label) {
                $labels[] = [basename($path), $label];
            }
        }

        return $labels;
    }

    /**
     * The whole literals that stand as a label in one file: after `actionLabel:`, and after an
     * `'action' =>` key in a health check.
     *
     * @return list<string>
     */
    private function labelsIn(string $source, bool $healthCheck): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn(mixed $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $labels = [];
        foreach ($tokens as $at => $token) {
            $isArgument = is_array($token) && $token[1] === 'actionLabel' && ($tokens[$at + 1] ?? null) === ':';
            $isEntry = $healthCheck && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && $token[1] === "'action'"
                && is_array($tokens[$at + 1] ?? null) && $tokens[$at + 1][0] === T_DOUBLE_ARROW;
            if (!$isArgument && !$isEntry) {
                continue;
            }
            foreach ($this->wholeLiterals($tokens, $at + 2) as $literal) {
                $labels[] = $literal;
            }
        }

        return $labels;
    }

    /**
     * The string literals of one expression that no `.` joins to another part and that are no array key, read from the token
     * at `$start` to the comma or the closing bracket that ends the expression.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<string>
     */
    private function wholeLiterals(array $tokens, int $start): array
    {
        $literals = [];
        $depth = 0;
        for ($at = $start; $at < count($tokens); $at++) {
            $token = $tokens[$at];
            if (in_array($token, ['(', '['], true)) {
                $depth++;
            } elseif (in_array($token, [')', ']'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif (($token === ',' || $token === ';') && $depth === 0) {
                break;
            }
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && !in_array($tokens[$at - 1], ['.', '['], true) && ($tokens[$at + 1] ?? null) !== '.') {
                $literals[] = stripslashes(substr($token[1], 1, -1));
            }
        }

        return $literals;
    }
}
