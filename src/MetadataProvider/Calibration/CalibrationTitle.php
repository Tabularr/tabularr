<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\Core\Utils\PathNormalizer;
use App\MetadataProvider\Matching\MatchEvidence;

/**
 * One movie or series title a matcher calibration grades, with what its files say.
 *
 * `$folderName` is the title folder's last component with every id token in it.
 * `$originalTitle` is the title in its original language when a source names one that differs,
 * else ''. `$language` is the original language a media manager names, the sample's stratum.
 */
final readonly class CalibrationTitle
{
    public function __construct(
        public int $mediaTitleId,
        public MediaKind $kind,
        public string $titlePath,
        public string $libraryPath,
        public ?int $year,
        public string $language,
        public string $originalTitle,
        public MatchEvidence $evidence,
    ) {}

    public function folderName(): string
    {
        return basename(PathNormalizer::normalize($this->titlePath));
    }

    /** The decade of the title's year, such as 1990, or null without a year. */
    public function decade(): ?int
    {
        return $this->year === null ? null : intdiv($this->year, 10) * 10;
    }
}
