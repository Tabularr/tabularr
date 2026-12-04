<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Tasks\Scripts\ScriptTaskFileShape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The token check a script task file passes before anything loads it. */
final class ScriptTaskFileShapeTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../../Fixtures/script-tasks';
    private const string EXAMPLE = __DIR__ . '/../../../../examples/script-tasks/FindSampleFiles.php';

    /** The opening of a script that passes, up to its class body. */
    private const string HEAD = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Tabularr\\ScriptTasks;\n\n"
        . "use App\\Core\\Models\\Result;\nuse App\\MediaProcessing\\Pipeline\\Models\\TaskRunFile;\n"
        . "use App\\Tasks\\Batch\\Processors\\AbstractBatchProcessor;\nuse App\\Tasks\\Batch\\Results\\ItemResult;\n\n";

    private static function script(string $body, string $head = self::HEAD, string $class = 'Inline'): string
    {
        return $head . "final class {$class} extends AbstractBatchProcessor\n{\n"
            . "    public function processItem(TaskRunFile \$taskRunFile): Result\n    {\n{$body}\n    }\n}\n";
    }

    public function testTheExampleHasTheShapeOfAScriptTask(): void
    {
        $result = (new ScriptTaskFileShape())->check('FindSampleFiles.php', (string) file_get_contents(self::EXAMPLE));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Tabularr\ScriptTasks\FindSampleFiles', $result->getValue());
    }

    /**
     * Fixtures whose shape passes, because the probe refuses them later or accepts them.
     *
     * @return iterable<string, array{string}>
     */
    public static function fixturesWithTheShape(): iterable
    {
        foreach (['GoodTask', 'BadKey', 'SystemScope', 'UnknownCategory', 'DeclaresAPlan', 'DeclaresBuiltInPresets', 'NoTaskAttribute', 'MissingWritesFiles', 'BreaksTheOptionRules', 'FatalAtLoad', 'StagesOutput', 'WritesANote'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('fixturesWithTheShape')]
    public function testAFixtureTheShapeAcceptsAnswersItsClass(string $name): void
    {
        $result = (new ScriptTaskFileShape())->check($name . '.php', (string) file_get_contents(self::FIXTURES . '/' . $name . '.php'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return iterable<string, array{string, string}> */
    public static function fixturesTheShapeRefuses(): iterable
    {
        yield 'another namespace' => ['WrongNamespace', 'Line 5 declares a namespace other than Tabularr\ScriptTasks, or declares it in braces.'];
        yield 'a statement after the class' => ['TopLevelStatement', 'Line 37 holds a statement after the class, and a script holds one class and nothing else.'];
        yield 'a function' => ['DeclaresFunction', 'Line 16 declares a function, and a script holds one class and nothing else.'];
        yield 'a require' => ['RequiresAFile', 'Line 33 holds a require.'];
        yield 'an eval' => ['Evaluates', 'Line 33 holds an eval.'];
        yield 'text outside the tags' => ['PrintsText', 'Line 37 holds text outside the PHP tags, which prints when the file loads.'];
        yield 'an internal class' => ['NamesAnInternalClass', 'Line 33 names App\Core\Utils\RowCast, which is neither a PHP built-in nor in the public set of script tasks.'];
        yield 'a vendor class' => ['NamesAVendorClass', 'Line 33 names PhpParser\Node\Name, which is neither a PHP built-in nor in the public set of script tasks.'];
        yield 'a vendor function' => ['CallsAVendorFunction', 'Line 33 calls the function DI\autowire, which is not a PHP built-in.'];
        yield 'a class named apart from its file' => ['NamedWrongly', 'Line 23 declares the class SomethingElse, and a script declares the class its file is named after, NamedWrongly.'];
        yield 'another base class' => ['NotABatchTask', 'Line 23 declares a class that does not extend App\Tasks\Batch\Processors\AbstractBatchProcessor.'];
        yield 'a second class' => ['TwoClasses', 'Line 37 declares a second type, and a script holds one class and nothing else.'];
        yield 'invalid PHP' => ['NotValidPhp', 'NotValidPhp.php is not valid PHP: syntax error, unexpected token "(" on line 6.'];
        yield 'a schema provider' => ['ProvidesItsSchema', 'Line 23 names App\Tasks\Contracts\TaskOptionSchemaProvider, which is neither a PHP built-in nor in the public set of script tasks.'];
        yield 'a file opened in its attribute' => ['BuildsInItsAttribute', 'Line 20 builds an object with new in an attribute, and'];
    }

    #[DataProvider('fixturesTheShapeRefuses')]
    public function testAFixtureTheShapeRefusesNamesItsProblem(string $name, string $problem): void
    {
        $result = (new ScriptTaskFileShape())->check($name . '.php', (string) file_get_contents(self::FIXTURES . '/' . $name . '.php'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($problem, $result->getMessage());
    }

    /** @return iterable<string, array{string}> */
    public static function namesAScriptMayUse(): iterable
    {
        yield 'a built-in constant and function' => ["        return ItemResult::unchanged(strtoupper(PHP_EOL));"];
        yield 'a fully qualified built-in' => ["        return ItemResult::unchanged(\\strtoupper(\\PHP_EOL) . \\count([]));"];
        yield 'a built-in class, an instanceof and a catch' => [
            "        try {\n            \$when = new \\DateTimeImmutable();\n        } catch (\\Exception | \\Error \$error) {\n"
            . "            return ItemResult::unchanged(\$error->getMessage());\n        }\n"
            . "        return ItemResult::unchanged(\$when instanceof \\DateTimeInterface ? 'yes' : 'no');",
        ];
        yield 'named arguments and a ternary constant' => ["        return ItemResult::unchanged(report: \$taskRunFile->getBaseName(), logMessage: true ? PHP_OS_FAMILY : 'x');"];
        yield 'a key inside a string' => ["        \$parts = ['name' => 'x'];\n        return ItemResult::unchanged(\"Name {\$parts['name']} and \$parts[name]\");"];
        yield 'a heredoc' => ["        \$text = <<<TEXT\n        Checked \$taskRunFile\n        TEXT;\n        return ItemResult::unchanged(\$text);"];
        yield 'a closure and an anonymous class' => [
            "        \$upper = static fn(string \$value): string => strtoupper(\$value);\n"
            . "        \$box = new class () extends \\ArrayObject {};\n"
            . "        return ItemResult::unchanged(\$upper((string) count(\$box)));",
        ];
        yield 'a static call on the class itself' => ["        return ItemResult::unchanged(self::class . static::class . Inline::class);"];
    }

    #[DataProvider('namesAScriptMayUse')]
    public function testAScriptUsingOnlyAllowedNamesPasses(string $body): void
    {
        $result = (new ScriptTaskFileShape())->check('Inline.php', self::script($body));

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testImportsAreCheckedIncludingGroupedFunctionAndConstantImports(): void
    {
        $head = str_replace(
            "use App\\Tasks\\Batch\\Results\\ItemResult;\n",
            "use App\\Tasks\\Batch\\Results\\{ItemResult, FileReport as Report};\nuse function strtoupper;\nuse const PHP_EOL;\n",
            self::HEAD,
        );
        $passing = (new ScriptTaskFileShape())->check('Inline.php', self::script('        return ItemResult::unchanged(Report::summary(strtoupper(PHP_EOL)));', $head));
        self::assertTrue($passing->isSuccess(), $passing->getMessage());

        $failing = (new ScriptTaskFileShape())->check('Inline.php', self::script(
            '        return ItemResult::unchanged(cli_boot());',
            $head . "use function DI\\autowire;\nuse App\\Core\\Utils\\RowCast;\n",
        ));
        self::assertTrue($failing->isFailure());
        self::assertStringContainsString('imports the function DI\autowire, which is not a PHP built-in', $failing->getMessage());
        self::assertStringContainsString('names App\Core\Utils\RowCast, which is neither a PHP built-in nor in the public set', $failing->getMessage());
        self::assertStringContainsString('calls the function cli_boot, which is not a PHP built-in', $failing->getMessage());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function shapesTheCheckRefuses(): iterable
    {
        yield 'a file name that is not a class' => ['not-a-class.php', self::script('        return ItemResult::unchanged("x");'), 'is not named as a script task is'];
        yield 'another strictness' => ['Inline.php', str_replace('strict_types=1', 'ticks=1', self::script('        return ItemResult::unchanged("x");')), 'declares something other than strict_types=1'];
        yield 'a byte order mark' => ['Inline.php', "\xEF\xBB\xBF" . self::script('        return ItemResult::unchanged("x");'), 'holds text outside the PHP tags'];
        yield 'an abstract class' => ['Inline.php', str_replace('final class', 'abstract class', self::script('        return ItemResult::unchanged("x");')), 'declares an abstract class, which cannot run'];
        yield 'a function inside a method' => ['Inline.php', self::script("        function helper(): void {}\n        return ItemResult::unchanged('x');"), 'declares the function helper inside a method'];
        yield 'an unknown name' => ['Inline.php', self::script('        return ItemResult::unchanged(Missing::label());'), 'names Tabularr\ScriptTasks\Missing'];
        yield 'an echo tag' => ['Inline.php', self::script('        return ItemResult::unchanged("x");') . "?><?= 'x' ?>", 'holds an echo tag'];
        yield 'a second opening tag' => ['Inline.php', self::script("        ?><?php\n        return ItemResult::unchanged('x');"), 'opens PHP a second time'];
        yield 'an interface' => ['Inline.php', self::HEAD . "interface Inline\n{\n}\n", 'declares an interface, a trait, or an enum'];
    }

    #[DataProvider('shapesTheCheckRefuses')]
    public function testAShapeOutsideTheContractIsRefused(string $fileName, string $source, string $problem): void
    {
        $result = (new ScriptTaskFileShape())->check($fileName, $source);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($problem, $result->getMessage());
    }

    /** The class with a `#[Task]` whose arguments are $arguments, after its label. */
    private static function attributed(string $arguments): string
    {
        $head = self::HEAD . "use App\\Tasks\\Contracts\\Task;\nuse App\\Core\\Utils\\ByteFormatter;\n\n"
            . "#[Task(key: '9e0c41aa', label: 'Fixture Task', writesFiles: false, category: 'find', {$arguments})]\n";

        return self::script('        return ItemResult::unchanged("x");', $head);
    }

    /** @return iterable<string, array{string}> */
    public static function attributeArgumentsThatRunNothing(): iterable
    {
        yield 'literals and an array' => ["description: 'Finds.', defaults: ['limit' => 3, 'names' => ['a', 'b']]"];
        yield 'a built-in constant and arithmetic' => ['description: PHP_EOL, defaults: [\'limit\' => (2 + 3) * 1024]'];
        yield 'a class constant and an enum case' => ['defaults: [\'unit\' => ByteFormatter::class, \'level\' => \\App\\Core\\Models\\LogLevel::Info->value]'];
    }

    #[DataProvider('attributeArgumentsThatRunNothing')]
    public function testAnAttributeOfConstantExpressionsPasses(string $arguments): void
    {
        $result = (new ScriptTaskFileShape())->check('Inline.php', self::attributed($arguments));

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return iterable<string, array{string, string}> */
    public static function attributeArgumentsThatRunCode(): iterable
    {
        yield 'new, as a file that truncates' => ["description: new \\SplFileObject('x.txt', 'w')", 'Line 15 builds an object with new in an attribute, and an attribute of the class holds only literals, constants, and class constants, so that reading it runs no code.'];
        yield 'a static closure' => ["defaults: ['x' => static function (): int { return 1; }]", 'declares a closure in an attribute'];
        yield 'an arrow function' => ["defaults: ['x' => static fn(): int => 1]", 'declares a closure in an attribute'];
        yield 'a first-class callable' => ["defaults: ['x' => strlen(...)]", 'calls strlen in an attribute'];
        yield 'a static method' => ["defaults: ['x' => ByteFormatter::format(...)]", 'calls format in an attribute'];
    }

    #[DataProvider('attributeArgumentsThatRunCode')]
    public function testCodeInAnAttributeIsRefusedWithItsOwnSentence(string $arguments, string $problem): void
    {
        $result = (new ScriptTaskFileShape())->check('Inline.php', self::attributed($arguments));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($problem, $result->getMessage());
        self::assertSame(1, substr_count($result->getMessage(), 'in an attribute'));
    }
}
