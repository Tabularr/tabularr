<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Core\Utils\Cast;
use App\Tasks\Batch\Results\OutputKind;

/**
 * One file a staged output moves when the user accepts it.
 *
 * `tempPath` is where the file is now: a verified output in `<source dir>/.tmp/` for a
 * part, replacement or in-place rewrite, and the original's live path for {@see StagedFileRole::Archive}.
 * `finalPath` is where Accept moves it. `kind` is the {@see OutputKind} Accept declares for
 * it, and null for a replacement or in-place rewrite, whose identity transition
 * `FileInstaller` records rather than a declared kind. A part carries its start and length
 * in the original, in seconds, so the Staged Files page can play from the cut. `probe` is
 * the output's container, duration and tracks, read when it was staged, and null for the
 * archive entry or an output that could not be read. `sourceSize`, `sourceMtime` and
 * `sourceIdentity` are an archived file as it was when staged, where the install must refuse a
 * changed one by {@see FileStamp}, and `sourceEdges` its edge hash where its mount numbers no
 * files that last, kept as hex. An entry that replaces the original and records no size of its
 * own keeps the original's edge hash in `sourceEdges` instead, because the row's own columns hold
 * only the original's size and modified time. `fromPath` is the file a {@see StagedFileRole::PartSidecar}
 * was cut from, which the install names so the original subtitle's New Subtitles row reaches
 * each part's subtitle. `addedSubtitles` holds the places of the subtitle tracks the task added to a
 * replacement, as {@see \App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts::$added} counts
 * them, so Accept keeps them out of New Subtitles.
 */
