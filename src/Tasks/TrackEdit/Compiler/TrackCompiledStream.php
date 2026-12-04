<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackSnapshot;

/**
 * Mutable-in-construction projection used by the pure compiler.
 *
 * The object is private to a compilation result and is never used as the source snapshot,
 * so recompilation always starts from immutable source values.
 */
final class TrackCompiledStream
{
    /** @var array<string, TrackFlagEdit> */
    public array $flags;

    /** @var array<string, string> */
    public array $provenance = [];

    /** @var list<array{operation:string,value?:string|null,pattern?:string,replacement?:string,flags?:string}> */
    public array $titleTransforms = [];

    public ?TrackEdits $baseTitleEdit = null;

    public string $language;
    public string $title;
    public bool $removed = false;
    public int $outputOrder = 0;
    public int $outputKindOrder = 0;

    public function __construct(public readonly TrackSnapshot $source)
    {
        $this->language = $source->language;
        $this->title = $source->title;
        $this->flags = [];
        foreach ($source->flags as $name => $state) {
            $this->flags[$name] = TrackFlagEdit::Leave;
        }
    }

    /** The whole current language tag. An edited language replaces the source's raw tag. */
    public function languageTag(): string
    {
        return $this->language === $this->source->language ? $this->source->languageTag() : $this->language;
    }

    public function projectedFlag(string $name): ?bool
    {
        $edit = $this->flags[$name] ?? TrackFlagEdit::Leave;
        return $edit === TrackFlagEdit::Leave ? $this->source->flag($name)->value() : $edit->value();
    }
}
