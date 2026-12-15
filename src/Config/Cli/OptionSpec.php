<?php

declare(strict_types=1);

namespace App\Config\Cli;

use App\Config\CliOptions;
use Closure;

/**
 * Declarative description of a single command-line option.
 * One `OptionSpec` per CLI flag replaces the four parallel `const` tables plus the
 * two hand-synced override methods that {@see \App\Config\Config} used to carry. The
 * {@see OptionSpecRegistry} owns the full list; {@see CliArgsParser} reads the parsing
 * fields (cliKey, type, help) and {@see \App\Config\Config} reads the override fields
 * (overrideKey, apply) to push parsed values into {@see CliOptions}.
 */
final readonly class OptionSpec
{
    // There is no TYPE_FLOAT. `--diff` was the only float flag and it is now
    // RebuildTrackSizeMetadata's `size_diff_ratio` task option. A fractional value still reaches the
    // CLI, through `--option key=value`, which {@see TaskOptionArgParser} reads as a number.
    // A named flag per task knob is the pattern this codebase is retiring, so nothing is
    // expected to need this type back. Re-adding it means adding it here and in
    // {@see CliArgsParser::normalizeValue()} together, because a spec whose type has no
    // branch there falls through to the boolean reading and rejects "0.5" as not a boolean.
    public const string TYPE_BOOL = 'bool';
    public const string TYPE_INT = 'int';
    public const string TYPE_STRING = 'string';
    public const string TYPE_REPEATABLE = 'repeatable';
    public const string TYPE_PATH_REPEATABLE = 'path-repeatable';

    /**
     * @param string $cliKey The flag name without dashes (e.g. `dry-run`).
     * @param string|null $overrideKey The key used by the parsed-args / script-defaults arrays and the
     * `cliOverrides` tracking map (e.g. `dry_run`). Null for parse-only options that have no {@see CliOptions} setter (`list`, `run`).
     * @param string $type One of the TYPE_* constants; drives value casting/validation.
     * @param Closure|null $apply Applies a parsed value to a CliOptions instance (`fn(CliOptions, mixed): void`). Null for parse-only options.
     * @param string $helpArg The argument placeholder shown in help (e.g. `<bool>`, `<path>`).
     * @param string $helpText The one-line help description.
     * @param bool $ofProcess Whether the option describes the process, such as what its console shows, and so holds for
     *        every run the process takes. Every other option belongs to the run the command line started and to no other.
     * @phpstan-param (Closure(CliOptions, mixed): void)|null $apply
     */
    public function __construct(
        public string   $cliKey,
        public ?string  $overrideKey,
        public string   $type,
        public ?Closure $apply,
        public string   $helpArg,
        public string   $helpText,
        public bool     $ofProcess = false,
    ) {}

    /** True for the repeatable list options (accumulate into an array, allow repetition). */
    public function isRepeatable(): bool
    {
        return $this->type === self::TYPE_REPEATABLE || $this->type === self::TYPE_PATH_REPEATABLE;
    }

    /** True for repeatable options whose values are filesystem paths (`dir`, `file`). */
    public function isPath(): bool
    {
        return $this->type === self::TYPE_PATH_REPEATABLE;
    }
}
