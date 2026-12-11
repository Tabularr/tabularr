<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockItem;
use App\MediaServer\MetadataLocks\LockItemKind;
use App\MediaServer\MetadataLocks\MediaServerMetadataLocks;
use Closure;

/** A media server with field locks in memory, which answers as Plex 1.43.3 did in the lab. */
final class FakeMetadataLocks implements MediaServerMetadataLocks
{
    public string $id = 'server-a';

    /** @var array<array-key, LockItem> */
    public array $held = [];

    /** @var list<string> every write, as "lock 4 episode 5101,5102 title,summary" */
    public array $writes = [];

    /** @var list<list<string>> the items of every read that named one */
    public array $reads = [];

    public bool $silent = false;

    /** The kind of failure a silent server gives, null for none. */
    public ?\App\Connections\Registry\ConnectionFailure $silentAs = null;

    /** How many times the server was asked for its own id. */
    public int $identified = 0;

    /** How many reads still answer, null for all. */
    public ?int $readsLeft = null;

    /** @var list<string> items that take no lock */
    public array $stubborn = [];

    /** Fails every write after the server took it. */
    public bool $lostAnswer = false;

    /** Fails every write before the server took it, as one that lands once the server is less busy. */
    public bool $late = false;

    public ?Closure $beforeWrite = null;

    /** Runs after a write was taken and before it is answered. */
    public ?Closure $afterWrite = null;

    /** Runs before a read is answered, with its number, the first being 1. */
    public ?Closure $beforeRead = null;

    public function types(): array
    {
        return ['plex'];
    }

    public function serverId(Connection $connection, string $baseUrl): Result
    {
        $this->identified++;
        if ($this->silent) {
            return $this->silentAs === null ? Result::dependencyFailure('No answer.') : Result::dependencyFailure('No answer.')->withFailureReason($this->silentAs);
        }

        return Result::successWithString($this->id);
    }

    public function items(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        if ($remoteIds === []) {
            return Result::successWithArray([]);
        }
        $this->reads[] = $remoteIds;
        if ($this->beforeRead !== null) {
            ($this->beforeRead)(count($this->reads));
        }
        if ($this->readsLeft !== null && $this->readsLeft-- <= 0) {
            return Result::dependencyFailure('No answer.');
        }

        return Result::successWithArray(array_intersect_key($this->held, array_flip($remoteIds)));
    }

    public function set(Connection $connection, string $baseUrl, string $libraryId, LockItemKind $kind, array $remoteIds, array $fields, bool $locked): Result
    {
        if ($this->beforeWrite !== null) {
            ($this->beforeWrite)();
        }
        $this->writes[] = implode(' ', [$locked ? 'lock' : 'unlock', $libraryId, $kind->value, implode(',', $remoteIds), implode(',', array_map(static fn(LockField $field): string => $field->value, $fields))]);
        if ($this->late) {
            return Result::dependencyFailure('No answer.');
        }
        foreach ($remoteIds as $remoteId) {
            $item = $this->held[$remoteId] ?? null;
            if ($item !== null && $item->libraryId === $libraryId && $item->kind === $kind && !in_array($remoteId, $this->stubborn, true)) {
                $this->change($remoteId, locked: $locked ? [...$item->locked, ...$fields] : array_values(array_filter($item->locked, static fn(LockField $field): bool => !in_array($field, $fields, true))));
            }
        }
        if ($this->afterWrite !== null) {
            ($this->afterWrite)();
        }

        return $this->lostAnswer ? Result::dependencyFailure('No answer.') : Result::success();
    }

    /** @param list<LockField>|null $locked */
    public function change(string $remoteId, ?string $guid = null, ?string $title = null, ?string $summary = null, ?array $locked = null): void
    {
        $item = $this->held[$remoteId];
        $this->held[$remoteId] = new LockItem(
            $remoteId,
            $item->kind,
            $item->libraryId,
            $guid ?? $item->guid,
            $title ?? $item->title,
            $summary ?? $item->summary,
            $locked ?? $item->locked,
            $item->seasonId,
            $item->showId,
            $item->paths,
            $item->season,
            $item->number,
            $item->episodes,
            $guid === null ? $item->known : str_starts_with($guid, 'plex://'),
        );
    }

    /** @return list<string> the locked fields, as "5101 title" */
    public function locked(): array
    {
        $locked = [];
        foreach ($this->held as $item) {
            foreach ($item->locked as $field) {
                $locked[] = $item->remoteId . ' ' . $field->value;
            }
        }
        sort($locked);

        return array_values(array_unique($locked));
    }
}
