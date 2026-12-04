<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Models\MediaQueryState;
use App\Web\PresetPreview\EverySourceVisible;
use App\Web\PresetPreview\PreviewLibrary;
use App\Web\PresetPreview\ShippedExtensionGroups;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Services\MediaFilterRuleResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Every filter field, as a rule with or without a value and before or after the rules are
 * resolved, compiles to statements SQLite prepares in the flat and Folder views of a Media page
 * sorted by path. A condition that matches nothing as a bare `0` is folded into the WHERE, and a
 * statement that names a partial index of live files is then refused with "no query solution",
 * so the page showed an error where it should show no rows.
 */
final class EveryFilterFieldPreparesTest extends TestCase
{
    public function testEveryFilterFieldPreparesInBothViews(): void
    {
        $logger = new SpyLogger();
        $library = new PreviewLibrary(new SqliteConnection(':memory:'));
        (new CurrentSchema($library, new SchemaDdlOperations($library, $logger)))->create();
        $resolver = new MediaFilterRuleResolver(new MediaManagerLookupRepository($library, $logger, new SqliteRunnerFactory()), $logger, new ShippedExtensionGroups(), new EverySourceVisible());
        $builder = new MediaTableQueryBuilder();
        $db = $library->getDb();

        $refused = [];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            foreach ([['is_not_null', []], ['is_null', []], ['eq', ['none of its values']]] as [$operator, $values]) {
                $rules = [['source' => $meta['source'], 'field' => $meta['field'], 'operator' => $operator, 'values' => $values, 'enabled' => true]];
                foreach (['as saved' => $rules, 'resolved' => $resolver->resolveStandaloneRules($rules, [])] as $form => $applied) {
                    foreach (['flat', 'folder'] as $view) {
                        $state = MediaQueryState::forFilterRules($applied);
                        $state->perPage = 100;
                        $state->mode = 'virtual';
                        $state->view = $view;
                        $state->sort = 'file.file_path';
                        $state->dir = 'asc';
                        foreach ([$builder->buildDataQuery($state, ['file.filename']), $builder->buildCountQuery($state), $builder->buildAllIdsQuery($state)] as $query) {
                            $message = self::refusal($db, $query->sql);
                            if ($message !== '') {
                                $refused[] = $key . ' ' . $operator . ' ' . $form . ' (' . $view . '): ' . $message;
                            }
                        }
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($refused)));
    }

    /** Why SQLite refuses to prepare a statement, or an empty string when it prepares it. */
    private static function refusal(SqliteConnection $db, string $sql): string
    {
        return $db->keepingLastError(static function () use ($db, $sql): string {
            $statement = $db->prepare($sql);
            if ($statement instanceof SqliteStatement) {
                $statement->close();

                return '';
            }

            return $db->lastErrorMsg();
        });
    }
}
