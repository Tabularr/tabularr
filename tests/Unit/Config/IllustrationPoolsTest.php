<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Pins the illustration-pool catalog (SettingsRegistry::ILLUSTRATION_POOLS) and
 * its two helpers. The highest-value assertion here is the on-disk existence
 * check: a typo'd or renamed filename would otherwise ship a broken `<img src>`
 * and only surface as a silent 404 in the browser.
 */
final class IllustrationPoolsTest extends TestCase
{
    public function testEveryListedFilenameExistsOnDisk(): void
    {
        $dir = __DIR__ . '/../../../web/assets/img/robot';
        foreach (SettingsRegistry::ILLUSTRATION_POOLS as $pool => $filenames) {
            foreach ($filenames as $filename) {
                self::assertFileExists(
                    $dir . DIRECTORY_SEPARATOR . $filename,
                    sprintf('Pool "%s" lists "%s" but no such file exists under web/assets/img/robot/.', $pool, $filename),
                );
            }
        }
    }

    public function testNoFilenameIsDuplicatedWithinAPool(): void
    {
        foreach (SettingsRegistry::ILLUSTRATION_POOLS as $pool => $filenames) {
            self::assertSame(
                $filenames,
                array_values(array_unique($filenames)),
                sprintf('Pool "%s" contains duplicate filenames.', $pool),
            );
        }
    }

    public function testIllustrationUrlsPrefixesEveryFilenameWithTheDir(): void
    {
        $urls = SettingsRegistry::illustrationUrls();
        self::assertSame(array_keys(SettingsRegistry::ILLUSTRATION_POOLS), array_keys($urls));

        foreach ($urls as $pool => $poolUrls) {
            foreach ($poolUrls as $url) {
                self::assertStringStartsWith(SettingsRegistry::ILLUSTRATION_DIR, $url, sprintf('Pool "%s": URL "%s" is not prefixed with ILLUSTRATION_DIR.', $pool, $url));
            }
        }
    }

    public function testRandomIllustrationUrlReturnsAUrlFromThePool(): void
    {
        // Sample several times. Random selection must always land inside the pool.
        $pool = 'confirm_warning';
        $valid = SettingsRegistry::illustrationUrls()[$pool];
        for ($i = 0; $i < 20; $i++) {
            $url = SettingsRegistry::randomIllustrationUrl($pool);
            self::assertContains($url, $valid, sprintf('randomIllustrationUrl("%s") returned "%s" which is not in the pool.', $pool, $url));
            self::assertStringStartsWith(SettingsRegistry::ILLUSTRATION_DIR, $url);
        }
    }

    public function testRandomIllustrationUrlReturnsEmptyStringForAnUnknownPool(): void
    {
        // Unknown/empty pools return ''. Callers then render no <img> at all.
        // A curation gap, not a programmer error, so no exception.
        self::assertSame('', SettingsRegistry::randomIllustrationUrl('not.a.real.pool'));
    }

    /** A seed pins the pick so two renders of the same empty state do not flicker. */
    public function testASeededPickIsStableAndStillInThePool(): void
    {
        $pool = 'task_files_not_found';
        $valid = SettingsRegistry::illustrationUrls()[$pool];
        $first = SettingsRegistry::randomIllustrationUrl($pool, 'job-42');
        $second = SettingsRegistry::randomIllustrationUrl($pool, 'job-42');

        self::assertSame($first, $second);
        self::assertContains($first, $valid);
    }
}
