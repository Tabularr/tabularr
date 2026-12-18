<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Libraries\UnscannedFileCount;
use App\Library\Libraries\UnscannedFileCounter;
use App\Library\Scanner\NullRowUpdatePublisher;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanProgressReporterFactory;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanScope;
use App\Library\ValueObjects\ScanStart;
use Override;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A walk the planner splits into slices asks the media servers what the unscanned libraries
 * hold before its first slice, and counts the walk against that until the last slice.
 */
final class SlicedWalkCountTest extends ControllerDatabaseTest
{
    private string $new = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedTitle(101, 'Known', $this->libraryPath . '/Known', ['kind' => 'series']);
        $this->seedFile(101, 101, $this->libraryPath . '/Known/a.mkv');
        $this->db->exec('UPDATE media_files SET library_id = 1 WHERE id = 101');
        foreach ([$this->libraryPath . '/Known/a.mkv', $this->new . '/Show/a.mkv', $this->new . '/Show/b.mkv', $this->new . '/Show/c.mkv'] as $path) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'fixture');
            touch($path, 1);
        }
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function definitionOverrides(): array
    {
        $this->new = $this->root . '/New';
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('unstartedPathIds')->willReturn(Result::successWithArray([]));
        $firstScans->method('unstampedPaths')->willReturn(Result::successWithArray([
            ['library_id' => 2, 'name' => 'New', 'path' => $this->new, 'created_at' => ''],
        ]));
        $servers = $this->createMock(UnscannedFileCounter::class);
        $servers->expects(self::once())->method('count')->with([$this->new])
            ->willReturn(new UnscannedFileCount(900, 0, [$this->new]));

        return [
            LibraryRegistry::class => FixedLibraryRegistry::of([
                new Library('library', 'Library', '', [new LibraryPath($this->libraryPath, 'series', 1, null, false)]),
                new Library('new', 'New', '', [new LibraryPath($this->new, 'series', 1, null, false)]),
            ]),
            LibraryFirstScans::class => $firstScans,
            UnscannedFileCounter::class => $servers,
        ];
    }

    public function testTheWalkCountsTheUnscannedLibraryBeforeItReachesIt(): void
    {
        $listener = new RecordingScanProgressListener();
        $progress = $this->service(ScanProgressReporterFactory::class)->create(ScanGates::scan(), $listener);
        // LibraryScanner opens the walk's step before the pipeline walks.
        $progress->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');

        $this->service(ScannedFilePipeline::class)->reconcile(
            new NullRowUpdatePublisher(),
            $progress,
            new ScanScope([$this->libraryPath, $this->new]),
            start: ScanStart::Person,
        );

        // The walk hands its count to the run's results bar, beside its line.
        $totals = [];
        foreach ($listener->events as [$phase, , , $checked]) {
            if ($phase === ScanPhase::reconcile() && $checked !== null) {
                $totals[] = $checked->total;
            }
        }
        self::assertGreaterThan(900, $totals[0], 'The first slice counts the 900 files the media servers counted.');
        self::assertLessThan(10, $totals[count($totals) - 1], 'The last slice counts the files the walk found.');
    }
}
