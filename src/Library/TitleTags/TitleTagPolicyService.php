<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Utils\NameMark;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Paths\TitlePathResolver;

/**
 * Stores the safety policies, and answers which of them protect a file.
 *
 * Three questions are asked of it. A launch asks {@see guardLaunch()} about the targets it
 * names, a batch run reads {@see protectedFiles()} once and skips each protected file it
 * finds, and a write asks {@see protectionOf()} at the moment it happens.
 */
final class TitleTagPolicyService
{
    public const string PROTECT_DESTRUCTIVE = 'protect_destructive';
    public const string BLOCK_MUTATION = 'block_mutation';
    public const string REQUIRE_DRY_RUN = 'require_dry_run';

    /** @var list<string> */
    private const array POLICY_TYPES = [self::PROTECT_DESTRUCTIVE, self::BLOCK_MUTATION, self::REQUIRE_DRY_RUN];

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteConnection $db;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitlePathResolver $titlePathResolver,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** @return Result<list<array<string, mixed>>> */
    public function listPolicies(): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT p.*,
                    json_extract(p.config_json, '$.policy_type') AS policy_type,
                    COALESCE(GROUP_CONCAT(pt.tag_id, ','), '') AS tag_ids
               FROM tag_definitions p
               LEFT JOIN tag_definition_tags pt ON pt.definition_id = p.id
              WHERE p.kind = 'policy'
              GROUP BY p.id
              ORDER BY p.enabled DESC, p.name_normalized",
            [],
            'listPolicies',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $policies = [];
        foreach ($rows->getValue() as $row) {
            $row['tag_ids'] = self::csvIds(RowCast::string($row['tag_ids'] ?? null));
            $configJson = RowCast::string($row['config_json'] ?? null);
            $config = trim($configJson) === '' ? [] : Json::decodeValue($configJson, $jsonError);
            if (!is_array($config)) {
                $this->logger->warning(StoredJsonProblem::row('tag_definitions', 'config_json', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no policy settings'), LogCategory::forClass(self::class));
                $config = [];
            }
            $row['config'] = $config;
            $policies[] = $row;
        }
        return Result::successWithArray($policies, 'Title-tag policies loaded.', LogLevel::Debug);
    }

    /**
     * @param list<int> $tagIds
     * @param array<string, mixed> $config
     * @return Result<int>
     */
    public function save(
        ?int $id,
        string $name,
        string $policyType,
        bool $enabled,
        array $tagIds,
        array $config = [],
    ): Result {
        $name = trim($name);
        $tags = array_values(array_unique(array_filter($tagIds, static fn(int $tagId): bool => $tagId > 0)));
        if ($name === '' || $tags === []) {
            return Result::invalidArgumentFailure('A policy needs a name and at least one tag.');
        }
        if (!in_array($policyType, self::POLICY_TYPES, true)) {
            return Result::invalidArgumentFailure('Unknown title-tag policy type.');
        }

        // The policy type is a config key rather than a column, written last so a
        // caller-supplied config cannot shadow the validated type.
        $configJson = Json::encodeValue(array_merge($config, ['policy_type' => $policyType]));
        if ($configJson === null) {
            return Result::invalidJsonFailure('Could not encode tag_definitions.config_json as JSON: ' . json_last_error_msg());
        }

        $result = $this->mediaWriteTransaction->run(function () use (
            $id,
            $name,
            $enabled,
            $tags,
            $configJson,
        ): Result {
            $now = DbClock::now();
            if ($id === null) {
                $saved = $this->runner->execute(
                    "INSERT INTO tag_definitions
                        (kind, name, name_normalized, enabled, config_json, created_at, updated_at)
                     VALUES ('policy', :name, :normalized, :enabled, :config, :created_at, :updated_at)",
                    self::policyBindings($name, $enabled, $configJson, $now),
                    'insert policy',
                    LogCategory::forClass(self::class),
                );
                if ($saved->isFailure()) {
                    return $saved;
                }
                // execute() returns the affected-row count, which is always 1 here, rather
                // than the new row id. Definition ids are shared with rules, so mistaking the
                // 1 for the id would rewrite rule 1's output tags below.
                $id = (int) $this->db->lastInsertRowID();
            } else {
                $bindings = self::policyBindings($name, $enabled, $configJson, $now);
                unset($bindings[':created_at']);
                $bindings[':id'] = [$id, SQLITE3_INTEGER];
                $saved = $this->runner->execute(
                    "UPDATE tag_definitions
                        SET name = :name, name_normalized = :normalized,
                            enabled = :enabled, config_json = :config, updated_at = :updated_at
                      WHERE id = :id AND kind = 'policy'",
                    $bindings,
                    'update policy',
                    LogCategory::forClass(self::class),
                );
                if ($saved->isFailure()) {
                    return $saved;
                }
                // Zero rows means the id is not a policy, because it is absent or belongs to
                // a rule. The junction is shared across kinds, so falling through would
                // replace that rule's output tags with this policy's set.
                if ($saved->getValue() === 0) {
                    return Result::invalidArgumentFailure('No title-tag policy with that ID.');
                }
            }

            $deleted = $this->runner->execute(
                'DELETE FROM tag_definition_tags WHERE definition_id = :id',
                [':id' => [$id, SQLITE3_INTEGER]],
                'replace tags',
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
            foreach ($tags as $tagId) {
                $inserted = $this->runner->execute(
                    'INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (:policy_id, :tag_id)',
                    [
                        ':policy_id' => [$id, SQLITE3_INTEGER],
                        ':tag_id' => [$tagId, SQLITE3_INTEGER],
                    ],
                    'insert tag',
                    LogCategory::forClass(self::class),
                );
                if ($inserted->isFailure()) {
                    return $inserted;
                }
            }
            return Result::successWithInt($id, 'Title-tag safety policy saved.');
        });

        return $result instanceof Result
            ? $result
            : Result::databaseFailure('The title-tag policy transaction failed.');
    }

    /** @return Result<int> the policy's id */
    public function setEnabled(int $id, bool $enabled): Result
    {
        $updated = $this->runner->execute(
            "UPDATE tag_definitions SET enabled = :enabled, updated_at = :updated_at
              WHERE id = :id AND kind = 'policy'",
            [
                ':enabled' => [$enabled ? 1 : 0, SQLITE3_INTEGER],
                ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                ':id' => [$id, SQLITE3_INTEGER],
            ],
            'set policy enabled',
            LogCategory::forClass(self::class),
        );
        if ($updated->isFailure()) {
            return $updated;
        }
        if ($updated->getValue() === 0) {
            return Result::invalidArgumentFailure('The safety policy no longer exists.');
        }

        return Result::successWithInt($id, $enabled ? 'The safety policy is on.' : 'The safety policy is off.');
    }

    /** @return Result<int> */
    public function delete(int $id): Result
    {
        $outcome = $this->mediaWriteTransaction->run(function () use ($id): Result {
            // The kind-scoped check proves the id is a policy. The junction is shared with
            // rules, so clearing it for an unverified id would strip a rule's output tags and
            // report success.
            //
            // It is a read rather than the delete itself, and the junction goes first.
            // `tag_definition_tags.definition_id` is a foreign key onto `tag_definitions(id)`
            // with no cascade and the library database opens with `PRAGMA foreign_keys = ON`,
            // so deleting the definition ahead of its junction rows fails with
            // SQLITE_CONSTRAINT for every policy that has tags, and the Integrations settings
            // delete then answers 422 with the policy still on the page.
            $kind = $this->runner->fetchOne(
                "SELECT id FROM tag_definitions WHERE id = :id AND kind = 'policy'",
                [':id' => [$id, SQLITE3_INTEGER]],
                'verify policy',
                LogCategory::forClass(self::class),
            );
            if ($kind->isFailure()) {
                return $kind;
            }
            if ($kind->getValue() === null) {
                // The shape the delete itself would return, a success carrying the
                // affected-row count, so an id belonging to a rule reads as nothing
                // deleted.
                return Result::successWithInt(0, 'No safety policy to delete.', LogLevel::Debug);
            }

            $tags = $this->runner->execute(
                'DELETE FROM tag_definition_tags WHERE definition_id = :id',
                [':id' => [$id, SQLITE3_INTEGER]],
                'delete tags',
                LogCategory::forClass(self::class),
            );
            if ($tags->isFailure()) {
                return $tags;
            }

            return $this->runner->execute(
                "DELETE FROM tag_definitions WHERE id = :id AND kind = 'policy'",
                [':id' => [$id, SQLITE3_INTEGER]],
                'delete policy',
                LogCategory::forClass(self::class),
            );
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The title-tag policy delete transaction failed.');
    }

    /**
     * The policy that refuses a launch for a target it names, with that target, or null.
     *
     * A target names a protected file, or a folder that is or sits in a protected title's
     * folder. A wider folder, such as a library, names no title: the run finds its files
     * later and skips each protected one, as a run over every library does.
     *
     * Targets match ASCII case-insensitively. The cost is one read of the enabled policies
     * plus, when one refuses, one pass over the titles they tag. It does not grow with the
     * target count, and no statement's size depends on it.
     *
     * @param list<string> $targetPaths
     * @return Result<TitleTagLaunchRefusal|null>
     */
    public function guardLaunch(TitleTagRunEffect $effect, array $targetPaths): Result
    {
        if (!$effect->changesFiles || $targetPaths === []) {
            return Result::success('No mutation policy applies.', LogLevel::Debug);
        }

        return $this->firstNamed($effect, $targetPaths);
    }

    /**
     * Refuses an upload that would replace a file of a title any enabled policy protects, as
     * {@see TitleTagRunEffect::replacement()} says.
     *
     * @param list<string> $replacedPaths
     * @return Result<null>
     */
    public function guardReplace(array $replacedPaths): Result
    {
        if ($replacedPaths === []) {
            return Result::success('No file is replaced.', LogLevel::Debug);
        }

        $match = $this->firstNamed(TitleTagRunEffect::replacement(), $replacedPaths);
        if ($match->isFailure()) {
            return $match;
        }
        $named = $match->getValue();
        if ($named === null) {
            return Result::success('No replaced file is protected by a title-tag policy.', LogLevel::Debug);
        }

        return Result::invalidArgumentFailure(sprintf(
            '%s belongs to a title the safety policy "%s" protects, so it cannot be replaced. '
            . NameMark::fromStars('Choose *Keep Both Files* to upload it under a new name.'),
            LogText::name($named->targetName()),
            LogText::name($named->protection->policyName),
        ));
    }

    /**
     * Every title and live file the enabled policies protect from this run. It reads nothing
     * but the policies when none of them refuses the run.
     *
     * @return Result<TitleTagProtectedFiles>
     */
    public function protectedFiles(TitleTagRunEffect $effect): Result
    {
        $titles = [];
        $apart = [];
        $mediaFileIds = [];
        $read = $this->eachProtectedFile($effect, function (TitleTagProtection $protection, string $titlePath, string $filePath, int $mediaFileId) use (&$titles, &$apart, &$mediaFileIds): void {
            $titles[PathNormalizer::onDiskKey($titlePath)] ??= $protection;
            if ($filePath === '') {
                return;
            }
            $key = PathNormalizer::onDiskKey($filePath);
            $mediaFileIds[$key] = $mediaFileId;
            // A file the title folder answers for needs no entry of its own, which keeps the
            // set small. One moved since its scan, or scanned under another layout, does.
            if (!PathNormalizer::equalsOnDisk($this->titlePathResolver->getTitlePath($filePath), $titlePath)) {
                $apart[$key] ??= $protection;
            }
        });

        return $read->isFailure()
            ? $read
            : Result::successWithObject(new TitleTagProtectedFiles($titles, $apart, $mediaFileIds), 'Protected titles loaded.', LogLevel::Debug);
    }

    /**
     * The policy that protects this file from the change now, or null. It is asked at the
     * moment of a write, so a policy added while a run waits or works still holds.
     *
     * The file is asked about under its own name, the one its links lead to, and the names its
     * sidecars carry, because a task renames, moves, and consumes those with it.
     *
     * @return Result<TitleTagProtection|null>
     */
    public function protectionOf(string $filePath, TitleTagRunEffect $effect): Result
    {
        $policiesResult = $this->refusingPolicies($effect);
        if ($policiesResult->isFailure()) {
            return $policiesResult;
        }
        $policies = $policiesResult->getValue();
        if ($policies === [] || $filePath === '') {
            return self::noProtection();
        }

        $landing = PathNormalizer::landingPath($filePath);
        foreach (array_unique($landing === false ? [$filePath] : [$filePath, PathNormalizer::normalize($landing)]) as $name) {
            $stem = dirname($name) . '/' . pathinfo($name, PATHINFO_FILENAME);
            $found = $this->protectionUnder($policies, $name, $stem . '.', $stem . '/', $this->titlePathResolver->getTitlePath($name));
            if ($found->isFailure() || $found->getValue() !== null) {
                return $found;
            }
            if (HostPlatform::current()->hasCaseInsensitiveNames()) {
                $found = $this->protectionInAnotherCase($policies, $name);
                if ($found->isFailure() || $found->getValue() !== null) {
                    return $found;
                }
            }
        }

        return self::noProtection();
    }

    /**
     * The policy that protects a title or a live file at or below this folder from the change
     * now, or null. A step that moves a whole folder asks it, because the move takes files the
     * run never names.
     *
     * @return Result<TitleTagProtection|null>
     */
    public function protectionOfFolder(string $folder, TitleTagRunEffect $effect): Result
    {
        $policiesResult = $this->refusingPolicies($effect);
        if ($policiesResult->isFailure()) {
            return $policiesResult;
        }
        $policies = $policiesResult->getValue();
        if ($policies === []) {
            return self::noProtection();
        }

        [$low, $high] = PathNormalizer::prefixRange($folder);

        return $this->protectionUnder($policies, $folder, $low, $high, $this->titlePathResolver->getTitlePath($folder), true);
    }

    /**
     * The first of these policies that protects the live file at `$path`, a live file in the
     * path range, or the title whose folder is `$titlePath`. With `$titlesInRange` a title
     * whose folder is in the range counts too.
     *
     * @param array<int, TitleTagProtection> $policies
     * @return Result<TitleTagProtection|null>
     */
    private function protectionUnder(array $policies, string $path, string $low, string $high, string $titlePath, bool $titlesInRange = false): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT pt.definition_id AS policy_id
               FROM (SELECT mi.media_title_id AS title_id
                       FROM media_files mf
                       JOIN media_items mi ON mi.id = mf.media_item_id
                      WHERE mf.file_path = :path AND mf.deleted_at IS NULL
                      UNION
                     SELECT mi.media_title_id
                       FROM media_files mf
                       JOIN media_items mi ON mi.id = mf.media_item_id
                      WHERE mf.file_path >= :low AND mf.file_path < :high AND mf.deleted_at IS NULL
                      UNION
                     SELECT mt.id FROM media_titles mt WHERE mt.title_path = :title
                      UNION
                     SELECT mt.id FROM media_titles mt WHERE :in_range = 1 AND mt.title_path >= :low AND mt.title_path < :high) owner
              CROSS JOIN media_title_tags mtt ON mtt.media_title_id = owner.title_id
              CROSS JOIN tag_definition_tags pt ON pt.tag_id = mtt.tag_id
              WHERE pt.definition_id IN (SELECT value FROM json_each(:policy_ids))
              ORDER BY pt.definition_id',
            [
                ':path' => [$path, SQLITE3_TEXT],
                ':low' => [$low, SQLITE3_TEXT],
                ':high' => [$high, SQLITE3_TEXT],
                ':title' => [$titlePath, SQLITE3_TEXT],
                ':in_range' => [$titlesInRange ? 1 : 0, SQLITE3_INTEGER],
                ':policy_ids' => [self::idList(array_keys($policies)), SQLITE3_TEXT],
            ],
            'guard file',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $protection = $policies[RowCast::int($row->getValue()['policy_id'] ?? null)] ?? null;

        return $protection === null
            ? self::noProtection()
            : Result::successWithObject($protection, 'A title-tag policy protects the file.', LogLevel::Debug);
    }

    /**
     * The same answer where a path can name a file in another case or Unicode form.
     *
     * SQL folds ASCII, so a title folder written in it is compared there and read only when it
     * matches. One with any other letter is compared here, over the protected titles alone.
     *
     * @param array<int, TitleTagProtection> $policies
     * @return Result<TitleTagProtection|null>
     */
    private function protectionInAnotherCase(array $policies, string $path): Result
    {
        $titlePath = $this->titlePathResolver->getTitlePath($path);
        $found = null;
        $streamed = $this->runner->fetchUntil(
            "SELECT pt.definition_id AS policy_id, mt.title_path AS path, 1 AS is_title
               FROM tag_definition_tags pt
               CROSS JOIN media_title_tags mtt ON mtt.tag_id = pt.tag_id
               CROSS JOIN media_titles mt ON mt.id = mtt.media_title_id
              WHERE pt.definition_id IN (SELECT value FROM json_each(:policy_ids))
                AND (:ascii = 0 OR mt.title_path = :title COLLATE NOCASE)
              UNION ALL
             SELECT pt.definition_id, mf.file_path, 0
               FROM media_files mf
               CROSS JOIN media_items mi ON mi.id = mf.media_item_id
               CROSS JOIN media_title_tags mtt ON mtt.media_title_id = mi.media_title_id
               CROSS JOIN tag_definition_tags pt ON pt.tag_id = mtt.tag_id
              WHERE COALESCE(substr(mf.file_path, 1, length(mf.file_path) - length(mf.filename) - 1), '') = :folder COLLATE NOCASE
                AND mf.deleted_at IS NULL
                AND pt.definition_id IN (SELECT value FROM json_each(:policy_ids))",
            [
                ':folder' => [dirname($path), SQLITE3_TEXT],
                ':title' => [$titlePath, SQLITE3_TEXT],
                ':ascii' => [preg_match('/[^\x00-\x7F]/', $titlePath) === 1 ? 0 : 1, SQLITE3_INTEGER],
                ':policy_ids' => [self::idList(array_keys($policies)), SQLITE3_TEXT],
            ],
            'guard file in another case',
            static function (array $row) use ($policies, $path, $titlePath, &$found): bool {
                $asked = RowCast::int($row['is_title'] ?? null) === 1 ? $titlePath : $path;
                if ($asked !== '' && PathNormalizer::equalsOnDisk(RowCast::string($row['path'] ?? null), $asked)) {
                    $found = $policies[RowCast::int($row['policy_id'] ?? null)] ?? null;
                }

                return $found === null;
            },
            LogCategory::forClass(self::class),
        );
        if ($streamed->isFailure()) {
            return $streamed;
        }

        return $found === null
            ? self::noProtection()
            : Result::successWithObject($found, 'A title-tag policy protects the file.', LogLevel::Debug);
    }

    /** @return Result<null> */
    private static function noProtection(): Result
    {
        return Result::success('No title-tag policy protects the file.', LogLevel::Debug);
    }

    /**
     * The policy that refuses replacing this file, or null. See {@see TitleTagRunEffect::replacement()}.
     *
     * @return Result<TitleTagProtection|null>
     */
    public function protectionFromReplacement(string $filePath): Result
    {
        return $this->protectionOf($filePath, TitleTagRunEffect::replacement());
    }

    /**
     * The first path that is a protected file, or is or sits in a protected title's folder.
     * Both sides fold case as {@see foldedPath()} does.
     *
     * @param list<string> $paths
     * @return Result<TitleTagLaunchRefusal|null>
     */
    private function firstNamed(TitleTagRunEffect $effect, array $paths): Result
    {
        $protected = [];
        $read = $this->eachProtectedFile($effect, static function (TitleTagProtection $protection, string $titlePath, string $filePath) use (&$protected): void {
            // A title with no live file left protects nothing by its folder here.
            if ($filePath !== '') {
                $protected[self::foldedPath($titlePath)] ??= $protection;
                $protected[self::foldedPath($filePath)] ??= $protection;
            }
        });
        if ($read->isFailure()) {
            return $read;
        }

        foreach ($protected === [] ? [] : $paths as $path) {
            $prefix = self::foldedPath($path);
            while ($prefix !== '') {
                $protection = $protected[$prefix] ?? null;
                if ($protection !== null) {
                    return Result::successWithObject(new TitleTagLaunchRefusal($protection, $path), 'A target is protected by a title-tag policy.', LogLevel::Debug);
                }
                $prefix = substr($prefix, 0, (int) strrpos($prefix, '/'));
            }
        }

        return Result::success('Title-tag mutation policies passed.', LogLevel::Debug);
    }

    /**
     * Calls `$onRow` for each live file of each title a refusing policy protects, and with an
     * empty file path for a title that has none.
     *
     * @param callable(TitleTagProtection, string, string, int): void $onRow The policy, the title folder, the file, and its row id.
     * @return Result<int|null>
     */
    private function eachProtectedFile(TitleTagRunEffect $effect, callable $onRow): Result
    {
        $policiesResult = $this->refusingPolicies($effect);
        if ($policiesResult->isFailure()) {
            return $policiesResult;
        }
        $policies = $policiesResult->getValue();
        if ($policies === []) {
            return Result::success('No enabled title-tag policy refuses this change.', LogLevel::Debug);
        }

        // The CROSS JOINs pin the order from the policies outward. `sqlite_stat1` rates
        // `deleted_at IS NULL` at a few hundred rows, so a free planner starts from
        // media_files and walks every live file instead of the tagged titles' few.
        return $this->runner->fetchUntil(
            'SELECT pt.definition_id AS policy_id, mt.title_path, mf.file_path, mf.id AS media_file_id
               FROM tag_definition_tags pt
               CROSS JOIN media_title_tags mtt ON mtt.tag_id = pt.tag_id
               CROSS JOIN media_titles mt ON mt.id = mtt.media_title_id
               LEFT JOIN media_items mi ON mi.media_title_id = mt.id
               LEFT JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              WHERE pt.definition_id IN (SELECT value FROM json_each(:policy_ids))',
            [':policy_ids' => [self::idList(array_keys($policies)), SQLITE3_TEXT]],
            'guard files',
            static function (array $row) use ($policies, $onRow): bool {
                $protection = $policies[RowCast::int($row['policy_id'] ?? null)] ?? null;
                if ($protection !== null) {
                    $onRow(
                        $protection,
                        RowCast::string($row['title_path'] ?? null),
                        RowCast::string($row['file_path'] ?? null),
                        RowCast::int($row['media_file_id'] ?? null),
                    );
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The enabled policies that refuse this change, by id.
     *
     * @return Result<array<int, TitleTagProtection>>
     */
    private function refusingPolicies(TitleTagRunEffect $effect): Result
    {
        if (!$effect->changesFiles) {
            return Result::successWithArray([], 'The run changes no file.', LogLevel::Debug);
        }
        $enabled = $this->runner->fetchAll(
            "SELECT id, name, json_extract(config_json, '$.policy_type') AS policy_type
               FROM tag_definitions
              WHERE kind = 'policy' AND enabled = 1",
            [],
            'guard policies',
            LogCategory::forClass(self::class),
        );
        if ($enabled->isFailure()) {
            return $enabled;
        }

        $policies = [];
        foreach ($enabled->getValue() as $row) {
            if ($effect->isRefusedBy(RowCast::string($row['policy_type'] ?? null))) {
                $policies[RowCast::int($row['id'] ?? null)] = new TitleTagProtection(RowCast::string($row['name'] ?? null));
            }
        }

        return Result::successWithArray($policies, 'Refusing title-tag policies loaded.', LogLevel::Debug);
    }

    /** @param list<int> $ids */
    private static function idList(array $ids): string
    {
        return '[' . implode(',', $ids) . ']';
    }

    /** A path as the launch check compares it: ASCII case folded, `/` separators, none at the end. */
    private static function foldedPath(string $path): string
    {
        return strtolower(PathNormalizer::toUnix(rtrim($path, '/\\')));
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    private static function policyBindings(
        string $name,
        bool $enabled,
        string $configJson,
        string $now,
    ): array {
        return [
            ':name' => [$name, SQLITE3_TEXT],
            ':normalized' => [UnicodeLower::lower(preg_replace('/\s+/u', ' ', $name) ?? $name), SQLITE3_TEXT],
            ':enabled' => [$enabled ? 1 : 0, SQLITE3_INTEGER],
            ':config' => [$configJson, SQLITE3_TEXT],
            ':created_at' => [$now, SQLITE3_TEXT],
            ':updated_at' => [$now, SQLITE3_TEXT],
        ];
    }

    /** @return list<int> */
    private static function csvIds(string $value): array
    {
        return array_values(array_filter(
            array_map(Cast::toInt(...), explode(',', $value)),
            static fn(int $id): bool => $id > 0,
        ));
    }
}
