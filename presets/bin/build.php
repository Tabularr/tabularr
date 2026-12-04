<?php

declare(strict_types=1);

/**
 * Builds the preset website's tree, which serves on its own from its `public/` folder.
 *
 * Usage:
 *   php presets/bin/build.php --out=DIR [--preview] [--web-root=public_html]
 *
 * Every preview is drawn here, by the app's own classes, over the invented library. A release is
 * cut from a clean `master`, and the app of the release's tag draws it, so a preset that landed since
 * waits for the next release. `--preview` builds a tree anyway: the checkout draws it, every page
 * says so, and `data/release.json` holds why it is no release. A tree that fails its checks carries
 * no such file.
 */

use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PresetSite\Catalog\Catalog;
use PresetSite\Drawer\DrawerFactory;
use PresetSite\Preview\CatalogBuilder;
use PresetSite\Preview\CatalogBuilderFactory;
use PresetSite\Preview\PreviewAssets;
use PresetSite\Preview\RuleWords;
use PresetSite\Preview\StrictLogger;
use PresetSite\Release\DrawerTree;
use PresetSite\Release\PresetTree;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\Release\ReleaseState;
use Site\Release\ReleaseTree;
use Site\Releases\Releases;
use Site\SiteApp;

$repository = dirname(__DIR__, 2);
require $repository . '/vendor/autoload.php';

/**
 * Prints a line to standard error and stops with exit code 1.
 */
function refuse(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/**
 * Runs a command with its errors on this script's own, and returns its exit code and its output.
 *
 * @param list<string> $command
 * @return array{code: int, output: string}
 */
function run_for_output(array $command, bool $quiet = false): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => $quiet ? ['file', 'php://temp', 'w'] : STDERR], $pipes);
    if (!is_resource($process)) {
        refuse($command[0] . ' could not be started.');
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return ['code' => proc_close($process), 'output' => $output];
}

/**
 * Git's output lines, or null when it fails.
 *
 * @param list<string> $arguments
 * @return list<string>|null
 */
function git_lines(string $repository, array $arguments): ?array
{
    $result = run_for_output(['git', '-C', $repository, ...$arguments], true);

    return $result['code'] === 0 ? array_values(array_filter(explode("\n", str_replace("\r", '', $result['output'])), static fn(string $line): bool => $line !== '')) : null;
}

/**
 * The app of a release's tag, in a folder of its own that is removed when the build ends. Its
 * classes are loaded before the checkout's.
 */
function released_app(string $repository, string $tag): string
{
    $folder = sys_get_temp_dir() . '/tabularr-presets-' . bin2hex(random_bytes(6));
    if (!mkdir($folder)) {
        refuse("Could not create {$folder}.");
    }
    register_shutdown_function(static function () use ($folder): void {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($folder);
    });
    $archive = $folder . '/app.zip';
    if (git_lines($repository, ['archive', '--format=zip', '-o', $archive, $tag, 'src', 'web/assets']) === null) {
        refuse("git could not read Tabularr's files at {$tag}.");
    }
    (new PharData($archive))->extractTo($folder);
    PharData::unlinkArchive($archive);
    spl_autoload_register(static function (string $class) use ($folder): void {
        $file = str_starts_with($class, 'App\\') ? $folder . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php' : '';
        if ($file !== '' && is_file($file)) {
            require $file;
        }
    }, true, true);

    return $folder;
}

/**
 * Writes a file of the tree with the folders it needs.
 */
function put(string $file, string $bytes): void
{
    if ((!is_dir(dirname($file)) && !mkdir(dirname($file), 0o755, true)) || file_put_contents($file, $bytes) !== strlen($bytes)) {
        refuse("Could not write {$file}.");
    }
}

$options = getopt('', ['out:', 'preview', 'web-root:']);
$out     = is_string($options['out'] ?? null) ? rtrim($options['out'], '/\\') : '';
$webRoot = is_string($options['web-root'] ?? null) ? $options['web-root'] : 'public';
if ($out === '' || preg_match('/^[a-z_]+$/D', $webRoot) !== 1) {
    refuse('Usage: php presets/bin/build.php --out=DIR [--preview] [--web-root=public_html]');
}
if (file_exists($out) && (!is_dir($out) || (scandir($out) ?: []) !== ['.', '..'])) {
    refuse("{$out} already holds files. Name a new or empty folder.");
}

