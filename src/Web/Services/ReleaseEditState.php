<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\Release\ReleaseFacts;
use App\MediaManager\Models\MediaManagerReleaseSelection;

/** The local facts and verified remote baseline for a release dialog. */
final readonly class ReleaseEditState
{
    /** @param array<int, string> $paths
     * @param array<int, array{facts: ReleaseFacts, parsed_from: string}> $local
     */
    public function __construct(public array $paths, public array $local, public MediaManagerReleaseSelection $remote) {}

    public function effective(int $id): ReleaseFacts
    {
        $local = $this->local[$id]['facts'];
        $target = $this->remote->targets[$id] ?? null;
        if ($target === null) {
            return $local;
        }
        $facts = $target->facts();
        $patch = [];
        foreach ($target->fields() as $field) {
            if (!in_array($field, $local->overrides, true)) {
                $patch[$field] = $facts->value($field);
            }
        }
        /** @var array{source?: ?string, resolution?: ?int, quality_name?: ?string, release_group?: ?string, edition?: ?string, proper?: bool, repack?: bool, version?: ?string, revision_real?: ?int} $patch */
        return $local->withChanged($patch, false);
    }
}
