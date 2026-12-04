<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Site\Content\AffectedDocs;
use Site\Content\Covers;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Runs `tools/docs-affected.php` over a disposable repository, and checks the matching it rests on.
 */
final class DocsAffectedTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TOOL = __DIR__ . '/../../../tools/docs-affected.php';

    private string $repo;

    protected function setUp(): void
    {
        $this->repo = $this->createTemporaryDirectory('docs-affected');
        $this->git(['init', '-b', 'master']);
        $this->git(['config', 'user.name', 'Docs Test']);
        $this->git(['config', 'user.email', 'docs@example.invalid']);
        $this->write([
            'src/Thing.php'                      => "<?php\n",
            'src/Other/Deep/Part.php'            => "<?php\n",
            'site/content/guides/g/_group.md'    => "---\ntitle: G\norder: 1\n---\n",
            'site/content/guides/g/a.md'         => "---\ntitle: A\ncovers: [src/Thing.php, setting:x]\n---\n\nRun {task:abcdef12} and `{task:0000000a}`.\n",
            'site/content/guides/g/b.md'         => "---\ntitle: B\ncovers: src/Other\n---\n\nB.\n",
            'site/content/manual/t/c.md'         => "---\ntitle: C\ncovers: [task:0000000a]\n---\n\nC.\n",
            'src/Tasks/Other.php'                => "<?php\n",
            'site/data/tasks.json'               => self::tasks(30),
            'docs/TOPIC.md'                      => "---\ncovers:\n  - route:/api/v1/jobs\n---\n# Topic\n",
            'docs/PLAIN.md'                      => "# Plain\n\nNames src/Thing.php in its text.\n",
            'site/README.md'                     => "---\ncovers:\n  - src/Other\n---\n# Site\n",
            'site/data/app-names.json'           => self::names('Do It'),
            'api/openapi.json'                   => '{"paths": {"/api/v1/jobs": {"get": {"summary": "Jobs"}}, "/api/v1/x": {}}}',
        ]);
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'base']);
        $this->git(['checkout', '-b', 'feature']);
    }

    /**
     * Git writes its objects read-only, which Windows refuses to delete.
     */
    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->repo, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                chmod($item->getPathname(), 0o666);
            }
        }
    }

    public function testAnUntouchedCoverageListsNothing(): void
    {
        $this->write(['src/Unrelated.php' => "<?php\n"]);
        $this->commit();

        self::assertSame([], $this->affected()['affected']);
    }

    public function testAChangedPathAChangedNameAndAChangedRouteEachListTheirDocument(): void
    {
        $this->write([
            'src/Thing.php'               => "<?php\n// changed\n",
            'src/Other/Deep/Part.php'     => "<?php\n// changed\n",
            'site/content/guides/g/b.md'  => "---\ntitle: B\ncovers: src/Other\n---\n\nB, reread.\n",
            'site/data/app-names.json'    => self::names('Do It Now'),
            'api/openapi.json'            => '{"paths": {"/api/v1/jobs": {"get": {"summary": "All jobs"}}, "/api/v1/x": {}}}',
        ]);
        $this->commit();
        $this->git(['checkout', 'master']);

        self::assertSame([
            ['doc' => 'docs/TOPIC.md', 'edited' => false, 'because' => ['route:/api/v1/jobs']],
            ['doc' => 'site/README.md', 'edited' => false, 'because' => ['src/Other']],
            ['doc' => 'site/content/guides/g/a.md', 'edited' => false, 'because' => ['src/Thing.php', 'task:abcdef12']],
            ['doc' => 'site/content/guides/g/b.md', 'edited' => true, 'because' => ['src/Other']],
        ], $this->affected('feature')['affected']);
    }

    public function testAChangedTaskInTheCatalogListsThePagesCoveringIt(): void
    {
        $this->write(['site/data/tasks.json' => self::tasks(45)]);
        $this->commit();

        self::assertSame(
            [['doc' => 'site/content/manual/t/c.md', 'edited' => false, 'because' => ['task:0000000a']]],
            $this->affected()['affected'],
        );
    }

    public function testAChangedTaskClassListsThePagesCoveringItsTask(): void
    {
        $this->write(['src/Tasks/Other.php' => "<?php\n// changed\n"]);
        $this->commit();

        self::assertSame(
            [['doc' => 'site/content/manual/t/c.md', 'edited' => false, 'because' => ['task:0000000a']]],
            $this->affected()['affected'],
        );
    }

    public function testACatalogTheBaseLacksListsNoTask(): void
    {
        $this->git(['rm', '-q', 'site/data/tasks.json']);
        $this->git(['commit', '-m', 'drop the catalog']);
        $this->git(['checkout', '-b', 'readd']);
        $this->write(['site/data/tasks.json' => self::tasks(45)]);
        $this->commit();

        self::assertSame([], $this->affected('readd', 'feature')['affected']);
    }

    public function testTheTextOutputNamesEachDocumentAndWhy(): void
    {
        $this->write(['src/Thing.php' => "<?php\n// changed\n"]);
        $this->commit();

        $output = $this->runTool(['master']);

        self::assertStringContainsString("  site/content/guides/g/a.md\n      src/Thing.php\n", str_replace("\r", '', $output));
    }

    public function testAPathCoversItsFileAndEverythingUnderItsFolder(): void
    {
        self::assertTrue(Covers::matches('src/Other', ['src/Other/Deep/Part.php'], []));
        self::assertTrue(Covers::matches('src/Other/', ['src/Other/Deep/Part.php'], []));
        self::assertTrue(Covers::matches('src/Thing.php', ['src/Thing.php'], []));
        self::assertFalse(Covers::matches('src/Other', ['src/OtherThing.php'], []));
        self::assertFalse(Covers::matches('setting:x', ['setting:x'], []));
        self::assertTrue(Covers::matches('setting:x', [], ['setting:x']));
    }

    public function testAReferenceInTheTextCoversItsIdAndOneInCodeDoesNot(): void
    {
        self::assertSame(
            ['src/A.php', 'setting:x', 'page:Settings.General'],
            AffectedDocs::coversOf("---\ncovers: [src/A.php, setting:x]\n---\n\nOn {page:Settings.General} set {setting:x}.\n"),
        );
        self::assertSame([], AffectedDocs::coversOf("# No header\n"));
        self::assertSame(
            ['task:abcdef12'],
            AffectedDocs::coversOf("# Syntax\n\nWrite `{setting:x}` or ``{page:P}``.\n\n```text\n{task:0000000a}\n```\n\nThen {task:abcdef12}.\n"),
        );
        self::assertSame(['route:/b'], AffectedDocs::changedRoutes('{"paths": {"/a": {}, "/b": {}}}', '{"paths": {"/a": {}}}'));
    }

    /**
     * @return array{base: string, head: string, affected: list<array{doc: string, edited: bool, because: list<string>}>}
     */
    private function affected(string $head = 'HEAD', string $base = 'master'): array
    {
        /** @var array{base: string, head: string, affected: list<array{doc: string, edited: bool, because: list<string>}>} $answer */
        $answer = json_decode($this->runTool([$base, $head, '--json']), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }

    /**
     * @param list<string> $arguments
     */
    private function runTool(array $arguments): string
    {
        $process = proc_open(
            [PHP_BINARY, self::TOOL, ...$arguments, '--repo=' . $this->repo],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repo,
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $err);

        return $out;
    }

    /**
     * A catalog whose one task, `0000000a`, has an option with this default.
     */
    private static function tasks(int $padding): string
    {
        return json_encode([
            'run_options' => [],
            'skips'       => [],
            'tasks'       => ['0000000a' => [
                'label'      => 'Other',
                'class_file' => 'src/Tasks/Other.php',
                'options'    => [['key' => 'intro_padding_seconds', 'default' => $padding]],
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    private static function names(string $task): string
    {
        return json_encode([
            'settings' => ['x' => ['label' => 'X', 'page' => 'Settings.General', 'description' => '']],
            'tasks'    => ['abcdef12' => ['label' => $task, 'description' => ''], '0000000a' => ['label' => 'Other', 'description' => '']],
            'pages'    => ['Settings.General' => ['label' => 'Settings → General']],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $files
     */
    private function write(array $files): void
    {
        foreach ($files as $path => $contents) {
            $file = $this->repo . '/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0o777, true);
            }
            file_put_contents($file, $contents);
        }
    }

    private function commit(): void
    {
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'change']);
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments): void
    {
        $process = proc_open(['git', '-C', $this->repo, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), 'git ' . implode(' ', $arguments) . ': ' . $err);
    }
}
