<?php

declare(strict_types=1);

namespace App\Web\Presenters\Fixture;

/** Flagged: each text writes a noun's plural in parentheses. */
final class PluralsInParentheses
{
    public function concatenated(int $n): string
    {
        return 'Added ' . $n . ' file(s).';
    }

    public function formatted(int $n): string
    {
        return sprintf('Added %d librar(ies).', $n);
    }

    public function withEs(int $n): string
    {
        return sprintf('%d match(es) found.', $n);
    }

    public function interpolated(int $n): string
    {
        return "Read {$n} row(s).";
    }

    public function noCount(): string
    {
        return 'Process the named file(s).';
    }

    public function heredoc(int $n): string
    {
        return <<<TXT
            Moved {$n} folder(s).
            TXT;
    }

    public function capitalized(): string
    {
        return 'Starting File(s) Scan';
    }
}
