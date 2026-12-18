<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V313TemplateCopiesTakeTheirFixes;
use App\Core\Database\Migration\Steps\V332ShortHeadersOverShortValues;
use App\Core\Database\Migration\Steps\V334TwoWideColumnsGetALimit;
use App\Core\Database\Migration\Steps\V351TrackAndStarterCopiesFollowTheirTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * Refuses a schema step that rewrites the saved copies of a shipped template, so that a fix of a
 * template ships as a change of its file and nothing else.
 *
 * Since schema step 349 every copy of a column, filter, or style template keeps a record of its
 * template, and since step 351 every copy of a track template and of a starter Auto Tagging rule does
 * too, and {@see \App\Web\Services\TemplateCopyFollow},
 * {@see \App\Web\Services\TrackEditor\TrackTemplateCopyFollow}, and
 * {@see \App\Web\Services\StarterRuleCopyFollow} give a copy nobody changed the template's present form
 * at the next start. A step after 351 that writes `ui_presets`, `task_presets`, or `tag_definitions` and
 * finds the copies of a template by the template's name, its ID, the SHA-256 of an earlier form, or the
 * template's file is the patch the follow replaced, and this test fails on it. A step that changes the
 * shape of every saved preset or rule alike names no template, and passes. CODING_STANDARDS "Template
 * fixes are file changes" holds the rule.
 */
#[ReadsFolders('web/assets/templates/column', 'web/assets/templates/filter', 'web/assets/templates/style', 'web/assets/templates/tracks', 'web/assets/templates/tag_set')]
final class TemplateFixesShipAsFilesTest extends TestCase
{
    /** The last step that may rewrite or recognize the copies of a template, which gives each copy its record. */
    private const int LAST_TEMPLATE_STEP = 351;

    private const string TEMPLATES = __DIR__ . '/../../../../../web/assets/templates/';

