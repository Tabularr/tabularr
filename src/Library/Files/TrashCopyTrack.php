<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The subtitle track a backup copy holds, as it was when the task took it out of its container.
 * A later Restore names the file it writes by it, because by then the container may have
 * relabeled or converted the track.
 */
final readonly class TrashCopyTrack
{
    public function __construct(
        public string $language,
        public string $format,
        public bool   $forced,
        public bool   $sdh,
        public string $title = '',
    ) {}

    /**
     * The stored shape, which holds the track's title only when it has one.
     *
     * @return array{language: string, format: string, forced: bool, sdh: bool, title?: string}
     */
    public function toArray(): array
    {
        return ['language' => $this->language, 'format' => $this->format, 'forced' => $this->forced, 'sdh' => $this->sdh]
            + ($this->title !== '' ? ['title' => $this->title] : []);
    }

    /** The stored form, `track_json`. */
    public function toJson(): ?string
    {
        return Json::encodeValue($this->toArray());
    }

    /** The track a stored `track_json` describes, or null for none or a value it cannot read. */
    public static function fromJson(?string $json): ?self
    {
        return $json === null || $json === '' ? null : self::fromValue(Json::decodeValue($json, $problem));
    }

    /**
     * The track an item data entry or a stored column describes, or null for anything that is
     * not an array holding `language` and `format`.
     */
    public static function fromValue(mixed $value): ?self
    {
        if (!is_array($value) || !isset($value['language'], $value['format'])) {
            return null;
        }

        return new self(
            Cast::toString($value['language']),
            Cast::toString($value['format']),
            Cast::toBool($value['forced'] ?? false),
            Cast::toBool($value['sdh'] ?? false),
            Cast::toString($value['title'] ?? ''),
        );
    }
}
