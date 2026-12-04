<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCatalog;
use App\Core\Database\Migration\SchemaMigrator;
use App\Library\ValueObjects\ScanGates;
use PHPUnit\Framework\TestCase;

/**
 * Every refresh a migration step declares names a run that exists and a key no other step uses.
 *
 * A preset is a string because `App\Core` may not name `ScanGates`, so this is where a typo
 * would be caught. `ScanGates::fromString()` falls back to Scan & Update on an unknown name,
 * which would settle a row on the wrong run and report nothing.
 */
final class OwedRefreshCatalogTest extends TestCase
{
    public function testEveryDeclaredPresetIsAScanPresetOrReReadNames(): void
    {
        $refreshes = self::declared();
        self::assertGreaterThanOrEqual(3, count($refreshes), 'The scan found too few declarations, so it checks nothing.');

        foreach ($refreshes as $refresh) {
            if ($refresh->preset === OwedRefresh::REREAD_NAMES) {
                continue;
            }
            self::assertSame(
                $refresh->preset,
                ScanGates::fromString($refresh->preset)->presetName(),
                $refresh->key . ' names a preset the parser does not round-trip.',
            );
        }
    }

    public function testEveryKeyIsUniqueAcrossSteps(): void
    {
        $keys = array_map(static fn(OwedRefresh $refresh): string => $refresh->key, self::declared());

        self::assertSame(array_values(array_unique($keys)), $keys);
        self::assertSame(count($keys), count((new OwedRefreshCatalog())->byKey()));
    }

    public function testEveryDeclarationSaysWhatItsDataIsFor(): void
    {
        foreach (self::declared() as $refresh) {
            self::assertMatchesRegularExpression('/^[a-z_]+$/', $refresh->key);
            self::assertNotSame('', $refresh->title, $refresh->key);
            self::assertTrue(self::readsAsSentences($refresh->benefit), $refresh->key . ' benefit is whole sentences.');
        }
    }

    public function testTheThreeStepsThatLeaveDataEmptyDeclareIt(): void
    {
        $catalog = (new OwedRefreshCatalog())->byKey();

        self::assertArrayHasKey('media_manager_details', $catalog);
        self::assertArrayHasKey('satellite_details', $catalog);
        self::assertArrayHasKey('tvmaze_ids', $catalog);
        self::assertSame('scan-and-update', $catalog['tvmaze_ids']->preset);
    }

    public function testEveryServiceRefreshNamesARunSaysWhatItIsForAndTakesAKeyNoStepUses(): void
    {
        $service = ConnectionTypes::versionOwedRefreshes();
        self::assertNotSame([], $service, 'No connection type declares a version refresh, so this checks nothing.');
        $stepKeys = array_map(static fn(OwedRefresh $refresh): string => $refresh->key, self::declared());

        foreach ($service as $refresh) {
            self::assertNotContains($refresh->key, $stepKeys, $refresh->key . ' is also a migration step key.');
            self::assertMatchesRegularExpression('/^[a-z0-9_]+$/', $refresh->key);
            self::assertSame($refresh->preset, ScanGates::fromString($refresh->preset)->presetName(), $refresh->key);
            self::assertTrue(self::readsAsSentences($refresh->benefit), $refresh->key . ' benefit is whole sentences.');
            if ($refresh->prerequisite !== null) {
                self::assertTrue(self::readsAsSentences($refresh->prerequisite), $refresh->key . ' prerequisite is whole sentences.');
            }
        }

        $catalog = (new OwedRefreshCatalog($service))->byKey();
        self::assertSame(count($stepKeys) + count($service), count($catalog));
        self::assertSame($service[0], $catalog[$service[0]->key]);
    }

    /** A benefit takes the sentences its reader needs, so a second one passes and a fragment does not. */
    public function testABenefitIsWholeSentencesOfAnyCount(): void
    {
        self::assertTrue(self::readsAsSentences('Fills the audio columns.'));
        self::assertTrue(self::readsAsSentences('Fills the audio columns. The Media Table sorts by them.'));
        self::assertFalse(self::readsAsSentences('fills the audio columns'));
        self::assertFalse(self::readsAsSentences(''));
    }

    /** Whole sentences: a capital first and a period last, with no count of them. */
    private static function readsAsSentences(string $text): bool
    {
        return preg_match('/^\p{Lu}.*\.$/su', $text) === 1;
    }

    /** @return list<OwedRefresh> */
    private static function declared(): array
    {
        $refreshes = [];
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step instanceof LeavesRefreshOwed) {
                array_push($refreshes, ...$step->owedRefreshes());
            }
        }

        return $refreshes;
    }
}
