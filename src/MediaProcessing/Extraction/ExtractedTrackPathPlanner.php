<?php

declare(strict_types=1);

namespace App\MediaProcessing\Extraction;

use App\Core\Files\LongNamePolicy;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Plans stable output paths and numbers tracks only when names collide within the source.
 */
final class ExtractedTrackPathPlanner
{
    public function __construct(private readonly LongNamePolicy $policy, private readonly ResultHandler $resultHandler) {}

    /**
     * @param list<ExtractionTrack> $tracks
     * @return Result<list<string>>
     */
    public function plan(string $source, string $folder, array $tracks, bool $video, bool $hidden): Result
    {
        $stem = ($hidden ? '.' : '') . pathinfo($source, PATHINFO_FILENAME);
        if ($video) {
            $path = PathNormalizer::join($folder, $stem . '.video.mkv');
            $fitted = $this->policy->fit($path, [], compoundExtension: 'video.mkv')->log($this->resultHandler, __METHOD__);
            return $fitted->isFailure() ? $fitted : Result::successWithArray([$fitted->getValue()]);
        }
        $languages = [];
        foreach ($tracks as $track) {
            $tag = strtolower(trim($track->nameLanguage ?? $track->language));
            $languages[] = preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{1,8})*$/', $tag) === 1 ? $tag : 'und';
        }
        $counts = array_count_values($languages);
        $paths = [];
        $reserved = [];
        foreach ($tracks as $index => $track) {
            $language = $languages[$index];
            $number = $counts[$language] > 1 ? '.track' . $track->number : '';
            $path = PathNormalizer::join($folder, $stem . $number . '.' . $language . '.mka');
            $fitted = $this->policy->fit($path, compoundExtension: ltrim($number . '.' . $language . '.mka', '.'))->log($this->resultHandler, __METHOD__);
            if ($fitted->isFailure()) {
                return $fitted;
            }
            $path = $fitted->getValue();
            $key = PathNormalizer::onDiskKey($path);
            if (isset($reserved[$key])) {
                return Result::invalidMetadataFailure('Multiple tracks resolve to: ' . LogText::path($path));
            }
            $reserved[$key] = true;
            $paths[] = $path;
        }
        return Result::successWithArray($paths);
    }
}
