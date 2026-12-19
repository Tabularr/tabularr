<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Utils\NameMark;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Models\Result;
use App\Library\Release\ReleaseFacts;
use App\MediaManager\Models\MediaManagerReleaseChange;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Models\MediaManagerReleaseTarget;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Routes a release edit to the {@see MediaManagerReleaseEditor} of each file's media manager.
 *
 * A file goes to the editor of the type its `mediamanager_files` row names. A file with no row,
 * or of a type no editor serves, is unavailable with {@see NO_MATCH}.
 */
final readonly class MediaManagerReleases
{
    /** The reason a file no release editor serves is unavailable, as Release Info words it. */
    public const string NO_MATCH = 'No Sonarr or Radarr file match. Run ' . NameMark::OPEN . 'Scan & Update' . NameMark::CLOSE . ' to refresh file matches.';

    public function __construct(
        private MediaManagerReleaseEditors      $editors,
        private MediaManagerSatelliteRepository $satellites,
    ) {}

    /**
     * Verifies each file against its media manager record. See {@see MediaManagerReleaseEditor::inspect()}.
     *
     * The unavailable files are listed as one editor lists them: those no connection was asked
     * about in path order, then those a connection answered for.
     *
     * @param array<int, string> $paths media file id => path
     */
    public function inspect(array $paths): MediaManagerReleaseSelection
    {
        $groups = [];
        $unmatched = [];
        foreach ($paths as $id => $path) {
            $row = $this->satellites->findFileByMediaFileId($id);
            $editor = $row === null ? null : $this->editors->forType($row->service);
            if ($editor === null) {
                $unmatched[$id] = true;
                continue;
            }
            $groups[spl_object_id($editor)]['editor'] = $editor;
            $groups[spl_object_id($editor)]['paths'][$id] = $path;
        }

        $targets = [];
        $reported = [];
        $connectedIds = [];
        foreach ($groups as $group) {
            $selection = $group['editor']->inspect($group['paths']);
            $targets += $selection->targets;
            $reported += $selection->unavailable;
            array_push($connectedIds, ...$selection->connectedIds);
        }

        $connected = array_fill_keys($connectedIds, true);
        $unavailable = [];
        foreach (array_keys($paths) as $id) {
            if (isset($unmatched[$id])) {
                $unavailable[$id] = self::NO_MATCH;
            } elseif (isset($reported[$id]) && !isset($connected[$id])) {
                $unavailable[$id] = $reported[$id];
            }
        }
        $unavailable += $reported;

        return new MediaManagerReleaseSelection($targets, $unavailable, $connectedIds);
    }

    /**
     * Builds the write for one target. See {@see MediaManagerReleaseEditor::prepare()}.
     *
     * @param list<string> $changed
     * @return Result<MediaManagerReleaseChange>
     */
    public function prepare(MediaManagerReleaseTarget $target, ReleaseFacts $facts, array $changed): Result
    {
        $editor = $this->editors->forType($target->type());
        if ($editor === null) {
            return Result::invalidArgumentFailure(ConnectionTypeCatalog::label($target->type()) . ' cannot edit a release.');
        }

        return $editor->prepare($target, $facts, $changed);
    }

    /**
     * Sends each change through the editor of its target's type. See {@see MediaManagerReleaseEditor::update()}.
     *
     * @param array<int, MediaManagerReleaseChange> $changes media file id => change
     * @return array{updated: list<int>, failed: array<int, string>}
     */
    public function update(MediaManagerReleaseSelection $selection, array $changes): array
    {
        $groups = [];
        foreach ($changes as $id => $change) {
            $target = $selection->targets[$id] ?? null;
            $editor = $target === null ? null : $this->editors->forType($target->type());
            if ($editor === null) {
                continue;
            }
            $groups[spl_object_id($editor)]['editor'] = $editor;
            $groups[spl_object_id($editor)]['changes'][$id] = $change;
        }

        $updated = [];
        $failed = [];
        foreach ($groups as $group) {
            $report = $group['editor']->update($selection, $group['changes']);
            array_push($updated, ...$report['updated']);
            $failed += $report['failed'];
        }

        return ['updated' => $updated, 'failed' => $failed];
    }
}
