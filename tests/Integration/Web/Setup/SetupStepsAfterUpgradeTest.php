<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\SystemMonotonicClock;
use App\Web\Config\SettingsDestination;
use App\Web\Setup\SetupChecklist;
use App\Web\Setup\SetupLine;
use App\Web\Setup\SetupMark;
use App\Web\Setup\SetupSavedSteps;
use App\Web\Setup\SetupStep;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An installation set up before Setup kept its saved steps shows each step as what is true for
 * it after the upgrade: set where its lines are set, and naming what is left where they are not.
 * A new installation still shows no step set until the person saves it.
 */
final class SetupStepsAfterUpgradeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAnUpgradedInstallShowsEachStepAsItStands(): void
    {
        $library = $this->database();
        MigrationV81Fixture::load($library->getDb());
        self::assertTrue($library->getDb()->exec("INSERT INTO libraries (config_key, name) VALUES ('movies', 'Movies')"));
        $this->migrator($library)->migrate();

        $states = SetupChecklist::stepStates($this->lines(), $this->savedSteps($library));

        self::assertTrue($states[SetupStep::Welcome->value]['done']);
        self::assertSame('Dark', $states[SetupStep::Welcome->value]['state']);
        self::assertFalse($states[SetupStep::Libraries->value]['done']);
        self::assertSame('None added', $states[SetupStep::Libraries->value]['state']);
        self::assertTrue($states[SetupStep::Safety->value]['done']);
    }

    /** An installation upgraded with no library was never set up, and shows no step set as a new one does. */
    public function testAnUpgradedInstallWithNoLibraryShowsNoStepSet(): void
    {
        $library = $this->database();
        MigrationV81Fixture::load($library->getDb());
        $this->migrator($library)->migrate();

        $states = SetupChecklist::stepStates($this->lines(), $this->savedSteps($library));

        foreach (SetupStep::cases() as $step) {
            self::assertFalse($states[$step->value]['done'], $step->value);
        }
    }

    public function testANewInstallShowsNoStepSet(): void
    {
        $library = $this->database();
        $this->migrator($library)->migrate();

        $states = SetupChecklist::stepStates($this->lines(), $this->savedSteps($library));

        foreach (SetupStep::cases() as $step) {
            self::assertFalse($states[$step->value]['done'], $step->value);
        }
    }

    /**
     * The steps the upgraded database holds as saved, read the way {@see SetupSavedSteps} reads
     * them.
     *
     * @return list<SetupStep>
     */
    private function savedSteps(MainDatabase $library): array
    {
        $stored = $library->getDb()->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = '" . SetupSavedSteps::SETTING . "' AND deleted_at IS NULL");
        $names = is_string($stored) ? json_decode($stored, true) : [];
        $names = is_array($names) ? $names : [];

        return array_values(array_filter(SetupStep::cases(), static fn(SetupStep $step): bool => in_array($step->value, $names, true)));
    }

    /** @return list<SetupLine> One installation's lines: a theme, no library, and the rest set. */
    private function lines(): array
    {
        $line = static fn(string $label, SetupStep $step, SetupMark $mark, string $value, string $brief): SetupLine
            => new SetupLine($label, $step, $mark, $value, '', SettingsDestination::General, '', $brief);

        return [
            $line('Theme', SetupStep::Welcome, SetupMark::Done, 'Dark', 'Dark'),
            $line('Libraries', SetupStep::Libraries, SetupMark::Todo, 'None added', ''),
            $line('Changes to Files', SetupStep::Safety, SetupMark::Done, 'Read only', 'Read only'),
        ];
    }

    private function database(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('setup-upgrade'));

        return new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    private function migrator(MainDatabase $library): SchemaMigrator
    {
        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), dirname($library->getDatabasePath()));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        return new SchemaMigrator(new SystemMonotonicClock(), $library, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock());
    }
}