$siteRoot = $repository . '/site';
$releases = Releases::load($siteRoot . '/content');
if (is_array($releases)) {
    refuse("The releases file has problems:\n  " . implode("\n  ", $releases));
}
$version = $releases->version;

// The checkout: a release is cut from a clean master, and drawn by the app people installed.
$preview = isset($options['preview']);
$head    = git_lines($repository, ['rev-parse', 'HEAD', '--abbrev-ref', 'HEAD']);
$status  = git_lines($repository, ['status', '--porcelain']);
if ($head === null || $status === null) {
    refuse('git could not read the checkout.');
}
$state   = new ReleaseState($head[0] ?? '', $head[1] ?? '', $status, []);
$reasons = $state->reasons();
$changed = git_lines($repository, ['diff', '--name-only', 'v' . $version, 'HEAD', '--', 'src', 'web/assets']);
if ($changed === null) {
    $reasons[] = "There is no tag v{$version}, so nothing says which release of Tabularr draws the previews.";
} elseif ($preview && $changed !== []) {
    $reasons[] = sprintf('The checkout draws the previews, and its copy of Tabularr differs from v%s in %d files, the first %s.', $version, count($changed), $changed[0]);
}
if ($reasons !== [] && !$preview) {
    refuse("This checkout cannot be released:\n  " . implode("\n  ", $reasons) . "\nPass --preview to build a tree that records these reasons.");
}

// The shell and the site's own files.
fwrite(STDERR, "Copying the site into {$out}\n");
foreach ((new PresetTree($repository))->files() as $path => $source) {
    $bytes = is_file($source) ? file_get_contents($source) : false;
    put($out . '/' . $path, $bytes === false ? refuse("{$source} is missing.") : $bytes);
}

// The drawings, by the app's own classes. A warning of theirs stops the build.
$app   = $preview ? $repository : released_app($repository, 'v' . $version);
$drawn = $reasons === [] ? $version : $version . ' preview';
fwrite(STDERR, "Drawing the previews with Tabularr {$drawn}\n");
ConnectionTypes::install(ConnectionsDefinitions::MODULES);
$assets   = new PreviewAssets($app, $repository . '/presets');
$siteData = SiteData::load($siteRoot);
// The invented library's dates count back from the time of the commit and not the clock's, so two
// builds of one commit give the same bytes and no drawing shows the minute it was built in.
$builtAt = (int) (git_lines($repository, ['log', '-1', '--format=%ct', 'HEAD'])[0] ?? 0);
if ($builtAt <= 0) {
    refuse('git did not name the time of the commit.');
}
// The drawings hold the mark of the previews' folder until the folder is named after the stylesheet, which
// keeps only what they use.
$built    = CatalogBuilderFactory::create($repository . '/presets', $app, new StrictLogger(), $builtAt)->build($drawn, Catalog::ASSETS_MARK, $siteData->menu()->openSections());

// What draws a submitted preset on the host: the same library, and of the app's files those a drawing loads.
$drawer     = $out . '/' . DrawerFactory::FOLDER;
$drawerTree = new DrawerTree($repository, $app);
put($drawer . '/' . DrawerFactory::ICONS, json_encode($drawerTree->icons(), JSON_THROW_ON_ERROR));
put($drawer . '/' . RuleWords::SOURCE, (string) file_get_contents($app . '/' . RuleWords::SOURCE));
CatalogBuilderFactory::write($drawer . '/' . DrawerFactory::LIBRARY, $repository . '/presets', new StrictLogger(), $builtAt);
$recorded = run_for_output([PHP_BINARY, __DIR__ . '/record-drawing.php', $app, $drawer]);
$record   = $recorded['code'] === 0 ? json_decode($recorded['output'], true) : null;
if (!is_array($record)) {
    refuse("The drawings could not be recorded:\n" . $recorded['output']);
}
/** @var array{files: list<string>, drawn: int, names: array{classes: list<string>, attributes: list<string>, ids: list<string>, properties: list<string>}} $record */
$closure = $record['files'];
$madeUp  = $record['drawn'];
foreach ($drawerTree->files($closure) as $path => $source) {
    put($out . '/' . $path, (string) file_get_contents($source));
}

