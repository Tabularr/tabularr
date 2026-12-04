<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use PHPUnit\Framework\TestCase;

/**
 * A script file is required in two processes only: the task worker or `bin/run.php`, through
 * `ScriptTaskLoader` from the two batch adapters, and the probe child `bin/script-task-probe.php`,
 * through `ScriptTaskInspector`. Every other reach for either class, or for a require of a path
 * held in a variable, fails here.
 */
final class ScriptTaskLoaderFenceTest extends TestCase
{
    private const array TREES = ['src', 'bin', 'web'];

    /** Each file that names the loader, with why. */
    private const array LOADER_USERS = [
        'src/Kernel/Definitions/TasksDefinitions.php'  => 'binds it to the tasks folder',
        'src/Tasks/Cli/BatchTaskCliExecutor.php'       => 'builds a task for bin/run.php',
        'src/Tasks/Execution/BatchTaskAdapter.php'     => 'builds a task for the task worker',
        'src/Tasks/Execution/TaskRegistry.php'         => 'reads the switched-off sentence',
        'src/Tasks/Scripts/ScriptTaskInspector.php'    => 'requires the file in the probe child',
        'src/Tasks/Scripts/ScriptTaskLoader.php'       => 'is the loader',
        'src/Tasks/Scripts/ScriptTaskSwitch.php'       => 'reads the switched-off sentence',
    ];

    /** Each file that names the inspector, with why. */
    private const array INSPECTOR_USERS = [
        'bin/script-task-probe.php'                 => 'is the probe child',
        'src/Tasks/Scripts/ScriptTaskInspector.php' => 'is the inspector',
    ];

    /** Each file that requires a path held in a variable, with why. */
    private const array VARIABLE_REQUIRES = [
        'src/MediaProcessing/Subtitles/Cleaning/SubtitleRegexProfile.php' => 'reads a shipped profile',
        'src/Tasks/Scripts/ScriptTaskLoader.php'                         => 'requires a script',
        'src/Web/Templating/ViewRenderer.php'                            => 'renders a shipped template',
    ];

    private const array WATCHED = ['ScriptTaskLoader', 'ScriptTaskInspector'];

    /** @var array<string, array{names: list<string>, bareRequire: bool, variableRequire: bool}>|null */
    private static ?array $facts = null;

    public function testOnlyTheBatchAdaptersAndTheProbeReachTheLoader(): void
    {
        self::assertSame(array_keys(self::LOADER_USERS), self::filesWhere(static fn(array $facts): bool => in_array('ScriptTaskLoader', $facts['names'], true)));
    }

    public function testOnlyTheProbeChildReachesTheInspector(): void
    {
        self::assertSame(array_keys(self::INSPECTOR_USERS), self::filesWhere(static fn(array $facts): bool => in_array('ScriptTaskInspector', $facts['names'], true)));
    }

    public function testOnlyTheInspectorCallsTheBareRequire(): void
    {
        self::assertSame(['src/Tasks/Scripts/ScriptTaskInspector.php'], self::filesWhere(static fn(array $facts): bool => $facts['bareRequire']));
    }

    public function testNoOtherFileRequiresAPathHeldInAVariable(): void
    {
        self::assertSame(array_keys(self::VARIABLE_REQUIRES), self::filesWhere(static fn(array $facts): bool => $facts['variableRequire']));
    }

    /**
     * @param \Closure(array{names: list<string>, bareRequire: bool, variableRequire: bool}): bool $holds
     * @return list<string>
     */
    private static function filesWhere(\Closure $holds): array
    {
        return array_keys(array_filter(self::facts(), $holds));
    }

    /** @return array<string, array{names: list<string>, bareRequire: bool, variableRequire: bool}> */
    private static function facts(): array
    {
        if (self::$facts !== null) {
            return self::$facts;
        }
        $root = dirname(__DIR__, 4);
        $facts = [];
        foreach (self::TREES as $tree) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $tree, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source, $file->getPathname());
                $facts[substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1)] = self::factsOf($source);
            }
        }
        ksort($facts);
        self::assertGreaterThan(1000, count($facts), 'The walk read almost nothing, so it proves nothing.');

        return self::$facts = $facts;
    }

    /** @return array{names: list<string>, bareRequire: bool, variableRequire: bool} */
    private static function factsOf(string $source): array
    {
        $names = [];
        $variableRequire = false;
        $awaitingPath = false;
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->isIgnorable() || $token->text === '(') {
                continue;
            }
            if ($awaitingPath) {
                $variableRequire = $variableRequire || $token->is(T_VARIABLE);
                $awaitingPath = false;
            }
            if ($token->is([T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE])) {
                $awaitingPath = true;
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $short = substr(strrchr('\\' . $token->text, '\\') ?: '', 1);
                if (in_array($short, self::WATCHED, true) && !in_array($short, $names, true)) {
                    $names[] = $short;
                }
            }
        }

        return ['names' => $names, 'bareRequire' => str_contains($source, 'ScriptTaskLoader::requireFile('), 'variableRequire' => $variableRequire];
    }
}
