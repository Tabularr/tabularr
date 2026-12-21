<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Resolution;

use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Utils\PathNormalizer;

/**
 * The series or the movie that a run over files read for a title whose files it renames, so the
 * run asks Sonarr or Radarr for it once before the files move and once after the library scan,
 * rather than at each of the four steps that need it.
 *
 * A rename keeps the records of a title's files before they move, has Sonarr or Radarr scan the
 * title, gives the records back, and reads the title again into Tabularr's library. Keeping the
 * records and sending the library scan need only which series or movie holds the title folder, so
 * the scan takes the item that keeping the records read. The item is forgotten once the library
 * scan is asked for, because the scan gives a renamed file a new ID, and Radarr names the file it
 * shows by its ID, so giving the records back reads the item again and the read into the library
 * takes that answer. A change that a person or Sonarr made while the run waited for the scan is
 * therefore in both, and the records themselves are read anew at every step.
 *
 * Only the code that keeps the records remembers an item, and only while a run is open, which
 * {@see \App\Connections\Servarr\Updates\ServarrSyncCoordinator} opens and closes, so every other
 * read of a series or a movie asks as it does without a run.
 */
final class ServarrRunTitleReads
{
    private bool $isOpen = false;

    /** @var array<string, array<string, array<string, mixed>>> The item each title folder is held by, by folder and connection. */
    private array $items = [];

    /** Opens a run, which remembers nothing yet. */
    public function open(): void
    {
        $this->isOpen = true;
        $this->items = [];
    }

    /** Closes the run and forgets what it read. */
    public function close(): void
    {
        $this->isOpen = false;
        $this->items = [];
    }

    /**
     * Keeps the item that holds the title folder for the rest of the open run, as the service answered it.
     *
     * @param array<string, mixed> $item
     */
    public function remember(ServarrContext $context, string $titlePath, array $item): void
    {
        if ($this->isOpen) {
            $this->items[PathNormalizer::onDiskKey($titlePath)][self::connection($context)] = $item;
        }
    }

    /**
     * The item this run read for the title folder, or null when it read none or no run is open.
     *
     * @return array<string, mixed>|null
     */
    public function recall(ServarrContext $context, string $titlePath): ?array
    {
        return $this->isOpen ? $this->items[PathNormalizer::onDiskKey($titlePath)][self::connection($context)] ?? null : null;
    }

    /** Forgets the item of the title folder, so the next step reads it again. */
    public function forget(ServarrContext $context, string $titlePath): void
    {
        unset($this->items[PathNormalizer::onDiskKey($titlePath)][self::connection($context)]);
    }

    /** Forgets what every connection's item of the title folder was, once a library scan of it is asked for. */
    public function forgetTitle(string $titlePath): void
    {
        unset($this->items[PathNormalizer::onDiskKey($titlePath)]);
    }

    private static function connection(ServarrContext $context): string
    {
        return ($context->getDbId() ?? 0) . '|' . $context->getConnectionKey();
    }
}
