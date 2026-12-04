<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * How far a Setup the app started came before it stopped the app.
 *
 * Setup writes it to the file {@see UpdateInstaller::launch()} names with `/UPDATEOUTCOME=`,
 * as `ReportUpdateOutcome` in deploy/windows/installer/tabularr.iss says. A run that installs
 * leaves `checked`, and one that stops itself leaves `refused` with its reason.
 */
final readonly class UpdateOutcome
{
    public function __construct(
        public bool $refused,
        public string $reason = '',
    ) {}

    /** The outcome a file's text holds, or null when it holds none. */
    public static function parse(string $text): ?self
    {
        $lines = explode("\n", str_replace(["\xEF\xBB\xBF", "\r"], '', $text), 2);
        $outcome = trim($lines[0]);
        if ($outcome !== 'checked' && $outcome !== 'refused') {
            return null;
        }

        return new self($outcome === 'refused', trim((string) preg_replace('/\s+/', ' ', $lines[1] ?? '')));
    }
}
