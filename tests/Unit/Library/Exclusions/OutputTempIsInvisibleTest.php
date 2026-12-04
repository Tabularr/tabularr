<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Config\Cli\RunOptions;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\TempDirectoryNames;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlace;
use App\Library\Exclusions\AppFolderRule;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Scanner\FileSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The app's own output temp is invisible to everything that indexes.
 *
 *  Two readers have to agree, and the failure mode if one does not is not a warning
 * anywhere. It is a library row for a file that will not exist in a minute, and a media
 * server told to rescan a folder because a remux started writing into it. So each is
 * asserted here rather than trusted to the shared helper they both call. (The watcher is
 * the third reader and needs no case of its own: it asks {@see ScanExclusionPolicy} the
 * same two questions this file pins.)
 *
 * The near-misses matter as much: a title folder legitimately named `tmp`, or one called
 * `.tmpx`, belongs to the user and must stay visible. That is why the predicate matches
 * whole path SEGMENTS and not substrings.
 */
final class OutputTempIsInvisibleTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('tmpscan') . '/tmpscan';
        mkdir($this->root . '/Movie (2020)/' . TempDirectoryNames::OUTPUT, 0777, true);
        mkdir($this->root . '/Movie (2020)/tmp', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->root . '/Movie (2020)/*/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->root . '/Movie (2020)');
    }

    // The disk walk

    /**
     * The cheapest place to be blind, and the one that matters most: a file inside the
     * output temp is never a candidate, so it never reaches the filter, the pipeline or
     * the database at all.
     */
    public function testTheDiskWalkNeverOffersAFileInsideTheOutputTemp(): void
    {
        $inFlight = $this->root . '/Movie (2020)/' . TempDirectoryNames::OUTPUT . '/Movie.a1b2c3d4.mkv';
        file_put_contents($inFlight, 'half a remux');
        $real = $this->root . '/Movie (2020)/Movie.mkv';
        file_put_contents($real, 'the real one');
        $userTmp = $this->root . '/Movie (2020)/tmp/Notes.mkv';
        file_put_contents($userTmp, "the user's own folder");

        mkdir($this->root . '/.trash/task', 0777, true);
        $trashed = $this->root . '/.trash/task/copy.mkv';
        file_put_contents($trashed, 'old');
        file_put_contents($trashed . '.trashed', 'archived');
        $found = $this->walk();
        self::assertNotContains($this->slashed($trashed), $found);
        self::assertNotContains($this->slashed($trashed . '.trashed'), $found);

        self::assertContains($this->slashed($real), $found);
        self::assertContains(
            $this->slashed($userTmp),
            $found,
            'a folder the user called "tmp" is not ours to hide',
        );
        self::assertNotContains($this->slashed($inFlight), $found);
    }

    /**
     * With Skip Hidden Paths off a dot file enters the library. The app's own files never do,
     * whatever a person called the folder that holds them.
     */
    public function testTheAppsOwnFilesStayOutWhileHiddenPathsAreRead(): void
    {
        $files = [
            'user'         => '/Movie (2020)/.Movie.en.mka',
            'temp'         => '/Movie (2020)/' . TempDirectoryNames::OUTPUT . '/Movie.a1b2c3d4.mkv',
            'trash'        => '/.trash/task/Movie.mkv.trashed',
            'probe'        => '/' . TempDirectoryNames::WRITE_PROBE_PREFIX . 'a1b2c3d4',
            'chosen trash' => '/Deleted Files/task/Movie.mkv',
            'chosen temp'  => '/Work/4711/frame.jpg',
            'chosen transcode' => '/Streams/transcode/hls/12_0_abc_snone_bfull/seg_00000.ts',
        ];
        foreach ($files as $file) {
            if (!is_dir(dirname($this->root . $file))) {
                mkdir(dirname($this->root . $file), 0777, true);
            }
            file_put_contents($this->root . $file, 'x');
        }
        $places = [
            AppFolder::Trash->value => new AppFolderPlace([$this->slashed($this->root) . '/Deleted Files']),
            AppFolder::Temp->value => new AppFolderPlace([$this->slashed($this->root) . '/Work']),
            AppFolder::Transcode->value => new AppFolderPlace([$this->slashed($this->root) . '/Streams']),
        ];

        $found = $this->walk($this->policy()->withAppFolders(AppFolderRule::of($places, [$this->slashed($this->root)])));

        self::assertSame([$this->slashed($this->root . $files['user'])], $found);
        self::assertContains($this->slashed($this->root . $files['chosen trash']), $this->walk(), 'the setting is what leaves the folder out');
    }

    // The scan pipeline

    /** @return list<array{string, bool}> */
    public static function paths(): array
    {
        return [
            ['/media/Movie (2020)/.tmp/Movie.a1b2c3d4.mkv', true],
            ['/media/Movie (2020)/tmp/Movie.mkv', false],
            ['/media/Movie (2020)/.tmpx/Movie.mkv', false],
            ['/media/Movie (2020)/Movie.mkv', false],
            ['/media/.trash/task/Movie.mkv', true],
            ['/media/.trash/task/Movie.mkv.trashed', true],
            ['/media/.trash-old/Movie.mkv', false],
            // A copy in a Trash Directory of another name, or in one the setting no longer names.
            ['/media/Deleted Files/Movie (2020)/Movie.mkv.trashed', true],
            ['/media/Movie (2020)/Movie.trashed.mkv', false],
            // A write probe's file, which a crash can leave behind.
            ['/media/.write-probe-a1b2c3d4', true],
            ['/media/.write-probe-notes/Movie.mkv', false],
        ];
    }

    /**
     *  With NO user rules configured, which is most installs. The built-in rule runs
     * ahead of the user's and independently of whether there are any. An exclusion that
     * only worked once somebody wrote an unrelated rule would be no exclusion at all.
     */
    #[DataProvider('paths')]
    public function testTheScanPipelineIgnoresTheOutputTempWithNoUserRules(string $path, bool $ignored): void
    {
        self::assertSame($ignored, $this->policy()->isIgnored($path));
    }

    #[DataProvider('paths')]
    public function testAndWithUserRulesThatSayNothingAboutIt(string $path, bool $ignored): void
    {
        self::assertSame($ignored, $this->policy(['nfo'])->isIgnored($path));
    }

    /**
     * The directory question, which the watcher asks on an inotify `ISDIR` event: the
     * `.tmp/` the app just created must not become a targeted scan of the whole folder.
     */
    public function testTheDirectoryItselfIsIgnoredToo(): void
    {
        self::assertTrue($this->policy()->isIgnoredDirectory('/media/Movie (2020)/.tmp'));
        self::assertFalse($this->policy()->isIgnoredDirectory('/media/Movie (2020)/tmp'));
        self::assertTrue($this->policy()->isIgnoredDirectory('/media/.trash'));
    }

    /**
     * The walk hands the `.tmp/` directories it pruned to the orphaned output temp sweep,
     * which deletes day-old files in them. A `.trash` is pruned too, but never handed over,
     * because every copy in it belongs to the trash ledgers.
     */
    public function testOnlyOutputTempDirectoriesReachTheOrphanSweep(): void
    {
        mkdir($this->root . '/.trash/task', 0777, true);
        file_put_contents($this->root . '/.trash/task/copy.mkv.trashed', 'archived');

        $swept = array_map($this->slashed(...), $this->search()->getOutputTempDirectories());

        self::assertSame([$this->slashed($this->root . '/Movie (2020)/' . TempDirectoryNames::OUTPUT)], $swept);
    }

    // Helpers

    /** @return list<string> */
    private function walk(?ScanExclusionPolicy $policy = null): array
    {
        return array_values(array_map($this->slashed(...), $this->search($policy)->getFiles()));
    }

    private function search(?ScanExclusionPolicy $policy = null): FileSearch
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isSkipHidden')->willReturn(false);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([$this->root]);
        $runOptions->method('isRunAll')->willReturn(false);

        $policies = self::createStub(ScanExclusionPolicyFactory::class);
        $policies->method('current')->willReturn($policy ?? $this->policy());

        $search = new FileSearch(
            FileTransferFactory::silentLogger(),
            $runOptions,
            self::createStub(LibraryRegistry::class),
            $policies,
        );
        $search->search();

        return $search;
    }

    /** @param list<string> $ignoreExtensions */
    private function policy(array $ignoreExtensions = []): ScanExclusionPolicy
    {
        return ScanExclusionPolicy::fromLists($ignoreExtensions, [], [], []);
    }

    private function slashed(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
