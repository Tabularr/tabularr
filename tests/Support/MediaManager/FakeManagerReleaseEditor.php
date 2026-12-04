<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Models\Result;
use App\Library\Release\ReleaseFacts;
use App\MediaManager\MediaManagerReleaseEditor;
use App\MediaManager\Models\MediaManagerReleaseChange;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Models\MediaManagerReleaseTarget;

/**
 * `fakemanager`'s release editor, with no Servarr field in it.
 *
 * It verifies every file it is given as one target that holds the release group, writes the
 * group in its own field name, and records what it inspected and updated.
 */
final class FakeManagerReleaseEditor implements MediaManagerReleaseEditor
{
    /** @var list<array<int, string>> */
    public array $inspected = [];

    /** @var list<array<int, array<string, mixed>>> */
    public array $updated = [];

    public function types(): array
    {
        return [FakeManager::TYPE];
    }

    public function inspect(array $paths): MediaManagerReleaseSelection
    {
        $this->inspected[] = $paths;
        $targets = [];
        foreach (array_keys($paths) as $id) {
            $targets[$id] = self::target();
        }

        return new MediaManagerReleaseSelection($targets, [], array_keys($paths));
    }

    public function prepare(MediaManagerReleaseTarget $target, ReleaseFacts $facts, array $changed): Result
    {
        $fields = in_array('release_group', $changed, true) ? ['group' => $facts->releaseGroup] : [];

        return Result::successWithObject(new MediaManagerReleaseChange($fields, $fields === [] ? [] : ['release_group'], $facts));
    }

    public function update(MediaManagerReleaseSelection $selection, array $changes): array
    {
        $this->updated[] = array_map(static fn(MediaManagerReleaseChange $change): array => $change->fields, $changes);

        return ['updated' => array_keys($changes), 'failed' => []];
    }

    private static function target(): MediaManagerReleaseTarget
    {
        return new FakeManagerReleaseTarget(['lossless' => FakeManagerReleaseTarget::choice('Lossless')]);
    }
}
