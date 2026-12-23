<?php

declare(strict_types=1);

/**
 * PHP source follows PER Coding Style 3.0 with sorted imports and no unused imports.
 * Only the non-risky set runs, so a fix changes layout and never behavior.
 * View templates under src/Web/Views get a reduced set, because the fixer indents their PHP without seeing the HTML around it.
 * The reduced set drops every rule that indents a statement, moves a brace, splits a line or joins two.
 * The template set also imports every fully qualified class name, so a template names a class by a `use` line and its short name, and none of its import rules indents.
 * A run on explicit paths gets the reduced set when every path is a template, which is how PhpStorm's Reformat Code calls this file.
 * A run whose paths mix templates with other files stops, because neither set fits both.
 * Parallel workers receive no paths, so the chosen scope reaches them through CODE_STYLE_SCOPE.
 * Fixture directories are excluded because tests assert on their exact bytes and line numbers.
 * The walk enters only the listed top-level directories, and a nested directory is never pruned by name.
 * Path patterns match from the repository root with forward slashes on every platform.
 */

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\RuleSet\RuleSet;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;
use Symfony\Component\Finder\SplFileInfo;

$views = __DIR__ . '/src/Web/Views';

$scope = (static function (array $argv, string $views): string {
    $valueOptions = [
        '--allow-risky', '--allow-unsupported-php-version', '--cache-file', '--config', '--format',
        '--path-mode', '--rules', '--show-progress', '--using-cache',
    ];
    $key = static function (string $path): string {
        $path = rtrim(str_replace('\\', '/', $path), '/') . '/';

        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    };

    $paths = [];
    $command = null;
    for ($i = 1, $count = count($argv); $i < $count; $i++) {
        $argument = (string) $argv[$i];
        if (in_array($argument, $valueOptions, true)) {
            $i++;
        } elseif (str_starts_with($argument, '-')) {
            continue;
        } elseif ($command === null) {
            $command = $argument;
        } elseif (($real = realpath($argument)) !== false) {
            $paths[] = $key($real);
        }
    }
    if ($paths === []) {
        return getenv('CODE_STYLE_SCOPE') === 'views' ? 'views' : 'source';
    }

    $viewsKey = $key($views);
    $templates = array_filter($paths, static fn(string $path): bool => str_starts_with($path, $viewsKey));
    $holdsTemplates = array_filter($paths, static fn(string $path): bool => str_starts_with($viewsKey, $path));
    if (count($templates) === count($paths)) {
        return 'views';
    }
    if ($templates === [] && $holdsTemplates === []) {
        return 'source';
    }

    throw new RuntimeException(
        'These paths mix view templates with other PHP, and each takes its own rule set. '
        . 'Name src/Web/Views and the rest in two separate runs.',
    );
})($_SERVER['argv'] ?? [], $views);

putenv('CODE_STYLE_SCOPE=' . $scope);

// PHP CS Fixer holds the whole list of files in memory before it checks the first one, which on Linux
// alone passes PHP's default limit of 128 MB. Every run and every parallel worker loads this file
// first, so `composer cs`, `composer cs:fix`, and an editor's run get the memory on every system. A
// limit that is higher already, or none, stays.
$limit = ini_parse_quantity((string) ini_get('memory_limit'));
if ($limit > 0 && $limit < ini_parse_quantity('2G')) {
    ini_set('memory_limit', '2G');
}

if ($scope === 'views') {
    $finder = Finder::create()->in($views)->name('*.php');
    $per = new RuleSet(['@PER-CS3x0' => true]);
    $rules = [
        '@PER-CS3x0' => true,
        'fully_qualified_strict_types' => ['import_symbols' => true, 'phpdoc_tags' => []],
        'ordered_imports' => true,
        'no_unused_imports' => true,
        'statement_indentation' => false,
        'array_indentation' => false,
        'blank_line_after_opening_tag' => false,
        'no_multiple_statements_per_line' => false,
        'braces_position' => false,
        'control_structure_braces' => false,
        // The multiline check re-indents arguments from the line above, which may be markup.
        'method_argument_space' => ['on_multiline' => 'ignore'] + ($per->getRuleConfiguration('method_argument_space') ?? []),
        // A single space before else and elseif joins an alternative-syntax branch onto the line above it.
        'single_space_around_construct' => ['constructs_preceded_by_a_single_space' => ['as', 'use_lambda']]
            + ($per->getRuleConfiguration('single_space_around_construct') ?? []),
    ];
} else {
    $finder = Finder::create()
        ->in(__DIR__)
        ->filter(
            static fn(SplFileInfo $file): bool => $file->getRelativePath() !== ''
                || preg_match('#^(src|bin|deploy|examples|tests|tools|web|site|presets|feedback)$#', $file->getFilename()) === 1,
            prune: true,
        )
        ->name('*.php')
        ->notPath([
            '#^src/Web/Views/#',
            // The website's templates mix PHP with HTML the fixer cannot see.
            '#^site/templates/#',
            '#^presets/templates/#',
            '#^presets/build/#',
            '#^feedback/templates/#',
            '#^feedback/build/#',
            '#^site/vendor/#',
            '#(^|/)[Ff]ixtures/#',
            '#^tests/PHPStan/data/#',
            '#^tests/Unit/.*/data/#',
            // tools/lint/ installs third-party packages, one of which ships a PHP file.
            '#(^|/)node_modules/#',
        ]);
    $rules = [
        '@PER-CS3x0' => true,
        'ordered_imports' => true,
        'no_unused_imports' => true,
    ];
}

// PHP CS Fixer refuses to run on a PHP newer than the newest syntax it knows, which is PHP 8.5,
// and the Windows and macOS runtimes carry PHP 8.6. The code it reads is held to PHP 8.5 by
// composer.json, so its tokens are the same on both versions, and the check runs on either.
return (new Config())
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules($rules)
    ->setFinder($finder)
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setCacheFile(__DIR__ . '/var/cache/php-cs-fixer' . ($scope === 'views' ? '-views' : '') . '.cache');
