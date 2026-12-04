<?php

declare(strict_types=1);

namespace Tests\Support\Docs;

use PHPUnit\Framework\Assert;

/**
 * Sorts the files under `docs/` into topic docs and records.
 *
 * A topic doc is a Markdown file directly under `docs/` whose front matter declares `covers`,
 * plus the index `docs/README.md`. Any other file under `docs/` is a record, which belongs in
 * the private notes' `plans/` folder.
 */
final class DocsTree
{
    public const string INDEX = 'docs/README.md';

    /** Front matter at the top of the file that holds a `covers` key. */
    private const string COVERS_HEADER = '/\A---\n(?:(?!---\n)[^\n]*\n)*?covers:/';

    /** @var array<string, bool> */
    private static array $topicDocs = [];

    public function __construct(private readonly string $root) {}

    /**
     * Topic docs by name without `.md`, each with its repository-relative path.
     *
     * @return array<string, string>
     */
    public function topicDocs(): array
    {
        $docs = [];
        foreach (glob($this->root . '/docs/*.md') ?: [] as $path) {
            $relative = 'docs/' . basename($path);
            if ($this->isTopicDoc($relative)) {
                $docs[basename($path, '.md')] = $relative;
            }
        }
        Assert::assertGreaterThan(40, count($docs), 'docs/ holds almost no topic doc, so the read has collapsed.');

        return $docs;
    }

    /** Whether a repository-relative path is a record under `docs/`, which no public file names. */
    public function isRecord(string $relative): bool
    {
        if (!str_starts_with($relative, 'docs/')) {
            return false;
        }
        return !$this->isTopicDoc($relative);
    }

    /**
     * Names of the Markdown records directly under `docs/`, without `.md`.
     *
     * @return list<string>
     */
    public function recordNames(): array
    {
        $names = [];
        foreach (glob($this->root . '/docs/*.md') ?: [] as $path) {
            if ($this->isRecord('docs/' . basename($path))) {
                $names[] = basename($path, '.md');
            }
        }

        return $names;
    }

    private function isTopicDoc(string $relative): bool
    {
        if ($relative === self::INDEX) {
            return true;
        }
        if (!str_ends_with($relative, '.md') || substr_count($relative, '/') !== 1) {
            return false;
        }
        $key = $this->root . '|' . $relative;
        if (!isset(self::$topicDocs[$key])) {
            $head = (string) @file_get_contents($this->root . '/' . $relative, false, null, 0, 4096);
            self::$topicDocs[$key] = preg_match(self::COVERS_HEADER, $head) === 1;
        }

        return self::$topicDocs[$key];
    }
}
