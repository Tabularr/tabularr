<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\SchemaMigrator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the name of every migration step to the form the Updating the Database page reads.
 *
 * The page shows a step's name after "Step N of M:" while it runs and after "Failed while" when
 * it failed, so the name says what Tabularr is doing: it starts with the -ing form of a verb,
 * such as "Backing up the database before the update", and has no closing period. A name
 * written as an instruction, such as "Back up the database before the update", reads as a
 * request to the person to make a backup first. The runtime.db steps follow the same form,
 * because the error lines of both runners quote the names.
 */
final class MigrationStepNamesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        yield 'the backup before the update' => [SchemaMigrator::BACKUP_STEP_LABEL];
        foreach (SchemaMigrator::migrationSteps() as $step) {
            yield 'tabularr.db v' . $step->targetVersion() => [$step->describe()];
        }
        foreach (RuntimeSchemaMigrator::migrationSteps() as $step) {
            yield 'runtime.db v' . $step->targetVersion() => [$step->describe()];
        }
    }

    #[DataProvider('names')]
    public function testANameSaysWhatTabularrIsDoing(string $name): void
    {
        self::assertMatchesRegularExpression(
            '/^[A-Z][a-z]*ing /',
            $name,
            'A step name starts with the -ing form of a verb, such as "Recording", so the update page reads as what Tabularr is doing.',
        );
    }

    #[DataProvider('names')]
    public function testANameHasNoClosingPeriod(string $name): void
    {
        self::assertStringEndsNotWith('.', $name, 'The update page shows the name after "Step N of M:" and "Failed while", without a closing period.');
        self::assertSame(trim($name), $name, 'A step name has no space at either end.');
    }
}
