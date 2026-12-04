<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\MediaManager\Models\MediaManagerTitleRemoval;

/**
 * One title's removal from its media manager, resolved before any of its files moves.
 *
 * {@see \App\Connections\Servarr\Updates\ServarrTitleRemovalProcessor::plan()} builds it from the title
 * path and the synced satellite row, and
 * {@see \App\Connections\Servarr\Updates\ServarrTitleRemovalProcessor::remove()} sends it once every file
 * of the title is in the trash. The item id belongs to the connection the context names.
 */
final readonly class TitleRemovalPlan implements MediaManagerTitleRemoval
{
    public function __construct(
        public string $titlePath,
        public ServarrContext $context,
        public int $itemId,
        public ?string $foreignAlbumId,
        public bool $addExclusion,
    ) {}

    public function type(): string
    {
        return $this->context->getType();
    }

    public function titlePath(): string
    {
        return $this->titlePath;
    }

    /** The product name a log line or a file report uses, as `Lidarr`. */
    public function serviceName(): string
    {
        return ConnectionTypeCatalog::label($this->context->getType());
    }
}
