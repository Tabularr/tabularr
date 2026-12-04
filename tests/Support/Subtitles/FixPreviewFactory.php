<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use Tests\Support\FileTransferFactory;
use Tests\Support\SubFixerPipelines;

/**
 * A {@see FixPreview} over the real cleaner, parser and SubFixer, with the cleaner and the
 * runner a Fix Subtitle Files task needs to take the same steps, so a test compares the two.
 *
 * The doubles are those {@see SubtitleCleanerFactory::pipeline()} takes.
 */
final class FixPreviewFactory
{
    public readonly SubtitleCleaner $cleaner;
    public readonly SubFixerRunner $runner;
    public readonly FixPreview $preview;

    public function __construct(Config $config, DisplayUtils $displayUtils)
    {
        $handler = new ResultHandler(FileTransferFactory::silentLogger());
        [$cleanPreview, $this->cleaner] = SubtitleCleanerFactory::pipeline($config, $displayUtils);
        $this->runner = new SubFixerRunner(
            SubFixerPipelines::factory(),
            $handler,
        );
        $this->preview = new FixPreview(
            $this->runner,
            new SubFixerTaskOptionsMapper(),
            $cleanPreview,
            CueListLoaderFactory::real(),
            new CueFactory(new CueAnalyzer()),
            $handler,
        );
    }
}
