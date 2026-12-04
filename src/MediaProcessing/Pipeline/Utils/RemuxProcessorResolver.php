<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Utils;

use App\MediaProcessing\Pipeline\Contracts\RemuxProcessorInterface;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;

class RemuxProcessorResolver
{
    public function __construct(
        private readonly MkvMergeProcessor $mkvMergeProcessor,
        private readonly FfmpegProcessor   $ffmpegProcessor,
    ) {}

    /**
     * The remuxer that keeps the item's container: mkvmerge for MKV and FFmpeg for
     * everything else. mkvmerge writes only Matroska, so it never handles another format.
     */
    public function resolvePrimaryProcessor(TaskRunFile $taskRunFile): RemuxProcessorInterface
    {
        return $this->isMkv($taskRunFile) ? $this->mkvMergeProcessor : $this->containerPreservingFfmpeg();
    }

    /**
     * The remuxers to try in order, each keeping the item's container. An MKV falls back to
     * FFmpeg, and any other format has FFmpeg alone.
     *
     * @return array<int, array{processor: RemuxProcessorInterface, name: string}>
     */
    public function resolveProcessorChain(TaskRunFile $taskRunFile): array
    {
        if ($this->isMkv($taskRunFile)) {
            return [
                ['processor' => $this->mkvMergeProcessor, 'name' => 'mkvmerge'],
                ['processor' => $this->containerPreservingFfmpeg(), 'name' => 'ffmpeg'],
            ];
        }

        return [
            ['processor' => $this->containerPreservingFfmpeg(), 'name' => 'ffmpeg'],
        ];
    }

    /**
     * The path the processor that just ran actually wrote to.
     *
     * The processor is asked, and the path is never recomputed. Rebuilding it from the
     * source's name works only while that name is a pure function of the source, and an
     * output temp name carries a random suffix, so the processor that claimed it is the
     * only thing that knows it. A recomputed path that drifts from the real one points at
     * a file nothing wrote.
     */
    public function resolveTempFile(RemuxProcessorInterface $processor): string
    {
        return $processor instanceof FfmpegProcessor
            ? $this->ffmpegProcessor->getTempFile()
            : $this->mkvMergeProcessor->getTempFile();
    }

    public function cleanupAll(): void
    {
        $this->mkvMergeProcessor->cleanup();
        $this->ffmpegProcessor->cleanup();
    }

    /**
     * FFmpeg reset to write the source's own container. The processor is a DI singleton,
     * so a conversion setting left by an earlier task would otherwise reach this remux.
     */
    private function containerPreservingFfmpeg(): FfmpegProcessor
    {
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setForcedOutputContainer(null);

        return $this->ffmpegProcessor;
    }

    private function isMkv(TaskRunFile $taskRunFile): bool
    {
        return strtolower($taskRunFile->getExtension()) === 'mkv';
    }
}
