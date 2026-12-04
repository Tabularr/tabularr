<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Models\ServarrReleaseTarget;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Library\Release\ReleaseFacts;
use App\MediaManager\MediaManagerReleaseEditor;
use App\MediaManager\Models\MediaManagerReleaseChange;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Models\MediaManagerReleaseTarget;

/**
 * Edits the release facts of Sonarr episode files and Radarr movie files.
 *
 * Lidarr holds no release facts the dialog edits, so it is not served. A target is the
 * {@see ServarrReleaseTarget} that {@see inspect()} returned.
 */
final readonly class ServarrReleaseEdits implements MediaManagerReleaseEditor
{
    public function __construct(
        private ServarrReleaseEditor  $editor,
        private ServarrReleasePayload $payload,
    ) {}

    public function types(): array
    {
        return ['sonarr', 'radarr'];
    }

    public function inspect(array $paths): MediaManagerReleaseSelection
    {
        return $this->editor->inspect($paths);
    }

    public function prepare(MediaManagerReleaseTarget $target, ReleaseFacts $facts, array $changed): Result
    {
        if (!$target instanceof ServarrReleaseTarget) {
            return Result::invalidArgumentFailure('A ' . $target->type() . ' file was not verified by Sonarr or Radarr.', LogLevel::Error);
        }

        $built = $this->payload->build($target, $facts, $changed);
        if ($built->isFailure()) {
            return $built;
        }

        $fields = $built->getValue();

        return Result::successWithObject(
            new MediaManagerReleaseChange(
                $fields,
                $fields === [] ? [] : $this->payload->pushedFields($target, $changed),
                $this->payload->normalizeRevision($facts, $fields, $changed),
            ),
            ReaderMessage::of($built),
            $built->getLogLevel(),
        );
    }

    public function update(MediaManagerReleaseSelection $selection, array $changes): array
    {
        return $this->editor->update(
            $selection,
            array_map(static fn(MediaManagerReleaseChange $change): array => $change->fields, $changes),
        );
    }
}
