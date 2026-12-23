<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagRunEffect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TitleTagPolicyFixture;

/**
 * `guardLaunch()` is the last thing between a destructive task and a title the user
 * tagged to keep it out, and it had no test at all: every branch of its verdict, and
 * both of its entry guards, escaped this round's baseline.
 *
 * A guard that refuses too much is an annoyance; one that lets a `move-to-trash` through
 * on a protected title is the failure the tag exists to prevent, and the tag is the only
 * record that it was meant to be protected. So each policy type is asserted on both
 * sides, the run it blocks and the run it must let past, against the real schema.
 */
final class TitleTagPolicyServiceTest extends TestCase
{
    private SqliteConnection $db;
    private TitleTagPolicyService $service;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $runnerFactory = new SqliteRunnerFactory();

        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $this->service = new TitleTagPolicyService(
            $mainDatabase,
            $logger,
            $runnerFactory,
            new MediaWriteTransaction($mainDatabase, $logger, $runnerFactory),
            TitleTagPolicyFixture::noTitlePaths(),
        );

        $this->seedTag(1, 'protected');
        $this->seedTitle(1, 10, 100, '/media/Protected/Movie.mkv');
        $this->seedTitle(2, 20, 200, '/media/Ordinary/Other.mkv');
        $this->assignTag(1, 1);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The three policy types, each on the run it blocks and the run it must not.
     *
     * The verdict is {@see TitleTagRunEffect::isRefusedBy()}. `protect_destructive` narrowing
     * to a task that removes files is the arm that matters most: read too widely it blocks
     * every mutating task on a protected title, and turned around it blocks everything except
     * the removal.
     */
    #[DataProvider('policyVerdicts')]
    public function testEachPolicyTypeBlocksExactlyTheRunsItIsFor(
        string $policyType,
        bool $removesFiles,
        bool $dryRun,
        bool $expectBlocked,
    ): void {
        $saved = $this->service->save(null, 'Keep it', $policyType, true, [1]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $verdict = $this->service->guardLaunch(new TitleTagRunEffect(true, $removesFiles, $dryRun), ['/media/Protected/Movie.mkv']);

        if (!$expectBlocked) {
            self::assertTrue($verdict->isSuccess(), $verdict->getMessage());
            self::assertNull($verdict->getValue());

            return;
        }
        $refusal = $verdict->getValue();
        self::assertNotNull($refusal, 'This run must be refused.');
        self::assertSame('Remux cannot run: the safety policy "Keep it" protects Movie.mkv.', $refusal->message('Remux'));
    }

    /** @return array<string, array{0: string, 1: bool, 2: bool, 3: bool}> */
    public static function policyVerdicts(): array
    {
        return [
            'block_mutation blocks any mutating task'        => ['block_mutation', false, false, true],
            'block_mutation blocks even a dry run'           => ['block_mutation', false, true, true],
            'protect_destructive blocks a removal'           => ['protect_destructive', true, false, true],
            'protect_destructive allows other mutations'     => ['protect_destructive', false, false, false],
            'require_dry_run blocks a real run'              => ['require_dry_run', false, false, true],
            'require_dry_run allows a dry run'               => ['require_dry_run', false, true, false],
        ];
    }

    /**
     * A disabled policy guards nothing, and a policy on another title guards nothing here.
     *
     * The `enabled = 1` term and the path match are what scope the guard. A policy that
     * keeps refusing after the user turned it off is a task nobody can run and no screen
     * explains.
     */
    public function testADisabledPolicyAndAnUnrelatedTitleBothLetTheRunThrough(): void
    {
        $disabled = $this->service->save(null, 'Turned off', 'block_mutation', false, [1]);
        self::assertTrue($disabled->isSuccess(), $disabled->getMessage());

        self::assertNull($this->named(['/media/Protected/Movie.mkv']));

        $enabled = $this->service->save(null, 'Keep it', 'block_mutation', true, [1]);
        self::assertTrue($enabled->isSuccess(), $enabled->getMessage());

        self::assertNull(
            $this->named(['/media/Ordinary/Other.mkv']),
            'An untagged title is outside every policy.',
        );
        self::assertSame('Keep it', $this->named(['/media/Protected/Movie.mkv']));
    }

    /** The On switch turns a policy's guard off and on without touching its tags. */
    public function testTheOnSwitchTurnsThePolicysGuardOffAndOn(): void
    {
        $saved = $this->service->save(null, 'Keep it', 'block_mutation', true, [1]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $id = $saved->getValue();

        $off = $this->service->setEnabled($id, false);
        self::assertTrue($off->isSuccess(), $off->getMessage());
        self::assertSame('The safety policy is off.', $off->getMessage());
        self::assertNull($this->named(['/media/Protected/Movie.mkv']));

        $on = $this->service->setEnabled($id, true);
        self::assertTrue($on->isSuccess(), $on->getMessage());
        self::assertSame('Keep it', $this->named(['/media/Protected/Movie.mkv']));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_definition_tags WHERE definition_id = ' . $id));
    }

    /** Rules share the table, so a rule's id is not a policy the switch may turn off. */
    public function testTheOnSwitchRefusesAnIdThatIsNotAPolicy(): void
    {
        $now = '2026-09-28 00:00:00';
        self::assertTrue($this->db->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json, created_at, updated_at)
            VALUES (50, 'rule', 'A rule', 'a rule', 1, '{}', '{$now}', '{$now}')"));

        $result = $this->service->setEnabled(50, false);

        self::assertSame('The safety policy no longer exists.', $result->getMessage());
        self::assertTrue($result->isFailure());
        self::assertSame(1, (int) $this->db->querySingle('SELECT enabled FROM tag_definitions WHERE id = 50'));
    }

    /**
     * The two entry guards are independent: a read-only task and an empty target list
     * each skip the query entirely.
     *
     * The two joined with `&&` would make a read-only task run the guard's join over every
     * tagged title.
     */
    public function testAReadOnlyTaskAndAnEmptyTargetListBothSkipTheGuardEntirely(): void
    {
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [1])->isSuccess());

        $readOnly = $this->service->guardLaunch(new TitleTagRunEffect(changesFiles: false), ['/media/Protected/Movie.mkv']);
        self::assertTrue($readOnly->isSuccess());
        self::assertSame('No mutation policy applies.', $readOnly->getMessage());

        $noTargets = $this->service->guardLaunch(new TitleTagRunEffect(true, true), []);
        self::assertTrue($noTargets->isSuccess(), $noTargets->getMessage());
        self::assertSame('No mutation policy applies.', $noTargets->getMessage());
    }

