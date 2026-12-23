<?php

declare(strict_types=1);

namespace Tests\Support\Ci;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Assert;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Divides the PHP test files into the parts that GitHub runs side by side.
 *
 * GitHub's runner has four processors, and the whole suite takes one of them longer than its job may
 * last, so `.github/workflows/checks.yml` runs one part in each of several jobs. A part gets whole
 * files, because ParaTest hands a worker a file at a time. The files are given out from the slowest
 * to the fastest, each to the part with the least to do so far, by the seconds each file took in the
 * container, which `.github/ci/php-test-seconds.json` keeps. A file that is not in it, such as a new
 * test, counts as a fast one, so every file always has a part and only the balance grows stale.
 */
final readonly class PhpTestParts
{
    /** The seconds each slow test file took, written by {@see secondsFromJunit()}. */
    public const string SECONDS_FILE = '.github/ci/php-test-seconds.json';

    /** A file faster than this is left out of the seconds file, because it moves no balance. */
    private const float SLOW_SECONDS = 1.0;

    /** What a file counts as that the seconds file does not name. */
    private const float FAST_SECONDS = 0.1;

    public function __construct(private string $root) {}

    /**
     * Every test file phpunit.xml.dist runs, relative to the root with forward slashes, in order.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $files = [];
        foreach ($this->elements($this->configuration(), '//testsuites/testsuite/*') as $entry) {
            // Another kind of entry would be a test this list leaves out, so it stops here.
            if ($entry->nodeName !== 'directory' || $entry->attributes->length > 0) {
                Assert::fail('phpunit.xml.dist names its tests in a way the parts do not read: ' . $entry->nodeName . '.');
            }
            $folder = trim($entry->textContent);
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/' . $folder, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
                    $files[] = strtr(substr($file->getPathname(), strlen($this->root) + 1), '\\', '/');
                }
            }
        }
        sort($files);

        return $files;
    }

    /**
     * The files of one part, slowest first, so no long file is left to run alone at the end.
     *
     * @param int $part counted from 1
     * @return list<string>
     */
    public function part(int $part, int $parts): array
    {
        if ($part < 1 || $part > $parts) {
            Assert::fail("There is no part $part of $parts.");
        }
        $seconds = $this->seconds();
        $files = $this->files();
        // A stable order for files of the same time, so every job divides them in the same way.
        usort($files, static fn(string $a, string $b): int => [$seconds[$b] ?? self::FAST_SECONDS, $a] <=> [$seconds[$a] ?? self::FAST_SECONDS, $b]);
        $loads = array_fill(1, $parts, 0.0);
        $given = array_fill(1, $parts, []);
        foreach ($files as $file) {
            $least = (int) array_search(min($loads), $loads, true);
            $loads[$least] += $seconds[$file] ?? self::FAST_SECONDS;
            $given[$least][] = $file;
        }

        return $given[$part];
    }

    /**
     * phpunit.xml.dist with these files in place of its suites, and with each failure written as it
     * happens. Its paths are absolute, so the file can stand outside the checkout.
     *
     * @param list<string> $files
     */
    public function configurationFor(array $files): string
    {
        $configuration = $this->configuration();
        $phpunit = $configuration->documentElement ?? Assert::fail('phpunit.xml.dist is empty.');
        foreach (['bootstrap', 'cacheDirectory'] as $attribute) {
            $phpunit->setAttribute($attribute, $this->root . '/' . $phpunit->getAttribute($attribute));
        }
        foreach ($this->elements($configuration, '//source//directory') as $directory) {
            $directory->textContent = $this->root . '/' . trim($directory->textContent);
        }
        foreach ($this->elements($configuration, '//testsuites/testsuite') as $suite) {
            $suite->remove();
        }
        $suite = $configuration->createElement('testsuite');
        $suite->setAttribute('name', 'part');
        foreach ($files as $file) {
            $entry = $configuration->createElement('file');
            $entry->textContent = $this->root . '/' . $file;
            $suite->append($entry);
        }
        $this->elements($configuration, '//testsuites')[0]->append($suite);
        $extension = $configuration->createElement('bootstrap');
        $extension->setAttribute('class', FailuresAsTheyHappenExtension::class);
        $this->elements($configuration, '//extensions')[0]->append($extension);

        return (string) $configuration->saveXML();
    }

    /** What the seconds file says one part takes, over this many processors. */
    public function expectedSeconds(int $part, int $parts, int $processes): float
    {
        $seconds = $this->seconds();
        $files = $this->part($part, $parts);
        $of = static fn(string $file): float => $seconds[$file] ?? self::FAST_SECONDS;

        return $files === [] ? 0.0 : max($of($files[0]), array_sum(array_map($of, $files)) / $processes);
    }

    /**
     * The text of the seconds file, from a JUnit log of the whole suite run in the container.
     */
    public function secondsFromJunit(string $junit): string
    {
        $log = new DOMDocument();
        if (!$log->loadXML($junit, LIBXML_PARSEHUGE)) {
            Assert::fail('The JUnit log cannot be read.');
        }
        $known = array_fill_keys($this->files(), true);
        $seconds = [];
        foreach ($this->elements($log, '//testcase') as $case) {
            // The path ends as it does in this checkout, wherever the run's own checkout was.
            $file = strtr($case->getAttribute('file'), '\\', '/');
            $file = substr($file, (int) strpos($file, 'tests/'));
            if (isset($known[$file])) {
                $seconds[$file] = ($seconds[$file] ?? 0.0) + (float) $case->getAttribute('time');
            }
        }
        $slow = array_map(static fn(float $took): float => round($took, 1), array_filter($seconds, static fn(float $took): bool => $took >= self::SLOW_SECONDS));
        ksort($slow);

        return json_encode($slow, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** @return array<string, float> */
    private function seconds(): array
    {
        $kept = json_decode((string) file_get_contents($this->root . '/' . self::SECONDS_FILE), true, flags: JSON_THROW_ON_ERROR);
        $seconds = [];
        foreach (is_array($kept) ? $kept : [] as $file => $took) {
            if (is_string($file) && (is_int($took) || is_float($took))) {
                $seconds[$file] = (float) $took;
            }
        }

        return $seconds;
    }

    private function configuration(): DOMDocument
    {
        $configuration = new DOMDocument();
        if (!$configuration->load($this->root . '/phpunit.xml.dist')) {
            Assert::fail('phpunit.xml.dist cannot be read.');
        }

        return $configuration;
    }

    /** @return list<DOMElement> */
    private function elements(DOMDocument $document, string $path): array
    {
        $found = (new DOMXPath($document))->query($path);

        return $found === false ? [] : array_values(array_filter(iterator_to_array($found), static fn(mixed $node): bool => $node instanceof DOMElement));
    }
}
