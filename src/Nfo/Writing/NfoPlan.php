<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** What is to become of one NFO file, and what it would hold. */
final readonly class NfoPlan
{
    /**
     * @param list<NfoBlockPlan> $blocks
     * @param string $bytes What would be written, or ''.
     * @param string|null $foundHash The binary hash of the bytes that were there, null without a file.
     * @param bool $byTabularr Whether this installation wrote the file that was there.
     * @param list<string> $sources The sources of the new file's values, the one of the most values first.
     * @param array<string, array<string, array{source: string, text: string}>> $filled The tags Tabularr filled into somebody else's file, by block key and tag.
     * @param bool $byAnotherInstallation Whether another Tabularr installation wrote the file that was there.
     */
    public function __construct(
        public NfoPlanKind $kind,
        public NfoTarget $target,
        public array $blocks = [],
        public string $bytes = '',
        public ?string $foundHash = null,
        public bool $byTabularr = false,
        public array $sources = [],
        public array $filled = [],
        public ?NfoFillRefusal $refusal = null,
        public bool $byAnotherInstallation = false,
    ) {}

    /** The binary hash of what would be written, as the reader computes a file's. */
    public function hash(): string
    {
        return hash('xxh128', $this->bytes, true);
    }

    /**
     * The source of each field, as `nfo_files.written_sources_json` holds it.
     *
     * @return array<string, array<string, string>> by block key, then by field
     */
    public function fieldSources(): array
    {
        $sources = [];
        foreach ($this->blocks as $block) {
            foreach ($block->after as $name => $field) {
                if ($field->source !== '') {
                    $sources[$block->key][$name] = $field->source;
                }
            }
        }

        return $sources;
    }

    /** The ids the file is pinned to, as `nfo_files.pinned_id` holds them, or null without any. */
    public function pins(): ?string
    {
        $pins = [];
        foreach ($this->blocks as $block) {
            $pins[$block->key] = $block->pin;
        }

        return NfoPins::write($pins);
    }

    public function tagCount(): int
    {
        return array_sum(array_map(static fn(NfoBlockPlan $block): int => count($block->after), $this->blocks));
    }

    /**
     * The fields of every block that are added, changed, removed, or kept, each once.
     *
     * @return array{added: list<string>, changed: list<string>, removed: list<string>, kept: list<string>}
     */
    public function differences(): array
    {
        $added = $changed = $removed = $kept = [];
        foreach ($this->blocks as $block) {
            $added = [...$added, ...$block->added()];
            $changed = [...$changed, ...$block->changed()];
            $removed = [...$removed, ...$block->removed()];
            $kept = [...$kept, ...$block->kept];
        }

        return [
            'added'   => array_values(array_unique($added)),
            'changed' => array_values(array_unique($changed)),
            'removed' => array_values(array_unique($removed)),
            'kept'    => array_values(array_unique($kept)),
        ];
    }

    /** @return list<string> the kinds of id that stay although the title's are others now */
    public function keptPins(): array
    {
        return array_values(array_unique(array_filter(array_map(static fn(NfoBlockPlan $block): string => $block->keptPin, $this->blocks), static fn(string $kind): bool => $kind !== '')));
    }
}
