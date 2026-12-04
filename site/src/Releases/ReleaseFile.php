<?php

declare(strict_types=1);

namespace Site\Releases;

/**
 * One file a platform offers: its name, an optional detail such as `64-bit`, its size in
 * bytes, its SHA-256 and the URL it downloads from.
 */
final readonly class ReleaseFile
{
    /** @var array<string, Fields::*> */
    public const array KEYS = [
        'name'   => Fields::TEXT,
        'detail' => Fields::OPTIONAL,
        'size'   => Fields::TEXT,
        'sha256' => Fields::TEXT,
        'url'    => Fields::TEXT,
    ];

    public function __construct(
        public string $name,
        public string $detail,
        public int $size,
        public string $sha256,
        public string $url,
    ) {}

    /**
     * The size in the largest unit that keeps it at or above one, such as `48.2 MB`.
     */
    public function sizeLabel(): string
    {
        return self::label($this->size);
    }

    /**
     * A size in bytes in the largest unit that keeps it at or above one, as the site writes every size.
     */
    public static function label(int $bytes): string
    {
        $size  = (float) $bytes;
        $units = ['bytes', 'KB', 'MB', 'GB'];
        $unit  = 0;
        while ($size >= 1000 && $unit < count($units) - 1) {
            $size /= 1000;
            $unit++;
        }

        return $unit === 0 ? $bytes . ' bytes' : sprintf('%.1f %s', $size, $units[$unit]);
    }

    /**
     * @return self|list<string>
     */
    public static function from(mixed $data, string $where): self|array
    {
        $problems = Fields::check($data, self::KEYS, $where);
        if ($problems !== [] || !is_array($data)) {
            return $problems;
        }

        if (!is_int($data['size']) || $data['size'] <= 0) {
            $problems[] = sprintf('%s has a size that is not a number of bytes', $where);
        }
        if (preg_match('/^[0-9a-f]{64}$/', Fields::text($data, 'sha256')) !== 1) {
            $problems[] = sprintf('%s has a sha256 that is not 64 lowercase hex digits', $where);
        }
        if (!Platform::isDownloadUrl(Fields::text($data, 'url'))) {
            $problems[] = sprintf('%s has a url that is not an https URL', $where);
        }

        if ($problems !== [] || !is_int($data['size'])) {
            return $problems;
        }

        return new self(
            Fields::text($data, 'name'),
            Fields::text($data, 'detail'),
            $data['size'],
            Fields::text($data, 'sha256'),
            Fields::text($data, 'url'),
        );
    }
}
