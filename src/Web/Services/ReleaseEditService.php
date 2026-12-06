<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFacts;
use App\Library\Release\ReleaseFactsParser;
use App\MediaManager\MediaManagerReleases;

/** Coordinates local release overrides and optional remote updates.
 * @phpstan-import-type ReleasePatch from ReleaseFacts
 */
class ReleaseEditService
{
    public function __construct(
        private readonly MediaFileReleaseRepository $releases,
        private readonly ReleaseFactsParser $parser,
        private readonly MediaManagerReleases $remote,
        private readonly ResultHandler $resultHandler,
        private readonly ReleaseEditStateFactory $states,
    ) {}

    /** @param array<int, string> $paths
     * @return Result<ReleaseEditState>
     */
    public function load(array $paths): Result
    {
        $read = $this->releases->findByMediaFileIds(array_keys($paths))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $local = $read->getValue();
        foreach ($paths as $id => $path) {
            $local[$id] ??= ['facts' => $this->parser->parse(basename($path)), 'parsed_from' => basename($path)];
        }
        return Result::successWithObject($this->states->create($paths, $local, $this->remote->inspect($paths)));
    }

    /** @param ReleasePatch $patch
     * @param list<string> $reset
     * @return Result<ReleaseEditOutcome>
     */
    public function save(ReleaseEditState $state, array $patch, array $reset, bool $updateRemote): Result
    {
        if ($patch === [] && $reset === []) {
            return Result::successWithObject(new ReleaseEditOutcome(0));
        }
        $updates = [];
        if (in_array('quality_name', $reset, true)) {
            $reset = array_values(array_unique([...$reset, 'source', 'resolution']));
        }
        $changes = [];
        $pushed = [];
        $localOnly = 0;
        foreach ($state->paths as $id => $path) {
            $target = $state->remote->targets[$id] ?? null;
            $facts = $state->effective($id);
            foreach ($reset as $field) {
                if ($target === null || !in_array($field, $target->fields(), true)) {
                    return Result::invalidArgumentFailure('The remote value is unavailable for a requested override reset.');
                }
                /** @var ReleasePatch $resetPatch */
                $resetPatch = [$field => $target->facts()->value($field)];
                $facts = $facts->withChanged($resetPatch, false)->withoutOverrides([$field]);
            }
            /** @var ReleasePatch $filePatch */
            $filePatch = array_diff_key($patch, array_flip($reset));
            if (array_key_exists('quality_name', $filePatch)) {
                $key = $target?->qualityKey($filePatch['quality_name'] ?? '') ?? $state->remote->qualityKey($filePatch['quality_name'] ?? '');
                $choice = $target?->choices()[$key] ?? $state->remote->choices()[$key] ?? null;
                if ($choice !== null) {
                    $filePatch = [...$filePatch, ...$choice->releasePatch()];
                } elseif ($target !== null && $updateRemote) {
                    return Result::invalidArgumentFailure('The selected quality is unavailable in ' . LogText::name($target->connectionName()) . '.');
                }
            }
            $facts = $facts->withChanged($filePatch);
            if ($updateRemote && $target !== null) {
                $prepared = $this->remote->prepare($target, $facts, array_keys($filePatch))->log($this->resultHandler, __METHOD__);
                if ($prepared->isFailure()) {
                    return $prepared;
                }
                $changes[$id] = $prepared->getValue();
                $facts = $changes[$id]->facts;
                $pushed[$id] = $changes[$id]->pushed;
                $localOnly += $changes[$id]->fields === [] ? 1 : 0;
            } else {
                $localOnly++;
            }
            $updates[$id] = ['media_file_id' => $id, 'facts' => $facts,
                'parsed_from' => $state->local[$id]['parsed_from'] ?: basename($path)];
        }
        $saved = $this->releases->saveEdited(array_values($updates), DbClock::now())->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $saved;
        }
        $report = $updateRemote ? $this->remote->update($state->remote, $changes) : ['updated' => [], 'failed' => []];
        $this->releaseRemoteFields($updates, $pushed, $report['updated']);
        if ($updateRemote && array_intersect(array_keys($patch), ['quality_name', 'release_group', 'edition', 'proper', 'repack', 'version', 'revision_real']) !== []) {
            foreach ($state->remote->connectedIds as $id) {
                if (isset($state->remote->unavailable[$id])) {
                    $report['failed'][$id] = $state->remote->unavailable[$id];
                }
            }
        }
        return Result::successWithObject(new ReleaseEditOutcome($saved->getValue(), count($report['updated']), $localOnly, $report['failed']));
    }

    /**
     * Clears the override on each field a remote accepted, so the remote value leads again.
     *
     * The first save marks them as overrides, so a failed update still keeps the local value.
     *
     * @param array<int, array{media_file_id: int, facts: ReleaseFacts, parsed_from: string}> $updates
     * @param array<int, list<string>> $pushed
     * @param list<int> $updated
     */
    private function releaseRemoteFields(array $updates, array $pushed, array $updated): void
    {
        $released = [];
        foreach ($updated as $id) {
            if (($pushed[$id] ?? []) !== [] && isset($updates[$id])) {
                $released[] = [...$updates[$id], 'facts' => $updates[$id]['facts']->withoutOverrides($pushed[$id])];
            }
        }
        if ($released !== []) {
            $this->releases->saveEdited($released, DbClock::now())->log($this->resultHandler, __METHOD__);
        }
    }
}
