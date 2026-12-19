<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * One source track as the rewritten file will carry it, in the source's position.
 *
 * `properties` has every field set: the source's values with the change laid over them.
 * A track with no content path is copied from the source.
 */
final readonly class PlannedTrack
{
    public function __construct(
        public ContainerTrack $source,
        public ?string $contentPath,
        public TrackProperties $properties,
    ) {}

    /** The plan for one source track with no change applied. */
    public static function unchanged(ContainerTrack $source): self
    {
        return new self($source, null, $source->properties);
    }

    /**
     * The plan for every track of a layout in file order, with the changes applied.
     *
     * A change that names no track, a track that is not a subtitle, a track whose UID
     * differs from the one expected, or a track named twice fails the whole plan.
     *
     * @param list<TrackRewrite> $rewrites
     * @return Result<list<PlannedTrack>>
     */
    public static function forLayout(ContainerLayout $layout, array $rewrites): Result
    {
        /** @var array<int, PlannedTrack> $changed */
        $changed = [];
        foreach ($rewrites as $rewrite) {
            $track = $rewrite->resolve($layout);
            if ($track === null) {
                return Result::invalidArgumentFailure('The video has no ' . $rewrite->describe() . '.', LogLevel::Error);
            }
            if (!$track->isSubtitle()) {
                return Result::invalidArgumentFailure(ucfirst($rewrite->describe()) . ' is not a subtitle track: ' . $track->describe() . '.', LogLevel::Error);
            }
            // ffprobe reads no UID, so a layout it read is checked by the index and the file's fingerprint alone.
            if ($rewrite->expectedUid !== '' && !$layout->readWithFfprobe && $rewrite->expectedUid !== $track->uid) {
                return Result::invalidArgumentFailure(
                    ucfirst($rewrite->describe()) . ' has UID ' . $track->uid . ', and the change was made for UID ' . $rewrite->expectedUid . '.',
                    LogLevel::Error,
                );
            }
            if (isset($changed[$track->index])) {
                return Result::invalidArgumentFailure('Track ' . $track->index . ' is changed twice.', LogLevel::Error);
            }
            $changed[$track->index] = new self($track, $rewrite->contentPath, $rewrite->properties->over($track->properties));
        }

        $plan = [];
        foreach ($layout->tracks as $track) {
            $plan[] = $changed[$track->index] ?? self::unchanged($track);
        }

        return Result::successWithArray($plan);
    }

    public function replacesContent(): bool
    {
        return $this->contentPath !== null;
    }

    /** True when the planned properties differ from the source track's own. */
    public function changesProperties(): bool
    {
        return $this->properties->differencesFrom($this->source->properties) !== [];
    }

    /** True when the rewritten file carries this track differently from the source. */
    public function isChanged(): bool
    {
        return $this->replacesContent() || $this->changesProperties();
    }
}
