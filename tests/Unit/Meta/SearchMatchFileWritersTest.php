<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\MetadataProvider\SearchMatchHolds;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\User\Metadata\WriteNfoFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds every file Tabularr writes from a title's data to one rule: a title whose only match is one
 * TMDB or TheTVDB found by searching its name writes no file until a person confirms the match,
 * and no file takes a provider's image through a search match. `SearchMatchHold` is the rule,
 * `SearchMatchHolds` reads it, and `SkipsSearchMatchedTitles` gives a task its reason.
 *
 * Each class under `src/` that names one of {@see READERS}, the classes that hand a title's data to
 * a file name, an NFO file, or an image beside the video, is listed in {@see CLASSIFIED}: as one that
 * holds the title back itself, which must then read the rule, or with the reason it needs not. A new
 * class that names a reader fails here until it is listed, so a new file writer cannot skip the rule
 * by accident. A provider's image reaches a file only through the `...ForFiles()` methods of
 * `TitleArtworkResolver`, and {@see PROVIDER_ART_FOR_PAGES} lists the classes that may read every
 * provider's image, because they show it on a page.
 */
final class SearchMatchFileWritersTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../src/';

    /** The classes that hand a title's data to a file a task writes. */
    private const array READERS = [
        'TemplateContextSource', 'TemplateContextLoader', 'FilenameTemplateEngine',
        'NfoWriter', 'NfoPlanner', 'NfoComposer',
        'ArtworkExporter', 'EpisodeRenamePlanner', 'TitleFolderTemplateRename',
    ];

    /** The value a class that holds the title back itself has in {@see CLASSIFIED}. */
    private const string HOLDS = 'holds';

    /** Each class that names a reader, by its path under `src/`, and how it keeps a guess out of a file. */
    private const array CLASSIFIED = [
        'Tasks/User/Manage/RenameFiles.php' => self::HOLDS,
        'Tasks/User/Metadata/WriteNfoFiles.php' => self::HOLDS,
        'Tasks/User/Metadata/ExportArtwork.php' => self::HOLDS,
        'Tasks/User/Convert/SetFileTitlesFromMediaTitles.php' => self::HOLDS,
        'Tasks/User/Rename/RenameToEpisodeOrder.php' => self::HOLDS,
        'Tasks/User/Rename/RenameTitleFoldersFromTemplate.php' => self::HOLDS,
        'Web/Controllers/FileDialogController.php' => self::HOLDS,
        'Tasks/User/Rename/RenameFromTemplate.php' => 'Names its files through RenameFiles and its title folder through TitleFolderTemplateRename, which hold the title back.',
        'Tasks/User/Rename/TitleFolderNameOptions.php' => 'Cleans a title the media manager holds as a file name writes it, to find it in the name that media manager gives, and writes nothing.',
        'Tasks/User/Rename/TitleFolderTemplateState.php' => 'The states of TitleFolderTemplateRename, which holds the title back.',
        'Tasks/User/Manage/MoveEpisodesIntoSeasonFolders.php' => 'Names a season folder, which takes a title\'s other fields only when the Season Folder Format names one, and its own season otherwise, so no provider\'s match reaches the name.',
        'Tasks/Plans/RenamePlan.php' => 'The plan RenameFiles carries out, which holds the title back.',
        'Tasks/User/Rename/EpisodeRenameRun.php' => 'Puts back watch history and renames a run made, which RenameToEpisodeOrder held back, or undoes it.',
        'Tasks/User/Rename/EpisodeRenameRunFactory.php' => 'Makes EpisodeRenameRun.',
        'Library/Rename/FilenameTemplate.php' => 'Parses a template and writes nothing.',
        'Library/Rename/TemplateDetailedMediaInfoNeed.php' => 'Says which MediaInfo fields a template reads and writes nothing.',
        'MediaProcessing/Splitting/SplitSegmentNamer.php' => 'Names the parts of a file it splits from the file\'s own name and numbers, with no title data.',
        'Nfo/Writing/NfoComparedTag.php' => 'A tag of the NFO sheet, which shows a file and writes none.',
        'Web/Services/EpisodeRenameOnCard.php' => 'The Episode Matching card shows what a run would do from the plan of EpisodeRenamePlanner, which holds the title back.',
        'Web/Services/Files/NfoCompareReader.php' => 'Shows an NFO file beside what Tabularr would write, and writes none.',
        'Config/SettingsRegistry.php' => 'Names Bulk Rename in a setting\'s description.',
        'Kernel/Definitions/LibraryDefinitions.php' => 'Wires the readers into the container.',
    ];

    /**
     * The readers that hold the title back themselves, because more than one task plans with them,
     * or because a page shows their plan as the task's run carries it out.
     */
    private const array READERS_THAT_HOLD = [
        'Tasks/User/Rename/TitleFolderTemplateRename.php',
        'MetadataProvider/EpisodeRename/EpisodeRenamePlanner.php',
    ];

    /** The classes that may read every provider's image, because they show it on a page and write no file. */
    private const array PROVIDER_ART_FOR_PAGES = [
        'Library/Artwork/CachedTitleArtwork.php' => 'The artwork proxy and its cache, which serve the pages.',
    ];

    public function testEveryClassThatNamesAReaderIsClassified(): void
    {
        $unlisted = [];
        foreach ($this->sources() as $relative => $code) {
            if ($this->namesAReader($relative, $code) && !isset(self::CLASSIFIED[$relative])) {
                $unlisted[] = $relative;
            }
        }

        self::assertSame([], $unlisted, 'Each class here hands a title\'s data to a file. Hold a title whose only match is a search match back through SearchMatchHolds and SkipsSearchMatchedTitles, and list the class in CLASSIFIED, or list it with the reason it needs not.');
    }

    public function testEveryListedClassStillNamesAReader(): void
    {
        $stale = [];
        foreach (array_keys(self::CLASSIFIED) as $relative) {
            $code = @file_get_contents(self::SRC . $relative);
            if ($code === false || !$this->namesAReader($relative, $code)) {
                $stale[] = $relative;
            }
        }

        self::assertSame([], $stale, 'These classes name no reader any more, so their entry in CLASSIFIED is stale.');
    }

    /** @return iterable<string, array{string}> */
    public static function holders(): iterable
    {
        foreach (self::CLASSIFIED as $relative => $how) {
            if ($how === self::HOLDS) {
                yield $relative => [$relative];
            }
        }
        foreach (self::READERS_THAT_HOLD as $relative) {
            yield $relative => [$relative];
        }
    }

    #[DataProvider('holders')]
    public function testAClassThatHoldsTheTitleBackReadsTheRule(string $relative): void
    {
        $code = (string) file_get_contents(self::SRC . $relative);

        self::assertMatchesRegularExpression('/\$this->searchMatchHolds->held|\$this->searchMatch(File)?Skip(For)?\(/', $code, $relative . ' must ask SearchMatchHolds, or a method of SkipsSearchMatchedTitles, before it writes.');
        if (str_starts_with($relative, 'Tasks/User/') && preg_match('/\$this->searchMatch(File)?Skip(For)?\(/', $code) === 1) {
            self::assertStringContainsString('use SkipsSearchMatchedTitles;', $code, $relative . ' gives the trait\'s reason, so it uses the trait.');
        }
    }

    public function testOnlyThePagesReadEveryProvidersImage(): void
    {
        $readers = [];
        foreach ($this->sources() as $relative => $code) {
            if (preg_match('/->resolve(Season|Episode)?FromProviders\(/', $code) === 1 && !isset(self::PROVIDER_ART_FOR_PAGES[$relative])) {
                $readers[] = $relative;
            }
        }

        self::assertSame([], $readers, 'A file Tabularr writes takes a provider\'s image through TitleArtworkResolver::resolveFromProvidersForFiles() or resolveSeasonFromProvidersForFiles(), which skip a provider whose match is a search match. Only a class that shows the image on a page reads every provider\'s, and it is listed in PROVIDER_ART_FOR_PAGES.');
    }

    /** The task's reason and the Bulk Rename dialog's sentence say the same words. */
    public function testTheTasksReasonIsTheDialogsSentence(): void
    {
        $constant = new \ReflectionClassConstant(WriteNfoFiles::class, 'MATCH_NOT_CONFIRMED');

        self::assertSame(SearchMatchHolds::REASON, $constant->getValue());
        self::assertContains(SkipsSearchMatchedTitles::class, (new \ReflectionClass(WriteNfoFiles::class))->getTraitNames());
    }

    /**
     * Each task whose run can give the reason counts such a file as blocked, the task monitor's word
     * for a file the task could not work on, because the task declares the reason itself.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function tasksGivingTheReason(): iterable
    {
        foreach ([
            \App\Tasks\User\Metadata\WriteNfoFiles::class, \App\Tasks\User\Metadata\ExportArtwork::class,
            \App\Tasks\User\Manage\RenameFiles::class, \App\Tasks\User\Rename\RenameFromTemplate::class,
            \App\Tasks\User\Rename\RenameTitleFoldersFromTemplate::class, \App\Tasks\User\Rename\RenameToEpisodeOrder::class,
        ] as $class) {
            yield basename(str_replace('\\', '/', $class)) => [$class];
        }
    }

    /** @param class-string $class */
    #[DataProvider('tasksGivingTheReason')]
    public function testATaskThatGivesTheReasonCountsTheFileAsBlocked(string $class): void
    {
        self::assertTrue(\App\Tasks\Batch\Results\BlockedReasons::contain($class, 'The title\'s TVDB and TMDB match must be confirmed first'));
    }

    private function namesAReader(string $relative, string $code): bool
    {
        $own = basename($relative, '.php');
        if (in_array($own, self::READERS, true)) {
            // A reader handing its data to another reader is the inside of one file writer.
            return false;
        }
        foreach (self::READERS as $reader) {
            if ($reader !== $own && preg_match('/\b' . $reader . '\b/', $code) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return iterable<string, string> each PHP file under `src/` by its path below it */
    private function sources(): iterable
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(self::SRC)));
            yield $relative => (string) file_get_contents($file->getPathname());
        }
    }
}