final readonly class StagedFile
{
    /** @param list<int> $addedSubtitles */
    public function __construct(
        public string         $tempPath,
        public string         $finalPath,
        public StagedFileRole $role,
        public ?OutputKind    $kind = null,
        public ?float         $startSeconds = null,
        public ?float         $lengthSeconds = null,
        public ?StagedOutputProbe $probe = null,
        public ?int           $sourceSize = null,
        public ?int           $sourceMtime = null,
        public ?int           $sourceIdentity = null,
        public ?string        $fromPath = null,
        public ?string        $sourceEdges = null,
        public array          $addedSubtitles = [],
    ) {}

    /** The edge hash of `$stamp` as an entry keeps it, in hex, or null when the stamp has none. */
    public static function edgesOf(?FileStamp $stamp): ?string
    {
        return $stamp?->edges === null ? null : bin2hex($stamp->edges);
    }

    /** The archived file as it was when staged, or null for an entry that recorded none. */
    public function sourceStamp(): ?FileStamp
    {
        if ($this->sourceSize === null || $this->sourceMtime === null) {
            return null;
        }
        $edges = $this->sourceEdges !== null && ctype_xdigit($this->sourceEdges) && strlen($this->sourceEdges) % 2 === 0 ? hex2bin($this->sourceEdges) : false;

        return new FileStamp($this->sourceSize, $this->sourceMtime, $this->sourceIdentity, $edges === false ? null : $edges);
    }

    /**
     * The original's edge hash, in binary, when this entry replaces the original and keeps it, or
     * null.
     */
    public function originalEdges(): ?string
    {
        if (!$this->role->replaces() || $this->sourceSize !== null || $this->sourceEdges === null) {
            return null;
        }
        $edges = ctype_xdigit($this->sourceEdges) && strlen($this->sourceEdges) % 2 === 0 ? hex2bin($this->sourceEdges) : false;

        return $edges === false ? null : $edges;
    }

    /** This entry with the original's edge hash, when it replaces the original and keeps none yet. */
    public function withOriginalEdges(?string $edgesHex): self
    {
        if ($edgesHex === null || !$this->role->replaces() || $this->sourceSize !== null || $this->sourceEdges !== null) {
            return $this;
        }

        return new self($this->tempPath, $this->finalPath, $this->role, $this->kind, $this->startSeconds, $this->lengthSeconds, $this->probe, $this->sourceSize, $this->sourceMtime, $this->sourceIdentity, $this->fromPath, $edgesHex, $this->addedSubtitles);
    }

    public function withProbe(?StagedOutputProbe $probe): self
    {
        return new self($this->tempPath, $this->finalPath, $this->role, $this->kind, $this->startSeconds, $this->lengthSeconds, $probe, $this->sourceSize, $this->sourceMtime, $this->sourceIdentity, $this->fromPath, $this->sourceEdges, $this->addedSubtitles);
    }

    public function withFinalPath(string $finalPath): self
    {
        return new self($this->tempPath, $finalPath, $this->role, $this->kind, $this->startSeconds, $this->lengthSeconds, $this->probe, $this->sourceSize, $this->sourceMtime, $this->sourceIdentity, $this->fromPath, $this->sourceEdges, $this->addedSubtitles);
    }

    public function withTempPath(string $tempPath): self
    {
        return new self($tempPath, $this->finalPath, $this->role, $this->kind, $this->startSeconds, $this->lengthSeconds, $this->probe, $this->sourceSize, $this->sourceMtime, $this->sourceIdentity, $this->fromPath, $this->sourceEdges, $this->addedSubtitles);
    }

    /** @return array{temp_path: string, final_path: string, role: string, kind: string|null, start_seconds: float|null, length_seconds: float|null, probe: array<string, mixed>|null, source_size: int|null, source_mtime: int|null, source_identity: int|null, from_path: string|null, source_edges: string|null, added_subtitles?: list<int>} */
    public function toArray(): array
    {
        return [
            'temp_path'      => $this->tempPath,
            'final_path'     => $this->finalPath,
            'role'           => $this->role->value,
            'kind'           => $this->kind?->value,
            'start_seconds'  => $this->startSeconds,
            'length_seconds' => $this->lengthSeconds,
            'probe'          => $this->probe?->toArray(),
            'source_size'    => $this->sourceSize,
            'source_mtime'   => $this->sourceMtime,
            'source_identity' => $this->sourceIdentity,
            'from_path'      => $this->fromPath,
            'source_edges'   => $this->sourceEdges,
        ] + ($this->addedSubtitles === [] ? [] : ['added_subtitles' => $this->addedSubtitles]);
    }

    /**
     * The file a stored entry describes, or null for an entry that names no temp path or
     * an unknown role.
     *
     * @param array<mixed> $entry
     */
    public static function fromArray(array $entry): ?self
    {
        $tempPath = Cast::toString($entry['temp_path'] ?? null);
        $role = StagedFileRole::tryFrom(Cast::toString($entry['role'] ?? null));
        if ($tempPath === '' || $role === null) {
            return null;
        }

        return new self(
            tempPath     : $tempPath,
            finalPath    : Cast::toString($entry['final_path'] ?? null),
            role         : $role,
            kind         : OutputKind::tryFrom(Cast::toString($entry['kind'] ?? null)),
            startSeconds : Cast::toFloatOrNull($entry['start_seconds'] ?? null),
            lengthSeconds: Cast::toFloatOrNull($entry['length_seconds'] ?? null),
            probe        : StagedOutputProbe::fromArray($entry['probe'] ?? null),
            sourceSize   : Cast::toIntOrNull($entry['source_size'] ?? null),
            sourceMtime  : Cast::toIntOrNull($entry['source_mtime'] ?? null),
            sourceIdentity: Cast::toIntOrNull($entry['source_identity'] ?? null),
            fromPath     : is_string($entry['from_path'] ?? null) && $entry['from_path'] !== '' ? $entry['from_path'] : null,
            sourceEdges  : is_string($entry['source_edges'] ?? null) && $entry['source_edges'] !== '' ? $entry['source_edges'] : null,
            addedSubtitles: array_values(array_filter(is_array($entry['added_subtitles'] ?? null) ? $entry['added_subtitles'] : [], is_int(...))),
        );
    }
}