// The previews' stylesheet holds what the templates' drawings and the made up presets use, and every icon and
// color a submitted preset can name. Its folder is named after its files, so a browser keeps them for a year.
$used = PreviewAssets::rulesFor($built['drawings'], $drawerTree->icons());
$used->addNames($record['names']);
$loaded = $assets->files($used);
$folder = '/preview-assets/' . substr(hash('sha256', serialize($loaded)), 0, 10);
$built  = CatalogBuilder::placed($built, $folder);
foreach ($loaded + $assets->flags() as $path => $bytes) {
    put($out . '/public' . $folder . '/' . $path, $bytes);
}
foreach ($built['drawings'] as $path => $html) {
    put($out . '/' . Catalog::PREVIEW_DIR . '/' . $path, $html);
}
put($out . '/' . Catalog::DATA_FILE, "<?php\n\nreturn " . var_export($built['data'], true) . ";\n");

// The tree as built: every page renders with its own classes and no extension of PHP's, every link lands on one of the two
// hosts, every file a page loads is in the web root, and no file names the repository.
$rendered = run_for_output([PHP_BINARY, '-n', __DIR__ . '/check-tree.php', $out]);
$found    = $rendered['code'] === 0 ? json_decode($rendered['output'], true) : null;
if (!is_array($found)) {
    refuse("The tree at {$out} could not be rendered:\n" . $rendered['output']);
}
/** @var array{pages: int, files: list<string>, main: list<string>, problems: list<string>} $found */
$redrawn = run_for_output([PHP_BINARY, __DIR__ . '/check-drawer.php', $out]);
$again   = $redrawn['code'] === 0 ? json_decode($redrawn['output'], true) : null;
if (!is_array($again)) {
    refuse("The tree at {$out} could not draw:\n" . $redrawn['output']);
}
/** @var array{drawings: int, problems: list<string>} $again */
$broken  = [...$found['problems'], ...$again['problems']];
$main    = new SiteApp($siteRoot, $siteData);
foreach ($found['main'] as $path) {
    $target = strtok($path, '?#');
    for ($hops = 0; $hops < 4; $hops++) {
        $answer = $main->handle(new Request('GET', $target === false ? '/' : $target));
        if (!isset($answer->headers['Location'])) {
            break;
        }
        $target = $answer->headers['Location'];
        // A whole address leads to another website, such as /feedback to the feedback website,
        // which this check cannot reach, so the link counts as landed.
        if (str_starts_with($target, 'https://')) {
            continue 2;
        }
    }
    if ($answer->status !== 200) {
        $broken[] = "A page links to {$path}, which tabularr.com answers with {$answer->status}.";
    }
}
$tree = new ReleaseTree($out);
foreach ($tree->missingFromWebRoot([...$found['files'], ...$tree->stylesheetFiles()]) as $path) {
    $broken[] = "A page loads {$path}, which the tree's public folder does not hold.";
}
foreach ([...$tree->filesNaming($repository), ...($preview ? [] : $tree->filesNaming($app))] as $path) {
    $broken[] = "{$path} names the repository's folder.";
}
if ($broken !== []) {
    refuse("The tree at {$out} failed its checks and carries no stamp:\n  " . implode("\n  ", $broken));
}

$stamp = ['version' => $version, 'preview' => $reasons !== [], 'reasons' => $reasons] + $state->stamp(gmdate('Y-m-d\TH:i:s\Z'));
put($out . '/' . ReleaseState::STAMP_FILE, json_encode($stamp, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
if ($webRoot !== 'public' && !rename($out . '/public', $out . '/' . $webRoot)) {
    refuse("The web root could not be named {$webRoot}.");
}

printf(
    "%s tree of %s built at %s: %d presets, %d files, %s bytes, %d pages rendered, %d links to tabularr.com followed.\n",
    $reasons !== [] ? 'A preview' : 'A release',
    substr($state->commit, 0, 9),
    $out,
    count($built['data']['presets']),
    count($tree->files()),
    number_format($tree->bytes()),
    $found['pages'],
    count($found['main']),
);
printf("%d of Tabularr's files draw on the host. They drew %d made up presets, and the templates' %d drawings again as the build did.\n", count($closure), $madeUp, $again['drawings']);
foreach ($reasons as $reason) {
    printf("  Not a release: %s\n", $reason);
}
