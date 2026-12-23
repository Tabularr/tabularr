<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\ScriptTaskApi;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The classes marked `#[ScriptTaskApi]` are exactly the public set listed here, each with its
 * reason. A class joins the set with a line here, a row in SCRIPT_TASKS.md and its attribute in
 * the same commit. The marks
 * are found by parsing with names resolved, as the probe and the PHPStan rule read them, so an
 * import, an alias and a fully qualified name all count. See CODING_STANDARDS "Script tasks —
 * the public set".
 */
final class ScriptTaskApiInventoryTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../../src';
    private const string MARKS = __DIR__ . '/../../Fixtures/ScriptTaskApiMarks';
    private const string TOPIC_DOC = __DIR__ . '/../../../docs/SCRIPT_TASKS.md';

    /** @var list<class-string> */
    private const array PUBLIC_SET = [
        \App\Config\Config::class,
        \App\Config\Model\MediaKind::class,
        \App\Connections\Registry\ConnectionRole::class,
        \App\Core\Database\BuiltQuery::class,
        \App\Core\Database\SqlFragment::class,
        \App\Core\Database\SqlPlaceholderAllocator::class,
        \App\Core\Files\OutputTempPathProvider::class,
        \App\Core\Logging\LogCategory::class,
        \App\Core\Logging\LogText::class,
        \App\Core\Logging\LoggerInterface::class,
        \App\Core\Models\LogLevel::class,
        \App\Core\Models\Result::class,
        \App\Core\Models\WorkStops::class,
        \App\Core\Process\CommandLine::class,
        \App\Core\Process\CommandRunner::class,
        \App\Core\Process\ExternalTool::class,
        \App\Core\Process\WindowsLongPath::class,
        \App\Core\RowReference::class,
        \App\Core\Utils\BitrateFormatter::class,
        \App\Core\Utils\ByteFormatter::class,
        \App\Core\Utils\Cast::class,
        \App\Core\Utils\CountFormatter::class,
        \App\Core\Utils\DisplayUtils::class,
        \App\Core\Utils\DurationFormatter::class,
        \App\Core\Utils\LanguageMatcher::class,
        \App\Core\Utils\LanguageUtils::class,
        \App\Core\Utils\PathNormalizer::class,
        \App\Core\Utils\PlaybackClock::class,
        \App\Core\Utils\ResultHandler::class,
        \App\Core\Utils\SettingsPath::class,
        \App\Core\ValueCatalog::class,
        \App\Library\FileUse\FileUseCause::class,
        \App\MediaInfo\Models\MediaInfoAudio::class,
        \App\MediaInfo\Models\MediaInfoRecord::class,
        \App\MediaInfo\Models\MediaInfoVideo::class,
        \App\MediaInfo\Services\MediaInfoService::class,
        \App\MediaInfo\VideoBitrate::class,
        \App\MediaInfo\VideoBitrateFigure::class,
        \App\MediaInfo\VideoBitrateSource::class,
        \App\MediaProcessing\Metadata\Providers\MkvMergeProvider::class,
        \App\MediaProcessing\Pipeline\Models\TaskRunFile::class,
        \App\MediaProcessing\Pipeline\Services\FileInstaller::class,
        \App\Tasks\Batch\Contracts\ClosingNoteInterface::class,
        \App\Tasks\Batch\Contracts\ComparesSeasonFilesInterface::class,
        \App\Tasks\Batch\Contracts\LeavesScopeUncheckedInterface::class,
        \App\Tasks\Batch\Contracts\RunCompletionProcessorInterface::class,
        \App\Tasks\Batch\Models\BatchContext::class,
        \App\Tasks\Batch\Models\BatchMode::class,
        \App\Tasks\Batch\Models\ReportUnit::class,
        \App\Tasks\Batch\Models\SearchMode::class,
        \App\Tasks\Batch\Processors\AbstractBatchProcessor::class,
        \App\Tasks\Batch\Results\FileReport::class,
        \App\Tasks\Batch\Results\FileReportDetail::class,
        \App\Tasks\Batch\Results\FileReportTagTone::class,
        \App\Tasks\Batch\Results\ItemResult::class,
        \App\Tasks\Batch\Results\OutputFile::class,
        \App\Tasks\Batch\Results\OutputKind::class,
        \App\Tasks\Batch\Results\ProcessOutcome::class,
        \App\Tasks\Batch\Results\ProcessOutcomeBuilder::class,
        \App\Tasks\Batch\Results\SkipNote::class,
        \App\Tasks\Batch\Results\SkipReason::class,
        \App\Tasks\Batch\Results\TaskSkip::class,
        \App\Tasks\Batch\Results\TrackLabels::class,
        \App\Tasks\Contracts\ReadsConnections::class,
        \App\Tasks\Contracts\Schedulable::class,
        \App\Tasks\Contracts\StagedAdjustment::class,
        \App\Tasks\Contracts\StagedAdjustmentKind::class,
        \App\Tasks\Contracts\Task::class,
        \App\Tasks\Contracts\Triggerable::class,
        \App\Tasks\Execution\Models\TaskResultProfile::class,
        \App\Tasks\Execution\TaskRunOptions::class,
        \App\Tasks\Facts\LibraryLookups::class,
        \App\Tasks\Facts\LiveFileQuery::class,
        \App\Tasks\Facts\MediaInfoConditions::class,
        \App\Tasks\Facts\MediaManagerFiles::class,
        \App\Tasks\Facts\ReleaseNames::class,
        \App\Tasks\Facts\ReleaseSamples::class,
        \App\Tasks\Facts\ScopedLiveFiles::class,
        \App\Tasks\Facts\SubtitleFiles::class,
        \App\Tasks\Facts\VideoCopies::class,
        \App\Tasks\Facts\VideoPictures::class,
        \App\Tasks\Logging\BatchLogPresenter::class,
    ];

    public function testTheMarkedClassesAreThePublicSet(): void
    {
        $marked = self::markedClasses(self::SOURCE);
        foreach ($marked as $class) {
            self::assertTrue(class_exists($class) || interface_exists($class) || enum_exists($class), $class);
            self::assertNotSame([], (new ReflectionClass($class))->getAttributes(ScriptTaskApi::class), $class . ' is parsed as marked but does not carry the attribute.');
        }
        $expected = self::PUBLIC_SET;
        sort($expected);

        self::assertSame($expected, $marked, 'The public set changed. A class joins it with its attribute, its reason and a line here.');
    }

    public function testEveryMarkGivesItsReasonInOneSentence(): void
    {
        foreach (self::PUBLIC_SET as $class) {
            $attributes = (new ReflectionClass($class))->getAttributes(ScriptTaskApi::class);
            self::assertCount(1, $attributes, $class);
            $reason = $attributes[0]->newInstance()->reason;

            self::assertMatchesRegularExpression('/^[A-Z][^.]*(?:\(\)[^.]*)*\.$/', $reason, $class . ' gives its reason in one sentence.');
        }
    }

    /** SCRIPT_TASKS.md "The public set" lists each class with the reason its mark gives. */
    public function testTheTopicDocListsEachClassWithItsReason(): void
    {
        $doc = (string) file_get_contents(self::TOPIC_DOC);
        $section = (string) strstr((string) strstr($doc, "\n## The public set\n"), "\n| Class |");
        preg_match_all('/^\| `([A-Za-z\\\\]+)` \| (.+) \|$/m', $section, $rows, PREG_SET_ORDER);
        $listed = [];
        foreach ($rows as $row) {
            $listed['App\\' . $row[1]] = $row[2];
        }
        $expected = [];
        foreach (self::PUBLIC_SET as $class) {
            $expected[$class] = (new ReflectionClass($class))->getAttributes(ScriptTaskApi::class)[0]->newInstance()->reason;
        }
        ksort($expected);
        ksort($listed);

        self::assertSame($expected, $listed, 'SCRIPT_TASKS.md "The public set" names each marked class with the reason its mark gives.');
    }

    /** A mark counts however its name is written, and a mention in a comment or a string does not. */
    public function testAMarkIsFoundHoweverItsNameIsWritten(): void
    {
        self::assertSame([
            'Tests\Fixtures\ScriptTaskApiMarks\Aliased',
            'Tests\Fixtures\ScriptTaskApiMarks\FullyQualified',
            'Tests\Fixtures\ScriptTaskApiMarks\Imported',
        ], self::markedClasses(self::MARKS));
    }

    /**
     * Every class under $directory that carries `#[ScriptTaskApi]`, sorted. The names are
     * resolved before the attribute is compared, so an import, an alias and a fully qualified
     * name read the same.
     *
     * @return list<string>
     */
    private static function markedClasses(string $directory): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $finder = new NodeFinder();
        $marked = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $statements = (new NodeTraverser(new NameResolver()))->traverse($parser->parse((string) file_get_contents($file->getPathname())) ?? []);
            foreach ($finder->findInstanceOf($statements, ClassLike::class) as $class) {
                foreach ($class->attrGroups as $group) {
                    foreach ($group->attrs as $attribute) {
                        if ($attribute->name->toString() === ScriptTaskApi::class && $class->namespacedName !== null) {
                            $marked[] = $class->namespacedName->toString();
                        }
                    }
                }
            }
        }
        sort($marked);

        return $marked;
    }
}