    /**
     * A title folder names its title, and the answer stops at the folder boundary.
     *
     * A target is inside a title only when the title's folder ends at one of the target's `/`
     * separators. Matching the bare text prefix sweeps in a sibling that merely shares a
     * name prefix, and the guard's answer then stops being about the folder the user
     * picked.
     */
    public function testADirectoryTargetCoversItsSubtreeAndStopsAtTheFolderBoundary(): void
    {
        $this->seedTitle(3, 30, 300, '/media/Protected Extras/Bonus.mkv');
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [1])->isSuccess());

        self::assertSame(
            'Keep it',
            $this->named(['/media/Protected']),
            'The title folder names its protected file.',
        );
        self::assertNull(
            $this->named(['/media/Ordinary']),
            'A sibling directory holds nothing tagged.',
        );

        // The tagged title is under '/media/Protected'; '/media/Protected Extras' merely
        // shares its name prefix and must not be swept in by the neighboring scope.
        $this->assignTag(3, 1);
        self::assertSame('Keep it', $this->named(['/media/Protected']));
        self::assertNull(
            $this->named(['/media/Ordinary']),
            'A prefix-sharing sibling is still outside the scope.',
        );
    }

    /**
     * A folder wider than a protected title names no title. The run finds its files later and
     * skips the protected ones, so one protected title never stops a whole library.
     */
    public function testAFolderHoldingAProtectedTitleIsNotRefused(): void
    {
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [1])->isSuccess());

        self::assertNull($this->named(['/media']));
        self::assertSame('Keep it', $this->named(['/media', '/media/Protected/Season 01']), 'A folder inside the title still names it.');
        self::assertSame('Keep it', $this->named(['/media/Protected/New episode.mkv']), 'So does a file in it no scan has read.');
    }

    /** The run's own read: a library row, a title folder's unread file, and nothing else. */
    public function testProtectedFilesAnswersByRowAndByTitleFolder(): void
    {
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [1])->isSuccess());
        $result = $this->service->protectedFiles(new TitleTagRunEffect(changesFiles: true));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $protected = $result->getValue();

        self::assertSame('Keep it', $protected->protectionOf('/media/Protected/Movie.mkv', '')?->policyName, 'The row protects it wherever it is.');
        self::assertSame(100, $protected->mediaFileIdOf('/media/Protected/Movie.mkv'));
        self::assertSame('Keep it', $protected->protectionOf('/media/Protected/Unread.mkv', '/media/Protected')?->policyName);
        self::assertSame(0, $protected->mediaFileIdOf('/media/Protected/Unread.mkv'));
        self::assertNull($protected->protectionOf('/media/Ordinary/Other.mkv', '/media/Ordinary'));
        self::assertNull($protected->protectionOf('/media/Protected Extras/Bonus.mkv', '/media/Protected Extras'));
        self::assertNull($protected->protectionOf('/elsewhere/Movie.mkv', ''));

        $reading = $this->service->protectedFiles(new TitleTagRunEffect(changesFiles: false));
        self::assertTrue($reading->isSuccess());
        self::assertNull($reading->getValue()->protectionOf('/media/Protected/Movie.mkv', '/media/Protected'), 'A run that changes nothing is held to nothing.');
    }

    /** A write asks again, so a policy saved, turned off, or given another tag since is what decides. */
    public function testProtectionOfAnswersForTheMomentItIsAsked(): void
    {
        $effect = new TitleTagRunEffect(changesFiles: true);
        $now = fn(string $path): ?string => $this->service->protectionOf($path, $effect)->getValue()?->policyName;
        self::assertNull($now('/media/Protected/Movie.mkv'));

        $saved = $this->service->save(null, 'Keep it', 'block_mutation', true, [1]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame('Keep it', $now('/media/Protected/Movie.mkv'));
        self::assertNull($now('/media/Ordinary/Other.mkv'));

        self::assertTrue($this->db->exec("UPDATE media_files SET deleted_at = '2026-08-01 00:00:00' WHERE id = 100"));
        self::assertNull($now('/media/Protected/Movie.mkv'), 'A retired row protects nothing.');
        self::assertTrue($this->db->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 100'));

        self::assertTrue($this->service->setEnabled($saved->getValue(), false)->isSuccess());
        self::assertNull($now('/media/Protected/Movie.mkv'));
    }

    /**
     * A task renames, moves, and consumes a file's sidecars with it, so a protected row under
     * the file's own stem holds the file. A longer name that only starts the same does not.
     */
    public function testASidecarOfAProtectedTitleHoldsItsVideo(): void
    {
        $effect = new TitleTagRunEffect(changesFiles: true);
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect('/media/Movies/Alien.en.srt', titlePath: '/media/Elsewhere');
        $fixture->protect('/media/Movies/Brazil 2.mkv', titlePath: '/media/Elsewhere 2', policyName: 'Other');

        self::assertSame('Keep it', $fixture->service->protectionOf('/media/Movies/Alien.mkv', $effect)->getValue()?->policyName);
        self::assertNull($fixture->service->protectionOf('/media/Movies/Alien 3.mkv', $effect)->getValue());
        self::assertNull($fixture->service->protectionOf('/media/Movies/Brazil.mkv', $effect)->getValue());
    }

    /** A step that moves a folder takes what is below it, whichever title owns it, and nothing beside it. */
    public function testProtectionOfAFolderCoversWhatItHolds(): void
    {
        $effect = new TitleTagRunEffect(changesFiles: true);
        $fixture = new TitleTagPolicyFixture(['/media/Show/Season 01' => '/media/Show']);
        $fixture->protect('/media/Films/A/Moved here.mkv', titlePath: '/media/Elsewhere');
        $fixture->protect('/media/Show/Season 01/E01.mkv', titlePath: '/media/Show');
        $named = static fn(string $folder): ?string => $fixture->service->protectionOfFolder($folder, $effect)->getValue()?->policyName;

        self::assertSame('Keep it', $named('/media/Films/A'), 'A file of another title in the folder moves with it.');
        self::assertSame('Keep it', $named('/media/Films'));
        self::assertNull($named('/media/Films/B'));
        self::assertSame('Keep it 2', $named('/media/Show'));
        self::assertSame('Keep it 2', $named('/media/Show/Season 01'), 'A folder inside the title is part of it.');
        self::assertNull($named('/media/Show Extras'));
    }

    /** On a system whose names fold case, a path in another case is the same file. */
    public function testAnotherCaseOfAProtectedFileIsProtectedWhereNamesFoldCase(): void
    {
        $fixture = new TitleTagPolicyFixture(['/media/MOVIES/movie.mkv' => '/media/MOVIES', '/media/movies/New.mkv' => '/media/movies']);
        $fixture->protect('/media/Movies/Movie.mkv', titlePath: '/media/Movies');
        $named = static fn(string $path): ?string => $fixture->service->protectionFromReplacement($path)->getValue()?->policyName;
        $folded = HostPlatform::current()->hasCaseInsensitiveNames() ? 'Keep it' : null;

        self::assertSame('Keep it', $named('/media/Movies/Movie.mkv'));
        self::assertSame($folded, $named('/media/MOVIES/movie.mkv'));
        self::assertSame($folded, $named('/media/movies/New.mkv'), 'So is a new file in the title folder.');
        self::assertNull($named('/media/Other/Movie.mkv'));
    }

    /** A policy whose stored type no version knows protects as the strictest one. */
    public function testAnUnknownPolicyTypeProtects(): void
    {
        $saved = $this->service->save(null, 'Keep it', 'block_mutation', true, [1]);
        self::assertTrue($saved->isSuccess());
        self::assertTrue($this->db->exec("UPDATE tag_definitions SET config_json = '{}'"));

        self::assertSame('Keep it', $this->named(['/media/Protected/Movie.mkv']));
    }

    /** A file no scan has read is protected by the title folder it sits in. */
    public function testProtectionOfAnUnreadFileFollowsItsTitleFolder(): void
    {
        $fixture = new TitleTagPolicyFixture(['/media/Protected/Unread.mkv' => '/media/Protected', '/media/Other/Unread.mkv' => '/media/Other']);
        $fixture->protect('/media/Protected/Movie.mkv', titlePath: '/media/Protected');

        self::assertSame('Keep it', $fixture->service->protectionFromReplacement('/media/Protected/Unread.mkv')->getValue()?->policyName);
        self::assertNull($fixture->service->protectionFromReplacement('/media/Other/Unread.mkv')->getValue());
    }

    /**
     * A launch naming more targets than SQLite's expression depth still gets a verdict.
     *
     * The guard once ORed one predicate per path into a single statement. Past about 500
     * paths SQLite refused to prepare it, so a large selection failed with a database
     * error even on an install without a policy.
     */
    public function testALaunchNamingThousandsOfTargetsGetsAVerdict(): void
    {
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [1])->isSuccess());
        $untagged = [];
        for ($index = 0; $index < 1500; $index++) {
            $untagged[] = '/media/Ordinary/Episode ' . $index . '.mkv';
        }

        self::assertNull($this->named($untagged));

        $withProtected = [...$untagged, '/media/Protected/Movie.mkv'];
        self::assertSame('Keep it', $this->named($withProtected), 'The one protected target among 1501 is found.');

        $directories = [...array_map(static fn(int $n): string => '/media/Folder ' . $n, range(1, 1500)), '/media/Protected'];
        self::assertSame(
            'Keep it',
            $this->named($directories),
            'A title folder among 1501 targets is found.',
        );
    }

    /**
     * Targets match stored paths ASCII case-insensitively, whether exact or as a directory.
     *
     * A backslash-separated directory of Windows reaches the forward-slash paths the library stores,
     * and LIKE wildcard characters in a target are literal text.
     */
    public function testTargetsMatchCaseInsensitivelyAndWildcardsAreLiteral(): void
    {
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [1])->isSuccess());

        foreach (['/MEDIA/protected/movie.MKV', '/Media/PROTECTED', '/media/Protected/'] as $target) {
            self::assertSame(
                'Keep it',
                $this->named([$target]),
                $target . ' covers the protected file.',
            );
        }
        self::assertSame(DIRECTORY_SEPARATOR === '\\' ? 'Keep it' : null, $this->named(['\\media\\Protected']), 'A backslash separates folders on Windows, and on Linux and macOS it is part of a name.');
        foreach (['/media/Prot%', '/media/Protecte_', '/media/Protected.mkv'] as $target) {
            self::assertNull(
                $this->named([$target]),
                $target . ' covers nothing tagged.',
            );
        }
    }

    /**
     * A policy that cannot refuse this run is never matched against paths.
     *
     * A `protect_destructive` policy on the same title as a `block_mutation` one must not
     * hide it, and a policy that only guards the trash move lets a subtitle fix through.
     */
    public function testOnlyAPolicyThatRefusesThisRunIsReported(): void
    {
        self::assertTrue($this->service->save(null, 'Trash only', 'protect_destructive', true, [1])->isSuccess());
        self::assertNull($this->named(['/media/Protected/Movie.mkv']));

        self::assertTrue($this->service->save(null, 'No changes', 'block_mutation', true, [1])->isSuccess());
        self::assertSame('No changes', $this->named(['/media/Protected/Movie.mkv']));
    }

    /**
     * A replace is refused by every enabled policy type, and names the file and the policy.
     *
     * An upload that replaces a file overwrites it, trashes or deletes the old bytes and has
     * no dry run, so no policy type can let it through.
     */
    #[DataProvider('policyTypes')]
    public function testEveryPolicyTypeRefusesAReplace(string $policyType): void
    {
        self::assertTrue($this->service->save(null, 'Keep it', $policyType, true, [1])->isSuccess());

        $verdict = $this->service->guardReplace(['/media/Ordinary/Other.mkv', '/media/Protected/Movie.mkv']);

        self::assertTrue($verdict->isFailure());
        self::assertSame(
            'Movie.mkv belongs to a title the safety policy "Keep it" protects, so it cannot be replaced. '
            . NameMark::fromStars('Choose *Keep Both Files* to upload it under a new name.'),
            $verdict->getMessage(),
        );
    }

    /** @return array<string, array{0: string}> */
    public static function policyTypes(): array
    {
        return [
            'block_mutation'      => ['block_mutation'],
            'protect_destructive' => ['protect_destructive'],
            'require_dry_run'     => ['require_dry_run'],
        ];
    }

    /** A replace of an untagged file, a disabled policy and an empty list all pass. */
    public function testAReplaceNoEnabledPolicyCoversPasses(): void
    {
        self::assertTrue($this->service->save(null, 'Turned off', 'block_mutation', false, [1])->isSuccess());
        self::assertTrue($this->service->guardReplace(['/media/Protected/Movie.mkv'])->isSuccess());

        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [1])->isSuccess());
        self::assertTrue($this->service->guardReplace(['/media/Ordinary/Other.mkv'])->isSuccess());
        self::assertSame('No file is replaced.', $this->service->guardReplace([])->getMessage());
    }

    /** A soft-deleted file cannot make a policy apply. The guard reads live rows only. */
    public function testASoftDeletedFileDoesNotKeepAPolicyAlive(): void
    {
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [1])->isSuccess());
        self::assertTrue($this->db->exec("UPDATE media_files SET deleted_at = '2026-08-01 00:00:00' WHERE id = 100"));

        self::assertNull($this->named(['/media/Protected/Movie.mkv']));
    }

    /**
     * A policy needs a name and at least one usable tag, and the type must be known.
     *
     * `$name === '' || $tags === []` (`:86`) and the id filter above it (`:85`) are the
     * only things stopping a policy that matches nothing, which reads as "protected" on
     * the settings page and protects nothing at all.
     */
    public function testAPolicyNeedsANameARealTagAndAKnownType(): void
    {
        self::assertTrue($this->service->save(null, '   ', 'block_mutation', true, [1])->isFailure(), 'A blank name is not a name.');
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [])->isFailure(), 'No tags, no policy.');
        self::assertTrue($this->service->save(null, 'Keep it', 'block_mutation', true, [0, -3])->isFailure(), 'Non-positive tag ids are not tags.');
        self::assertTrue($this->service->save(null, 'Keep it', 'no_such_type', true, [1])->isFailure(), 'The type is a closed set.');

        self::assertSame([], $this->service->listPolicies()->getValue(), 'None of those wrote a row.');
    }

    /**
     * A saved policy reads back with its type, its tag ids and its enabled flag, and a
     * re-save under the same id replaces the tag set rather than adding to it.
     *
     * Since v47 the policy type lives in `config_json`, not a column, and the row id is
     * shared with rules; `(int)$this->db->lastInsertRowID()` is what stops a new policy
     * being mistaken for definition 1 and rewriting that rule's tags.
     */
    public function testASavedPolicyReadsBackWithItsTypeTagsAndFlagAndAReSaveReplacesTheTagSet(): void
    {
        $this->seedTag(2, 'second');
        $created = $this->service->save(null, 'Keep it', 'require_dry_run', true, [1, 1, 2]);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $id = $created->getValue();
        self::assertGreaterThan(0, $id);

        $policies = $this->service->listPolicies()->getValue();
        self::assertCount(1, $policies);
        self::assertSame('Keep it', $policies[0]['name']);
        self::assertSame('require_dry_run', $policies[0]['policy_type']);
        self::assertSame([1, 2], $policies[0]['tag_ids'], 'The duplicate tag id is written once.');
        self::assertSame(1, RowCast::int($policies[0]['enabled'] ?? null));

        $updated = $this->service->save($id, 'Keep it', 'block_mutation', false, [2]);
        self::assertTrue($updated->isSuccess(), $updated->getMessage());

        $policies = $this->service->listPolicies()->getValue();
        self::assertCount(1, $policies, 'A re-save updates rather than inserting.');
        self::assertSame([2], $policies[0]['tag_ids'], 'The tag set is replaced, not merged.');
        self::assertSame('block_mutation', $policies[0]['policy_type']);
        self::assertSame(0, RowCast::int($policies[0]['enabled'] ?? null));

        self::assertTrue($this->service->delete($id)->isSuccess());
        self::assertSame([], $this->service->listPolicies()->getValue());
        self::assertSame(
            0,
            (int) $this->db->querySingle('SELECT COUNT(*) FROM tag_definition_tags'),
            'The delete takes the policy\'s tag rows with it.',
        );
    }

    /**
     * The policy that refuses a mutating launch naming these targets, or null.
     *
     * @param list<string> $targets
     */
    private function named(array $targets): ?string
    {
        $verdict = $this->service->guardLaunch(new TitleTagRunEffect(changesFiles: true), $targets);
        self::assertTrue($verdict->isSuccess(), $verdict->getMessage());

        return $verdict->getValue()?->protection->policyName;
    }

    private function seedTag(int $id, string $key): void
    {
        $now = '2026-08-30 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
             VALUES ({$id}, '{$key}', '{$key}', '{$key}', '{$now}', '{$now}')",
        ));
    }

    private function assignTag(int $titleId, int $tagId): void
    {
        $now = '2026-08-30 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at)
             VALUES ({$titleId}, {$tagId}, 'person', '', '{$now}')",
        ));
    }

    private function seedTitle(int $titleId, int $itemId, int $fileId, string $path): void
    {
        $now = '2026-08-30 00:00:00';
        self::assertTrue($this->db->exec(
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             VALUES ({$titleId}, 'Title {$titleId}', '" . dirname($path) . "', 'movie', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at)
             VALUES ({$itemId}, {$titleId}, '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES ({$fileId}, {$itemId}, '{$path}', '" . basename($path) . "', 'mkv', 1, 1, '{$now}')",
        ));
    }
}
