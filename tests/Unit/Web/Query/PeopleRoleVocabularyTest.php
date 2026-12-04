<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Library\Identity\PeopleCreditRouter;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Query\TitleRelationFilterConditions;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The credit-role vocabulary is spread across three classes in two domains, and each holds
 * a slice of it as a private constant:
 *
 *  - {@see PeopleCreditRouter}::ENTRY_ROLE_COLUMNS. The roles a track/album credit can be
 *    STORED under (performer, composer, conductor, …).
 *  - {@see TitleRelationFilterConditions}::PEOPLE_GROUP_ROLE. The roles a filter can MATCH on;
 *    the superset, spanning both title-level and entry-level credits.
 *  - {@see MediaColumnReferenceCatalog}::PEOPLE_COLUMN_ROLE and
 *    TitleRelationFilterConditions::PEOPLE_FIELD_ROLE. The legacy title-only plural to singular
 *    mapping (actors to actor). These two are literally the same four pairs, written twice.
 *
 * They line up today. Nothing makes them, and the ways they come apart are all quiet: a
 * role you can store but not filter is a credit that exists in the database and can never
 * be found; a plural column mapped in one place and not the other builds a column whose
 * filter matches nothing. No exception is thrown in either case. The query simply returns
 * no rows, which is indistinguishable from "no files match", the answer a filter is
 * supposed to be allowed to give.
 *
 * Music metadata added seven roles to this vocabulary in one pass, which is the shape of
 * change these tests exist for.
 */
final class PeopleRoleVocabularyTest extends TestCase
{
    /**
     * Every role a credit can be stored under must be one a filter can match. The reverse
     * is fine. Title-level roles (actor, director, writer) are filterable without being
     * entry-level credits.
     */
    public function testEveryStorableEntryRoleCanAlsoBeFiltered(): void
    {
        $filterable = array_values($this->constantMap(TitleRelationFilterConditions::class, 'PEOPLE_GROUP_ROLE'));

        foreach ($this->constantMap(PeopleCreditRouter::class, 'ENTRY_ROLE_COLUMNS') as $column => $role) {
            self::assertContains(
                $role,
                $filterable,
                sprintf(
                    'Credits can be stored as %s (column %s) but no filter can match that role, '
                    . 'so those credits are unreachable from the UI.',
                    $role,
                    $column,
                ),
            );
        }
    }

    /**
     * The two copies of the legacy title-only mapping must stay identical. One drives which
     * people columns the catalog offers, the other drives what the filter does with them,
     * so a role added to only one produces either a column nothing can filter or a filter
     * for a column that is never shown.
     */
    public function testTheTwoCopiesOfTheTitleRoleMappingAreIdentical(): void
    {
        $catalog = $this->constantMap(MediaColumnReferenceCatalog::class, 'PEOPLE_COLUMN_ROLE');
        $filter = $this->constantMap(TitleRelationFilterConditions::class, 'PEOPLE_FIELD_ROLE');

        ksort($catalog);
        ksort($filter);

        self::assertSame(
            $catalog,
            $filter,
            'MediaColumnReferenceCatalog::PEOPLE_COLUMN_ROLE and '
            . 'TitleRelationFilterConditions::PEOPLE_FIELD_ROLE are the same mapping written twice, '
            . 'and they have drifted.',
        );
    }

    /** The title-only roles must themselves be part of the unified filter vocabulary. */
    public function testTheTitleRolesAreKnownToTheUnifiedGroup(): void
    {
        $filterable = array_values($this->constantMap(TitleRelationFilterConditions::class, 'PEOPLE_GROUP_ROLE'));

        foreach ($this->constantMap(TitleRelationFilterConditions::class, 'PEOPLE_FIELD_ROLE') as $field => $role) {
            self::assertContains(
                $role,
                $filterable,
                sprintf('The %s column maps to role %s, which the people group cannot match.', $field, $role),
            );
        }
    }

    /**
     * A role maps to itself in the group vocabulary. The field name IS the role. Worth
     * pinning because the map's shape invites a "helpful" rename on one side only, and a
     * key that stops matching its value silently stops matching rows.
     */
    public function testTheGroupVocabularyMapsEachFieldToItsOwnRole(): void
    {
        foreach ($this->constantMap(TitleRelationFilterConditions::class, 'PEOPLE_GROUP_ROLE') as $field => $role) {
            self::assertSame($field, $role, sprintf('The %s field no longer maps to its own role.', $field));
        }
    }

    /** The floor. Every assertion above iterates a reflected constant. */
    public function testEveryVocabularyWasActuallyRead(): void
    {
        self::assertGreaterThanOrEqual(8, count($this->constantMap(TitleRelationFilterConditions::class, 'PEOPLE_GROUP_ROLE')));
        self::assertGreaterThanOrEqual(4, count($this->constantMap(TitleRelationFilterConditions::class, 'PEOPLE_FIELD_ROLE')));
        self::assertGreaterThanOrEqual(4, count($this->constantMap(MediaColumnReferenceCatalog::class, 'PEOPLE_COLUMN_ROLE')));
        self::assertGreaterThanOrEqual(6, count($this->constantMap(PeopleCreditRouter::class, 'ENTRY_ROLE_COLUMNS')));
    }

    /**
     * All four constants are private to their own class, which is why nothing was stopping
     * them from disagreeing.
     *
     * @param class-string $class
     * @return array<string, string>
     */
    private function constantMap(string $class, string $name): array
    {
        $raw = (new ReflectionClass($class))->getConstant($name);
        self::assertIsArray($raw, $class . '::' . $name . ' is no longer an array constant.');

        $map = [];
        foreach ($raw as $key => $value) {
            self::assertIsString($key, $name . ' is keyed by field name.');
            self::assertIsString($value, $name . '[' . $key . '] is not a string role.');
            $map[$key] = $value;
        }

        return $map;
    }
}
