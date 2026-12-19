<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\MediaProcessing\Subtitles\Embedding\SidecarSubtitleScanner;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;

/**
 * The subtitle files beside a video, with what each name says about it.
 *
 * The answer is an array of scalars, so the scanner and the name parser stay out of a script task.
 */
#[ScriptTaskApi('Subtitle files beside a video, read from their names.')]
final readonly class SubtitleFiles
{
    /**
     * The file types a subtitle beside a video comes in, text and image alike, which are the ones
     * Tabularr lists as subtitles and moves with their video.
     *
     * @var list<string>
     */
    public const array FORMATS = SubtitleFormat::EXTENSIONS;

    public function __construct(
        private SidecarSubtitleScanner $scanner,
        private SubtitleNameParser $nameParser,
    ) {}

    /**
     * Each subtitle file whose name starts with the video's, with the language its name gives,
     * empty when it gives none, and whether the name marks it forced. A folder that cannot be
     * listed is a failure, and not a video with no subtitle files.
     *
     * @return Result<list<array{path: string, name: string, language: string, forced: bool}>>
     */
    public function beside(string $videoPath): Result
    {
        $sidecars = $this->scanner->scan($videoPath, self::FORMATS);
        if ($sidecars->isFailure()) {
            return $sidecars;
        }
        $videoStem = pathinfo($videoPath, PATHINFO_FILENAME);
        $files = [];
        foreach ($sidecars->getValue() as $sidecar) {
            $name = basename($sidecar['path']);
            $tags = $this->nameParser->parse($name, $videoStem);
            $files[] = ['path' => $sidecar['path'], 'name' => $name, 'language' => $tags->language, 'forced' => $tags->forced];
        }

        return Result::successWithArray($files, 'Subtitle files read.', LogLevel::Debug);
    }
}
