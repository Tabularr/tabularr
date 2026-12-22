<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Models\Result;
use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\ManagedFileRecord;
use App\MediaManager\FileRecords\MediaManagerFileRecords;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RecordBeforeRename;
use App\MediaManager\FileRecords\TitleFileRecords;

/** A media manager that has the records a test gives it, and notes what it is asked. */
final class FakeFileRecords implements MediaManagerFileRecords
{
    /** @var list<string> The title folders whose records were read. */
    public array $reads = [];

    /** @var list<array{string, list<OwedFileRecord>}> */
    public array $putBack = [];

    /** Why it does not answer, or '' while it does. */
    public string $silent = '';

    /** @var list<int> The records that are on no episode, as Sonarr keeps a file's record after its episode went to another file. */
    public array $onNothing = [];

    /**
     * @param array<string, int> $records The record's ID of each path, which is also its episode's ID and its group.
     * @param bool $changesTogether Whether it answers as Lidarr does for an album.
     */
    public function __construct(public array $records = [], private readonly bool $changesTogether = false) {}

    #[\Override]
    public function types(): array
    {
        return ['sonarr'];
    }

    #[\Override]
    public function read(string $titlePath): Result
    {
        $this->reads[] = $titlePath;
        if ($this->silent !== '') {
            return Result::dependencyFailure($this->silent);
        }
        $byPath = [];
        $paths = [];
        foreach ($this->records as $path => $id) {
            $key = \App\Core\Utils\PathNormalizer::onDiskKey($path);
            $byPath[$key] = [new ManagedFileRecord($id, in_array($id, $this->onNothing, true) ? [] : [$id], new FileRecordDetails(releaseGroup: 'G' . $id))];
            $paths[$key] = $path;
        }

        return Result::successWithObject(new TitleFileRecords(1, 7, 'Lab Sonarr', $byPath, $paths, $this->changesTogether));
    }

    #[\Override]
    public function putBack(string $titlePath, array $files): Result
    {
        $this->putBack[] = [$titlePath, $files];
        if ($this->silent !== '') {
            return Result::dependencyFailure($this->silent . '.');
        }
        // Each file has the details its earlier record gives it, and the group "given" in place of its own.
        $kept = [];
        foreach ($files as $file) {
            $before = $file->undoes !== null ? $file->undoes->before : $file->own?->details;
            if ($before !== null) {
                $kept[$file->newPath] = new RecordBeforeRename($before, $file->undoes !== null ? $before : $before->with(['releaseGroup' => 'given']));
            }
        }

        return Result::successWithArray($kept);
    }
}
