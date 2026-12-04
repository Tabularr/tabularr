<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

/**
 * Track Names for one track type. `template` holds title tokens such as `{language_name}`,
 * set only in the Template mode. The first exception whose role a track has replaces the
 * template for that track, and exceptions exist only in the Template mode.
 */
final readonly class NamesSetting
{
    /**
     * @param list<NamesException> $exceptions
     */
    public function __construct(
        public NamesMode $mode = NamesMode::Leave,
        public ?string $template = null,
        public array $exceptions = [],
    ) {}

    public function isLeave(): bool
    {
        return $this->mode === NamesMode::Leave;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->mode !== NamesMode::Template) {
            return ['mode' => $this->mode->value];
        }
        $out = ['mode' => $this->mode->value, 'template' => $this->template];
        if ($this->exceptions !== []) {
            $out['exceptions'] = array_map(static fn(NamesException $exception): array => $exception->toArray(), $this->exceptions);
        }

        return $out;
    }
}
