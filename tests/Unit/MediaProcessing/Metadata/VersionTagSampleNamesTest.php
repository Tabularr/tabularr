<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\MediaProcessing\Metadata\VersionTagPreview;
use PHPUnit\Framework\TestCase;

/**
 * The sample names of the version tag preview, and the Hard Links setting of Run Options, speak of
 * a release and a download client in general, because Tabularr works the same whichever client
 * downloaded a file.
 */
final class VersionTagSampleNamesTest extends TestCase
{
    public function testTheSampleOfASceneNameIsCalledScene(): void
    {
        self::assertSame(['Sonarr episode', 'TRaSH movie', 'Scene', 'Plex-simple'], array_column(VersionTagPreview::SAMPLES, 'label'));
    }

    public function testRunOptionsSpeaksOfADownloadClient(): void
    {
        $view = (string) file_get_contents(__DIR__ . '/../../../../src/Web/Views/partials/settings/tasks/section-run-options.php');

        self::assertStringContainsString('such as the copy a download client seeds', $view);
        self::assertStringNotContainsString('torrent client', $view);
    }
}
