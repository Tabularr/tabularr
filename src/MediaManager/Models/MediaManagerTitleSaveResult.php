<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * One Save of Edit Title on one connection: what the media manager answered and the tag
 * changes with the rules that name them.
 *
 * `tagChanges` is empty when the media manager refused the Save. {@see toArray()} is the data
 * a result line reads.
 */
final readonly class MediaManagerTitleSaveResult
{
    /** @param list<MediaManagerTitleTagChange> $tagChanges added tags first, then removed ones */
    public function __construct(
        public int                          $mediaTitleId,
        public int                          $connectionId,
        public MediaManagerTitleEditOutcome $outcome,
        public array                        $tagChanges,
    ) {}

    /**
     * @return array{
     *     media_title_id: int, connection_id: int, connection_name: string,
     *     accepted: bool, kept_everything: bool, refresh_settled: bool, kept: list<string>,
     *     refused: list<array{key: string, label: string, value: string, value_label: string}>,
     *     tag_changes: list<array{id: string, label: string, change: string, rules: list<string>}>,
     *     field_errors: array<string, list<string>>, values: array<string, bool|string>
     * }
     */
    public function toArray(): array
    {
        return [
            'media_title_id'  => $this->mediaTitleId,
            'connection_id'   => $this->connectionId,
            'connection_name' => $this->outcome->connectionName,
            'accepted'        => $this->outcome->isAccepted(),
            'kept_everything' => $this->outcome->keptEverything(),
            'refresh_settled' => $this->outcome->refreshSettled,
            'kept'            => $this->outcome->kept,
            'refused'         => array_map(
                static fn(MediaManagerTitleRefusal $refusal): array => [
                    'key'         => $refusal->key,
                    'label'       => $refusal->label,
                    'value'       => $refusal->keptValue,
                    'value_label' => $refusal->keptLabel,
                ],
                $this->outcome->refused,
            ),
            'tag_changes'     => array_map(
                static fn(MediaManagerTitleTagChange $change): array => $change->toArray(),
                $this->tagChanges,
            ),
            'field_errors'    => $this->outcome->fieldErrors,
            'values'          => $this->outcome->values,
        ];
    }
}
