<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Tesseract comes the way FFmpeg does: the .deb recommends it, the .rpm recommends it by the name of
 * each family of systems whose repositories carry it, and the container image installs it.
 */
final class TesseractPackagingTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testTheDebRecommendsTesseract(): void
    {
        $control = (string) file_get_contents(self::ROOT . '/deploy/debian/control');

        self::assertMatchesRegularExpression('/^Recommends:.*\btesseract-ocr\b/m', $control);
    }

    public function testTheRpmRecommendsTesseractByEitherName(): void
    {
        $spec = (string) file_get_contents(self::ROOT . '/deploy/rpm/tabularr.spec');

        self::assertMatchesRegularExpression('/^Recommends:\s+\(tesseract or tesseract-ocr\)$/m', $spec);
    }

    public function testTheImageInstallsTesseract(): void
    {
        $dockerfile = (string) file_get_contents(self::ROOT . '/deploy/docker/Dockerfile');

        self::assertMatchesRegularExpression('/apt-get install -y --no-install-recommends tini ffmpeg mediainfo mkvtoolnix inotify-tools tesseract-ocr\b/', $dockerfile);
    }
}
