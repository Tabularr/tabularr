<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\NameMark;
use App\Core\Files\FreshFileStat;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;

/**
 * Reads an MKV's track properties and title with mkvmerge, around an in-place edit and before writing
 * them back. mkvmerge is read rather than the library's MediaInfo, because MediaInfo reports
 * neither the commentary flags nor a property that is absent from the file.
 */
class TrackPropertyRecorder
{
    /** Each snapshot field and the mkvmerge property it reads. */
    private const array PROPERTIES = [
        'title'            => 'track_name',
        'language'         => 'language',
        'language_ietf'    => 'language_ietf',
        'default'          => 'default_track',
        'forced'           => 'forced_track',
        'enabled'          => 'enabled_track',
        'hearing_impaired' => 'flag_hearing_impaired',
        'visual_impaired'  => 'flag_visual_impaired',
        'commentary'       => 'flag_commentary',
        'original'         => 'flag_original',
    ];

    /** The fields that hold text, where an absent property reads as null. */
    private const array TEXT_FIELDS = ['title', 'language', 'language_ietf'];

    /** The flags Matroska reads as on when the file does not write them. */
    private const array ON_WHEN_ABSENT = ['default', 'enabled'];

    public function __construct(
        private readonly MkvMergeProvider $mkvMergeProvider,
        private readonly LoggerInterface  $logger,
        private readonly ResultHandler    $resultHandler,
    ) {}

    /**
     * The file's track properties, keyed as {@see MkvPropEditProcessor::trackKey()} keys a track,
     * which is its UID, or its position in the file when it has none. A track whose position is a
     * key of `$keyedAs` keeps that key even when it has a UID now, because mkvpropedit gives every
     * track a UID when it edits a file whose tracks had none, and the record of the edit names a
     * track as the snapshot before it did.
     *
     * @param array<array-key, mixed> $keyedAs A snapshot taken before an edit, or none.
     * @return Result<array<array-key, array<string, bool|string|null>>>
     */
    public function read(string $path, array $keyedAs = []): Result
    {
        $metadata = $this->mkvMergeProvider->readFresh($path)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            return Result::commandFailure('Could not read the track properties')->withCause($metadata);
        }

        return Result::successWithArray(self::snapshot($metadata->getValue(), $keyedAs));
    }

    /**
     * Leave the record of a finished edit on the item for the run history. A file that cannot be
     * read back keeps its edit and has no record, so File History says no copy was kept.
     *
     * @param array<array-key, array<string, bool|string|null>> $before
     */
    public function recordEdit(TaskRunFile $item, array $before): void
    {
        $path = $item->getEffectivePath();
        $after = $this->read($path, $before);
        $stat = $this->fileStat($path);
        if ($after->isFailure() || $stat === null) {
            $this->logger->warning(NameMark::fromStars('The tracks were edited, but *File History* cannot write them back: ') . LogText::path($path), LogCategory::forClass(self::class));
            return;
        }

        /** @var array<array-key, array<string, bool|string|null>> $snapshot */
        $snapshot = $after->getValue();
        $revert = TrackPropertyRevert::between($before, $snapshot, $stat['size'], $stat['mtime']);
        if ($revert !== null) {
            $item->setItemDataValue(TrackPropertyRevert::ITEM_KEY, $revert->toArray());
        }
    }

    /**
     * The file's size and modification time, read fresh through {@see FreshFileStat}.
     *
     * @return array{size: int, mtime: int}|null
     */
    public function fileStat(string $path): ?array
    {
        return FreshFileStat::of($path);
    }

    /**
     * The snapshot of an `mkvmerge -J` document, each track by its UID, or by `#N` for the Nth track
     * when it has none, and the segment's title under {@see TrackPropertyRevert::SEGMENT}. mkvmerge
     * numbers a Matroska file's tracks from 0 in the order the file lists them, so the Nth track is
     * the one mkvmerge numbers N - 1. A track whose `#N` is a key of `$keyedAs` is kept under it
     * whether or not it has a UID. It is pure.
     *
     * @param array<array-key, mixed> $metadata
     * @param array<array-key, mixed> $keyedAs
     * @return array<array-key, array<string, bool|string|null>>
     */
    public static function snapshot(array $metadata, array $keyedAs = []): array
    {
        $container = is_array($metadata['container'] ?? null) ? $metadata['container'] : [];
        $segment = is_array($container['properties'] ?? null) ? $container['properties'] : [];
        $title = $segment['title'] ?? null;
        $snapshot = [TrackPropertyRevert::SEGMENT => ['title' => $title === null ? null : Cast::toString($title)]];
        $tracks = $metadata['tracks'] ?? null;
        foreach (is_array($tracks) ? $tracks : [] as $track) {
            $properties = is_array($track) && is_array($track['properties'] ?? null) ? $track['properties'] : [];
            $id = is_array($track) && is_int($track['id'] ?? null) ? $track['id'] : null;
            $uid = Cast::toString($properties['uid'] ?? '');
            if ($uid === '' && $id === null) {
                continue;
            }
            $position = MkvPropEditProcessor::trackKey(null, ($id ?? 0) + 1);
            $key = $id !== null && array_key_exists($position, $keyedAs) ? $position : MkvPropEditProcessor::trackKey($uid, ($id ?? 0) + 1);
            $fields = [];
            foreach (self::PROPERTIES as $field => $property) {
                $value = $properties[$property] ?? null;
                $fields[$field] = in_array($field, self::TEXT_FIELDS, true)
                    ? ($value === null ? null : Cast::toString($value))
                    : ($value === null ? in_array($field, self::ON_WHEN_ABSENT, true) : $value === true);
            }
            $snapshot[$key] = $fields;
        }

        return $snapshot;
    }
}
