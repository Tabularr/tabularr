<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\DataFolder\HandFilledFolder;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\TaskOptionSchemaCheck;
use App\Tasks\Scripts\ScriptTaskFileShape;
use App\Tasks\Scripts\ScriptTaskInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What the probe's child answers for a file the shape check accepts: the declaration, or the
 * reason the attribute is refused. Each fixture is loaded once, because a declared class stays
 * declared for the process.
 */
final class ScriptTaskInspectorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string FIXTURES = __DIR__ . '/../../../Fixtures/script-tasks';

    private HandFilledFolder $folder;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('script-inspector');
        $this->folder = new HandFilledFolder($this->directory);
    }

    private function inspector(): ScriptTaskInspector
    {
        $rows = self::createStub(\App\Tasks\Scripts\ScriptTaskRepository::class);
        $rows->method('all')->willReturn(\App\Core\Models\Result::successWithArray([]));

        return new ScriptTaskInspector(
            new ScriptTaskFileShape(),
            new TaskOptionSchemaCheck(),
            new \App\Tasks\Scripts\ScriptTaskKeyCheck(new \App\Tasks\Execution\TaskRegistry(), $rows, self::createStub(\App\Core\Utils\ResultHandler::class)),
        );
    }

    private function place(string $name): void
    {
        copy(self::FIXTURES . '/' . $name . '.php', $this->directory . '/' . $name . '.php');
    }

    public function testAGoodFileAnswersItsDeclarationAndFingerprint(): void
    {
        $this->place('GoodTask');

        $inspection = $this->inspector()->inspect($this->folder, 'GoodTask.php');

        self::assertTrue($inspection->isSuccess(), $inspection->getMessage());
        self::assertSame(hash_file('sha256', $this->directory . '/GoodTask.php'), $inspection->getValue()->sha256);
        self::assertSame('Tabularr\ScriptTasks\GoodTask', $inspection->getValue()->declaration->className);
        self::assertSame('9e0c41aa', $inspection->getValue()->declaration->definition()->getKey());
        self::assertSame('find', $inspection->getValue()->declaration->definition()->getCategory());
    }

    /**
     * The runner reads a script's #[ReadsConnections] when the run ends, after its files were
     * changed, so a mark it cannot build is refused when the script loads rather than failing
     * the run at its end, and a mark it can build is taken.
     */
    public function testAConnectionsMarkTheRunnerCanReadIsTaken(): void
    {
        $this->place('ReadsConnectionsMark');

        $inspection = $this->inspector()->inspect($this->folder, 'ReadsConnectionsMark.php');

        self::assertTrue($inspection->isSuccess(), $inspection->getMessage());
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedAttributes(): iterable
    {
        yield 'a key outside the pattern' => ['BadKey', 'has the key "NOT-A-KEY", and a key is eight lowercase hexadecimal characters with at least one letter'];
        yield 'the system scope' => ['SystemScope', 'declares the scope "system", and a script is a user task'];
        yield 'an unknown category' => ['UnknownCategory', 'declares the category "general", which is none of audio, check, connections, convert, find, fix, manage, rename, report, subtitles'];
        yield 'a plan' => ['DeclaresAPlan', 'declares a plan, which only a built-in dialog can write'];
        yield 'built-in presets' => ['DeclaresBuiltInPresets', 'declares built-in presets, which are written at every boot of the web worker'];
        yield 'a restore in File History' => ['DeclaresFileHistoryRestores', 'declares fileHistoryRestores, and only a built-in task records the track properties that ' . NameMark::of('File History') . ' writes back'];
        yield 'no attribute' => ['NoTaskAttribute', 'Tabularr\ScriptTasks\NoTaskAttribute carries no #[Task] attribute.'];
        yield 'an attribute that cannot be built' => ['MissingWritesFiles', 'The #[Task] attribute of Tabularr\ScriptTasks\MissingWritesFiles cannot be read'];
        yield 'a connections mark that cannot be built' => ['UnreadableConnectionMark', 'The #[ReadsConnections] attribute of Tabularr\\ScriptTasks\\UnreadableConnectionMark cannot be read'];
        yield 'options that break the rules' => ['BreaksTheOptionRules', 'keep_small: the checkbox label "small files only" does not start with a verb'];
    }

    #[DataProvider('refusedAttributes')]
    public function testAnAttributeAScriptCannotDeclareIsRefused(string $name, string $problem): void
    {
        $this->place($name);

        $inspection = $this->inspector()->inspect($this->folder, $name . '.php');

        self::assertTrue($inspection->isFailure());
        self::assertStringContainsString($problem, $inspection->getMessage());
    }

    /** The rule reads a listing, so it holds on a filesystem that ignores case as well. */
    public function testAListingWithTwoNamesThatDifferOnlyInCaseRefusesEach(): void
    {
        $names = ['Other.php', 'Twin.php', 'twin.php', 'TWIN.php'];

        self::assertSame('Twin.php, twin.php, and TWIN.php differ only in case, and PHP reads class names without case.', ScriptTaskInspector::caseTwinProblem($names, 'Twin.php'));
        self::assertSame('twin.php, Twin.php, and TWIN.php differ only in case, and PHP reads class names without case.', ScriptTaskInspector::caseTwinProblem($names, 'twin.php'));
        self::assertNull(ScriptTaskInspector::caseTwinProblem($names, 'Other.php'));
        self::assertNull(ScriptTaskInspector::caseTwinProblem(['Twin.php', 'Twins.php'], 'Twin.php'));
    }

    /** The same rule on a real folder, which only a filesystem that keeps case can hold. */
    public function testTwoNamesThatDifferOnlyInCaseAreRefused(): void
    {
        file_put_contents($this->directory . '/Twin.php', '<?php');
        file_put_contents($this->directory . '/twin.php', '<?php');
        if (count(scandir($this->directory) ?: []) < 4) {
            self::markTestSkipped('This filesystem ignores case, so the folder holds one file.');
        }

        $inspection = $this->inspector()->inspect($this->folder, 'Twin.php');

        self::assertTrue($inspection->isFailure());
        self::assertStringContainsString('differ only in case', $inspection->getMessage());
    }

    public function testAFileTheShapeRefusesIsNeverLoaded(): void
    {
        $this->place('RequiresAFile');

        $inspection = $this->inspector()->inspect($this->folder, 'RequiresAFile.php');

        self::assertTrue($inspection->isFailure());
        self::assertStringContainsString('holds a require', $inspection->getMessage());
        self::assertFalse(class_exists('Tabularr\ScriptTasks\RequiresAFile', false));
    }

    public function testAMissingFileIsAnswered(): void
    {
        self::assertStringContainsString('No file named Absent.php', $this->inspector()->inspect($this->folder, 'Absent.php')->getMessage());
    }
}
