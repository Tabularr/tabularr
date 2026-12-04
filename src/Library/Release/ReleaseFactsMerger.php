<?php

declare(strict_types=1);

namespace App\Library\Release;

/** Merges a renamed file's parsed facts without discarding stored facts absent from its new name. */
final class ReleaseFactsMerger
{
    public function merge(ReleaseFacts $stored, ReleaseFacts $oldName, ReleaseFacts $newName): ReleaseFacts
    {
        $merged = new ReleaseFacts(
            $this->changedValue($stored->source, $oldName->source, $newName->source),
            $this->changedValue($stored->resolution, $oldName->resolution, $newName->resolution),
            $this->changedValue($stored->qualityName, $oldName->qualityName, $newName->qualityName),
            $this->changedValue($stored->streamingService, $oldName->streamingService, $newName->streamingService),
            $this->changedValue($stored->releaseGroup, $oldName->releaseGroup, $newName->releaseGroup),
            $this->changedValue($stored->edition, $oldName->edition, $newName->edition),
            $stored->proper || (!$oldName->proper && $newName->proper),
            $stored->repack || (!$oldName->repack && $newName->repack),
            $this->changedValue($stored->version, $oldName->version, $newName->version),
            $stored->notes,
            $stored->revisionReal,
            $stored->overrides,
        );
        $overrides = [];
        foreach ($stored->overrides as $field) {
            $overrides[$field] = $stored->value($field);
        }
        /** @var array{source?: ?string, resolution?: ?int, quality_name?: ?string, streaming_service?: ?string, release_group?: ?string, edition?: ?string, proper?: bool, repack?: bool, version?: ?string, notes?: ?string, revision_real?: ?int} $overrides */
        return $merged->withChanged($overrides, false);
    }

    /**
     * @template T of int|string
     * @param T|null $stored
     * @param T|null $old
     * @param T|null $new
     * @return T|null
     */
    private function changedValue(int|string|null $stored, int|string|null $old, int|string|null $new): int|string|null
    {
        if ($new !== null && $new !== $old) {
            return $new;
        }

        return $stored;
    }
}
