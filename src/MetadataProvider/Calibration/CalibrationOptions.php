<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

/**
 * What one matcher calibration run covers: the provider type, the level of blindness, the name
 * styles and the titles.
 *
 * `$scope` is `all` for every movie and series title, `sample` for a stratified sample of
 * `$sampleSize` titles drawn with `$seed`, or `path:N` for the titles under library path N.
 */
final readonly class CalibrationOptions
{
    public const string SCOPE_ALL = 'all';
    public const string SCOPE_SAMPLE = 'sample';
    public const string SCOPE_PATH_PREFIX = 'path:';

    /** @param list<NameStyle> $styles */
    public function __construct(
        public string $provider,
        public CalibrationLevel $level,
        public array $styles,
        public string $scope,
        public int $sampleSize,
        public string $seed,
    ) {}

    /**
     * The scope a run stores as `$stored`, as the run reads it: in lower case and without the spaces
     * around it, so `ALL` covers every title as `all` does.
     */
    public static function scopeOf(string $stored): string
    {
        return strtolower(trim($stored));
    }

    /** The library path id a `path:N` scope names, or null for another scope. */
    public function libraryPathId(): ?int
    {
        return self::libraryPathIdOf($this->scope);
    }

    /** The library path id the scope `$scope` names as `path:N`, or null for another scope. */
    public static function libraryPathIdOf(string $scope): ?int
    {
        if (!str_starts_with($scope, self::SCOPE_PATH_PREFIX)) {
            return null;
        }
        $id = substr($scope, strlen(self::SCOPE_PATH_PREFIX));

        return ctype_digit($id) ? (int) $id : null;
    }

    /** Why these options cannot run, or '' when they can. */
    public function refusal(): string
    {
        return match (true) {
            $this->styles === []                                                                 => 'Name at least one name style: ' . implode(', ', array_map(static fn(NameStyle $style): string => $style->value, NameStyle::cases())) . '.',
            !in_array($this->scope, [self::SCOPE_ALL, self::SCOPE_SAMPLE], true) && $this->libraryPathId() === null => 'The scope is all, sample, or path:N, not "' . $this->scope . '".',
            $this->scope === self::SCOPE_SAMPLE && $this->sampleSize < 1                         => 'A sample needs a size of at least 1.',
            default                                                                              => '',
        };
    }

    /** The scope as a run records it, a sample with its size and seed. */
    public function describeScope(): string
    {
        return $this->scope === self::SCOPE_SAMPLE ? 'sample of ' . $this->sampleSize . ', seed ' . $this->seed : $this->scope;
    }
}
