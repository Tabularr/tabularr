<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use App\MediaTable\Presets\PresetLimits;
use PHPUnit\Framework\TestCase;
use PresetSite\Submissions\About;

/**
 * A preset's description is as long in Tabularr as on the presets website, so Share carries any
 * description a preset holds, and the website's tables hold what its form takes.
 */
final class DescriptionLengthAgreesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testTheWebsiteTakesWhatAPresetHolds(): void
    {
        self::assertSame(PresetLimits::DESCRIPTION_LENGTH, About::LENGTHS[About::DESCRIPTION]);
    }

    public function testShareRefusesOnlyWhatTheWebsiteRefuses(): void
    {
        $source = (string) file_get_contents(self::ROOT . '/web/assets/js/app/preset-share.js');

        $length = preg_match('/^const DESCRIPTION_LENGTH = (\d+);$/m', $source, $match) === 1 ? (int) $match[1] : null;
        self::assertSame(About::LENGTHS[About::DESCRIPTION], $length, 'preset-share.js declares DESCRIPTION_LENGTH as a number.');
    }

    /**
     * The last schema file that sizes a description column sizes it to the form's length, for the
     * versions of a preset and for a collection, so no description the form takes is refused by
     * the database.
     */
    public function testTheWebsitesTablesHoldWhatItsFormTakes(): void
    {
        $sizes = [];
        foreach (glob(self::ROOT . '/presets/database/*.sql') ?: [] as $file) {
            $sql = (string) file_get_contents($file);
            if (preg_match_all('/CREATE TABLE (\w+) \((?:(?!\) ENGINE).)*?\bdescription VARCHAR\((\d+)\)/s', $sql, $created, PREG_SET_ORDER) > 0) {
                foreach ($created as [, $table, $size]) {
                    $sizes[$table] = (int) $size;
                }
            }
            if (preg_match_all('/ALTER TABLE (\w+) MODIFY (?:COLUMN )?description VARCHAR\((\d+)\)/', $sql, $altered, PREG_SET_ORDER) > 0) {
                foreach ($altered as [, $table, $size]) {
                    $sizes[$table] = (int) $size;
                }
            }
        }

        $described = array_intersect_key($sizes, ['collections' => true, 'versions' => true]);
        ksort($described);

        self::assertSame(['collections' => About::LENGTHS[About::DESCRIPTION], 'versions' => About::LENGTHS[About::DESCRIPTION]], $described);
    }
}