    /** @return iterable<string, array{MigrationStep}> */
    public static function laterSteps(): iterable
    {
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() > self::LAST_TEMPLATE_STEP) {
                yield 'v' . $step->targetVersion() => [$step];
            }
        }
        // A data set keeps the test from being skipped while no step comes after 351.
        yield 'v' . self::LAST_TEMPLATE_STEP => [new V351TrackAndStarterCopiesFollowTheirTemplate()];
    }

    #[DataProvider('laterSteps')]
    public function testAStepAfterTheFollowRewritesNoCopyOfATemplate(MigrationStep $step): void
    {
        if ($step->targetVersion() <= self::LAST_TEMPLATE_STEP) {
            self::assertSame(self::LAST_TEMPLATE_STEP, $step->targetVersion());

            return;
        }

        self::assertSame(
            [],
            self::templateRewrites(self::source($step), self::shippedNames()),
            sprintf(
                'Schema step %d writes saved presets or rules and names a shipped template. A fix of a template is a change of its '
                . 'file and nothing else, because every copy nobody changed follows its template. See CODING_STANDARDS '
                . '"Template fixes are file changes".',
                $step->targetVersion(),
            ),
        );
    }

    /** The test knows a step of the kind it refuses, so a change that blinds it fails here. */
    public function testItRecognizesTheStepsThatRewroteCopiesBeforeTheFollow(): void
    {
        $names = self::shippedNames();
        foreach ([new V313TemplateCopiesTakeTheirFixes(), new V332ShortHeadersOverShortValues(), new V334TwoWideColumnsGetALimit()] as $step) {
            self::assertNotSame([], self::templateRewrites(self::source($step), $names), 'v' . $step->targetVersion());
        }
    }

    /**
     * A step that finds the copies of a template by the template's ID in their record or their source is a
     * template fix too, which the test once passed.
     */
    public function testItRecognizesAStepThatFindsCopiesByTheirTemplatesId(): void
    {
        $names = self::shippedNames();

        self::assertSame(['movie-browser'], self::templateRewrites("\$db->exec(\"UPDATE ui_presets SET config_json = '[]' WHERE json_extract(source_json, '\$.template.template') = 'movie-browser'\");", $names));
        self::assertSame(['column/tv-episode-browser', 'tv-episode-browser'], self::templateRewrites("\$db->exec(\"UPDATE ui_presets SET config_json = '[]' WHERE source_json LIKE '%column/tv-episode-browser%'\");", $names));
    }

    /** A step that finds the copies of a track template or of a starter rule is a template fix too. */
    public function testItRecognizesAStepThatRewritesTheCopiesOfATrackTemplateOrAStarter(): void
    {
        $names = self::shippedNames();

        self::assertSame(['English First'], self::templateRewrites("\$db->exec(\"UPDATE task_presets SET description = '' WHERE preset_name = 'English First'\");", $names));
        self::assertSame(['no-english-subtitles'], self::templateRewrites("\$db->exec(\"UPDATE tag_definitions SET config_json = '{}' WHERE json_extract(template_json, '\$.template') = 'no-english-subtitles'\");", $names));
        self::assertSame(['Wrong Media Server Match'], self::templateRewrites("\$db->exec(\"DELETE FROM tag_definitions WHERE name = 'Wrong Media Server Match'\");", $names));
    }

    /** A step that writes no saved preset, or writes every one alike, is no template fix. */
    public function testAStepThatNamesNoTemplatePasses(): void
    {
        $names = self::shippedNames();

        self::assertSame([], self::templateRewrites("\$db->exec(\"UPDATE ui_presets SET config_json = json_set(config_json, '\$.v', 2)\");", $names));
        self::assertSame([], self::templateRewrites("\$db->exec(\"UPDATE jobs SET label = 'Movie Browser'\");", $names));
        self::assertSame([], self::templateRewrites("\$db->exec(\"UPDATE task_presets SET options_version = 3\");", $names));
    }

    /**
     * What in a step's source shows that it rewrites the copies of a template: a write to `ui_presets`,
     * `task_presets`, or `tag_definitions` together with a shipped template's name as a string, its kind and ID anywhere, its ID of two or more
     * words inside a string, a SHA-256, or the folder of the templates.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function templateRewrites(string $source, array $names): array
    {
        if (preg_match('/\b(UPDATE|INSERT\s+INTO|INSERT\s+OR\s+\w+\s+INTO|REPLACE\s+INTO|DELETE\s+FROM)\s+(ui_presets|task_presets|tag_definitions)\b/i', $source) !== 1) {
            return [];
        }
        $found = [];
        if (preg_match('/[\'"][0-9a-f]{64}[\'"]/', $source) === 1) {
            $found[] = 'a SHA-256';
        }
        if (str_contains($source, 'assets/templates')) {
            $found[] = 'the folder of the templates';
        }
        foreach ($names as $name) {
            if (str_contains($source, "'" . $name . "'") || str_contains($source, '"' . $name . '"')
                || str_contains($source, "'" . $name . '|') || str_contains($source, '|' . $name . "'")
                || (str_contains($name, '/') && str_contains($source, $name))) {
                $found[] = $name;
            }
        }
        foreach (self::shippedIds() as $id) {
            if (preg_match('~[\'"%/]' . preg_quote($id, '~') . '[\'"%]~', $source) === 1) {
                $found[] = $id;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Every shipped template's and starter rule's ID of two or more words, such as `movie-browser`, which a
     * step that finds the copies of a template by their record or their source names. An ID of one word,
     * such as `movies`, is a word a step that names no template can hold, so it is left out.
     *
     * @return list<string>
     */
    private static function shippedIds(): array
    {
        $ids = array_values(array_filter(
            array_map(static fn(string $name): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-'), self::starterNames()),
            static fn(string $id): bool => str_contains($id, '-'),
        ));
        foreach (['column', 'filter', 'style', 'tracks'] as $kind) {
            foreach (glob(self::TEMPLATES . $kind . '/*.json') ?: [] as $file) {
                $id = basename($file, '.json');
                if (str_contains($id, '-')) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Every shipped template's name, and its kind and ID, and every starter rule's name. A bare ID is left
     * out, because a short one such as `hdr` is a word a step that names no template can hold.
     *
     * @return list<string>
     */
    private static function shippedNames(): array
    {
        $names = self::starterNames();
        foreach (['column', 'filter', 'style', 'tracks'] as $kind) {
            foreach (glob(self::TEMPLATES . $kind . '/*.json') ?: [] as $file) {
                $names[] = $kind . '/' . basename($file, '.json');
                $template = json_decode((string) file_get_contents($file), true);
                if (is_array($template) && is_string($template['name'] ?? null)) {
                    $names[] = $template['name'];
                }
            }
        }
        self::assertGreaterThan(200, count($names));

        return array_values(array_unique($names));
    }

    /**
     * The name of every rule the Starter Rules set ships.
     *
     * @return list<string>
     */
    private static function starterNames(): array
    {
        $set = json_decode((string) file_get_contents(self::TEMPLATES . 'tag_set/starter-rules.json'), true);
        $rules = is_array($set) && is_array($set['config'] ?? null) && is_array($set['config']['rules'] ?? null) ? $set['config']['rules'] : [];
        $names = array_values(array_filter(array_map(static fn(mixed $rule): mixed => is_array($rule) ? $rule['name'] ?? null : null, $rules), 'is_string'));
        self::assertCount(12, $names);

        return $names;
    }

    private static function source(MigrationStep $step): string
    {
        $file = (new \ReflectionClass($step))->getFileName();
        self::assertIsString($file);

        return (string) file_get_contents($file);
    }
}
