<?php

declare(strict_types=1);

namespace Tests\Support\Connections\FakeServer;

use App\Config\Model\MediaKind;
use App\Core\Models\Result;
use App\MediaServer\Sync\MediaServerLibrary;
use App\MediaServer\Sync\MediaServerLibraryWalk;
use App\MediaServer\Sync\MediaServerSatelliteWriter;
use App\MediaServer\Sync\MediaServerSyncAdapter;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\Sync\MediaServerSyncRun;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use stdClass;

/**
 * The sync adapter of `fakeserver`, over the movie libraries a test sets in {@see $libraries}.
 *
 * A walk writes a file and a title row for every item whose file the app tracks, through the
 * real satellite writer, so each row carries the run's service. A targeted fetch restamps the
 * title of each stored remote id it is asked for. Every call is recorded.
 *
 * @implements MediaServerSyncAdapter<stdClass, stdClass>
 */
final class FakeServerSyncAdapter implements MediaServerSyncAdapter
{
    /** @var list<array{id: string, name: string, location: string, items: array<string, string>}> each item maps a file path to its remote id */
    public array $libraries = [];

    /** @var list<string> the calls made, in order */
    public array $calls = [];

    /** @var list<string> library ids walked, in order */
    public array $walked = [];

    /** @var list<string> the remote ids a targeted fetch was asked for, in order */
    public array $targetedRemoteIds = [];

    /** @var list<MediaServerSyncRequest> the requests options were built from, in order */
    public array $requests = [];

    public function __construct(private readonly MediaServerSatelliteWriter $writer) {}

    public function types(): array
    {
        return [FakeServerModule::TYPE];
    }

    public function locateTitles(MediaServerSyncRun $run, array $titles): array
    {
        $this->calls[] = 'locateTitles';
        $out = [];
        foreach ($titles as $id => $title) {
            foreach ($this->libraries as $library) {
                foreach ($library['items'] as $path => $remoteId) {
                    if (\App\MediaServer\Support\MediaServerTitleLocation::matches($run->pathMapper, [dirname($path)], $title['title_path'])) {
                        $out[$id][] = ['remote_id' => $remoteId, 'library_type' => MediaKind::Movie->titleKind(), 'remote_library_id' => $library['id']];
                    }
                }
            }
        }
        return $out;
    }

    /** Forgets every recorded call, so a test can read only what its next pass did. */
    public function forgetCalls(): void
    {
        $this->calls = [];
        $this->walked = [];
        $this->targetedRemoteIds = [];
        $this->requests = [];
    }

    public function optionsFor(MediaServerSyncRequest $request): stdClass
    {
        $this->requests[] = $request;

        return new stdClass();
    }

    /** @var int how many times the pipeline asked the server for its id */
    public int $confirms = 0;

    public function confirmServer(MediaServerSyncRun $run): void
    {
        $this->confirms++;
    }

    public function openWalk(MediaServerSyncRun $run, object $options): stdClass
    {
        $this->calls[] = 'openWalk';

        return new stdClass();
    }

    /** @return Result<list<MediaServerLibrary>> */
    public function listLibraries(MediaServerSyncRun $run): Result
    {
        $this->calls[] = 'listLibraries';
        $libraries = [];
        foreach ($this->libraries as $library) {
            $libraries[] = new MediaServerLibrary($library['id'], $library['name'], 'FakeServer/' . $library['name'], MediaKind::Movie, 'movie', [$library['location']], []);
        }

        return Result::successWithArray($libraries);
    }

    public function reportedState(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, bool $respectWatermark): ?MediaServerLibraryState
    {
        return null;
    }

    public function libraryState(MediaServerSyncRun $run, MediaServerLibrary $library): ?MediaServerLibraryState
    {
        return null;
    }

    public function libraryScannedThrough(MediaServerLibraryState $state): ?int
    {
        return null;
    }

    public function libraryScanStamp(MediaServerSyncRun $run, MediaServerLibraryState $state): string
    {
        return '';
    }

    public function walkLibrary(object $session, MediaServerSyncRun $run, MediaServerLibrary $library, ?MediaServerLibraryState $stored, ?MediaServerLibraryState $reported): MediaServerLibraryWalk
    {
        $this->walked[] = $library->id;
        foreach ($this->itemsOf($library->id) as $path => $remoteId) {
            $this->write($run, $library->id, $path, $remoteId);
        }

        return MediaServerLibraryWalk::complete($reported);
    }

    public function finishWalks(object $session, MediaServerSyncRun $run): void
    {
        $this->calls[] = 'finishWalks';
    }

    public function syncTargetedTitles(MediaServerSyncRun $run, array $resolved, object $options): array
    {
        $this->calls[] = 'syncTargetedTitles';
        $fetched = [];
        foreach ($resolved as $titleId => $title) {
            foreach ($title['remote_items'] as $item) {
                $this->targetedRemoteIds[] = $item['remote_id'];
                $this->writer->writeTitle($run, $titleId, [
                    'remote_id' => $item['remote_id'],
                    'remote_library_id' => $item['remote_library_id'],
                    'library_type' => 'movie',
                ]);
                $fetched[] = ['media_title_id' => $titleId, 'remote_library_id' => $item['remote_library_id']];
            }
        }

        return $fetched;
    }

    /** @return array<string, string> */
    private function itemsOf(string $libraryId): array
    {
        foreach ($this->libraries as $library) {
            if ($library['id'] === $libraryId) {
                return $library['items'];
            }
        }

        return [];
    }

    private function write(MediaServerSyncRun $run, string $libraryId, string $path, string $remoteId): void
    {
        $targets = $this->writer->writeFiles($run, [[
            'path' => $path,
            'data' => ['remote_id' => $remoteId, 'remote_file_id' => $remoteId . '-file', 'remote_library_id' => $libraryId],
        ]]);
        foreach ($targets as $target) {
            $this->writer->writeTitle($run, $target['media_title_id'], [
                'remote_id' => $remoteId,
                'remote_library_id' => $libraryId,
                'library_type' => 'movie',
            ]);
        }
    }
}
