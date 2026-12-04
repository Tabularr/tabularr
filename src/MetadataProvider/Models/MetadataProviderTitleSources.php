<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

use App\Config\Model\MediaKind;

/**
 * One title and the external ids each of its sources holds, as a metadata provider pass reads
 * them from the satellites rather than the canonical columns.
 *
 * Reading the satellites keeps a provider from anchoring a title to an id the merge took from
 * the provider itself. `$managerTitle` and `$managerYear` are the media manager's name and year
 * of the title, '' and null when no media manager holds it. `$managerKey` names the manager's
 * entry, so two titles with different keys are two titles to the manager. `$fileIds` holds the ids
 * of the title's NFO file that may anchor it, which stay out of `$idsBySource` because a file never
 * outranks, flags, or witnesses a source.
 */
final readonly class MetadataProviderTitleSources
{
    /**
     * @param array<string, array<value-of<ExternalIdScheme>, string>> $idsBySource The ids each
     *        source holds, keyed by `MetadataSource` value, in the order the provider asks them.
     * @param array<string, string> $fileIds The NFO file's ids by scheme.
     */
    public function __construct(
        public int $mediaTitleId,
        public MediaKind $kind,
        public string $titlePath,
        public array $idsBySource,
        public string $managerTitle = '',
        public ?int $managerYear = null,
        public string $managerKey = '',
        public array $fileIds = [],
    ) {}

    /** @param array<string, string> $fileIds */
    public function withFileIds(array $fileIds): self
    {
        return new self($this->mediaTitleId, $this->kind, $this->titlePath, $this->idsBySource, $this->managerTitle, $this->managerYear, $this->managerKey, $fileIds);
    }
}
