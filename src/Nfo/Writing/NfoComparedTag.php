<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/** One tag of an NFO file as it is and as it would be. */
final readonly class NfoComparedTag
{
    /**
     * @param string $key The block: '' for a title's own file, else the episode as `s1e4`.
     * @param string|null $before Null where the file has none.
     * @param string|null $after Null where it would have none.
     * @param string $source Where the new value comes from, or '' where nothing is recorded.
     */
    public function __construct(
        public string $key,
        public string $name,
        public NfoTagChange $change,
        public ?string $before,
        public ?string $after,
        public string $source,
    ) {}

    /** @return list<self> every tag of a plan's blocks, each block in the order its file has them */
    public static function listOf(NfoPlan $plan): array
    {
        $tags = [];
        foreach ($plan->blocks as $block) {
            $changed = $block->changed();
            foreach (NfoPlanner::ordered($block->after + $block->before) as $name => $field) {
                $before = $block->before[$name] ?? null;
                $after = $block->after[$name] ?? null;
                $tags[] = new self($block->key, $name, match (true) {
                    $before === null                       => NfoTagChange::Added,
                    $after === null                        => NfoTagChange::Removed,
                    in_array($name, $block->kept, true)    => NfoTagChange::Kept,
                    in_array($name, $changed, true)        => NfoTagChange::Changed,
                    default                                => NfoTagChange::Same,
                }, $before?->readable(), $after?->readable(), $after->source ?? '');
            }
        }

        return $tags;
    }
}
