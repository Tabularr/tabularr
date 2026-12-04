<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** One block of an NFO file as it is and as it would be written. */
final readonly class NfoBlockPlan
{
    /**
     * @param string $key '' for a title's own file, else the episode as `s1e4`.
     * @param array<string, NfoField> $before By field name. Empty without a file.
     * @param array<string, NfoField> $after
     * @param list<string> $kept The fields that stay although no source gives them now.
     * @param string $pin The id Plex knows it by, as `tvdb:78874`, or '' without any.
     * @param string $keptPin The kind of the id that stays although the title's is another one now, or ''.
     */
    public function __construct(
        public string $key,
        public array $before,
        public array $after,
        public array $kept = [],
        public string $pin = '',
        public string $keptPin = '',
    ) {}

    /** @return list<string> the fields only the new block has */
    public function added(): array
    {
        return array_map(strval(...), array_keys(array_diff_key($this->after, $this->before)));
    }

    /** @return list<string> the fields only the old block has */
    public function removed(): array
    {
        return array_map(strval(...), array_keys(array_diff_key($this->before, $this->after)));
    }

    /** @return list<string> the fields that say something else */
    public function changed(): array
    {
        $changed = [];
        foreach (array_intersect_key($this->after, $this->before) as $name => $field) {
            if ($field->xml() !== $this->before[$name]->xml()) {
                $changed[] = (string) $name;
            }
        }

        return $changed;
    }
}
