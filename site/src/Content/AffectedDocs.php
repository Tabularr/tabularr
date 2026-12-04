<?php

declare(strict_types=1);

namespace Site\Content;

use League\CommonMark\Extension\FrontMatter\Data\SymfonyYamlFrontMatterParser;
use League\CommonMark\Extension\FrontMatter\Exception\InvalidFrontMatterException;
use League\CommonMark\Extension\FrontMatter\FrontMatterParser;

/**
 * Finds the pages and topic docs a change covers, which `tools/docs-affected.php` lists.
 *
 * A document covers what its `covers` header names and every id it references in its text,
 * outside code.
 * It is affected when a changed path falls under a path it covers, or a changed id is one
 * it covers.
 *
 * @phpstan-type AffectedArray array{doc: string, edited: bool, because: list<string>}
 */
final class AffectedDocs
{
    /** Where the documents that declare covers live: the pages, the site's README and the topic docs. */
    public const array SOURCES = ['site/content', 'site/README.md', 'presets/README.md', 'feedback/README.md', 'docs'];

    /**
     * The entries a document covers: its header's, then the ids its text references.
     *
     * @return list<string>
     */
    public static function coversOf(string $source): array
    {
        $parser = new FrontMatterParser(new SymfonyYamlFrontMatterParser());
        try {
            $parsed = $parser->parse($source);
            $header = $parsed->getFrontMatter();
            $body   = $parsed->getContent();
        } catch (InvalidFrontMatterException) {
            $header = null;
            $body   = $source;
        }

        $covers = is_array($header) ? ($header['covers'] ?? []) : [];
        $covers = is_string($covers) ? [$covers] : (is_array($covers) ? array_values(array_filter($covers, is_string(...))) : []);
        // A reference in code shows the syntax rather than naming the app, as the site renders it.
        $text = (string) preg_replace(['/^(`{3,}|~{3,}).*?^\1/ms', '/(`+).*?\1/s'], ' ', $body);
        if (preg_match_all(AppNames::REFERENCE, $text, $references, PREG_SET_ORDER) > 0) {
            foreach ($references as $reference) {
                $covers[] = $reference[1] . ':' . $reference[2];
            }
        }

        return array_values(array_unique($covers));
    }

    /**
     * The routes of the API description whose operations changed, as `route:` ids.
     *
     * @return list<string>
     */
    public static function changedRoutes(string $beforeJson, string $afterJson): array
    {
        $before = json_decode($beforeJson, true);
        $after  = json_decode($afterJson, true);
        $before = is_array($before) && is_array($before['paths'] ?? null) ? $before['paths'] : [];
        $after  = is_array($after) && is_array($after['paths'] ?? null) ? $after['paths'] : [];

        $changed = [];
        foreach (array_keys($before + $after) as $path) {
            if (($before[$path] ?? null) !== ($after[$path] ?? null)) {
                $changed[] = Covers::ROUTE . ':' . $path;
            }
        }
        sort($changed);

        return $changed;
    }

    /**
     * Every affected document, with whether the change edits it and the entries that matched.
     *
     * @param array<string, list<string>> $docs Each document's covers, by its repository path.
     * @param list<string> $changedPaths
     * @param list<string> $changedIds
     * @return list<AffectedArray>
     */
    public static function find(array $docs, array $changedPaths, array $changedIds): array
    {
        $affected = [];
        foreach ($docs as $doc => $covers) {
            $because = array_values(array_filter(
                $covers,
                static fn(string $entry): bool => Covers::matches($entry, $changedPaths, $changedIds),
            ));
            if ($because !== []) {
                $affected[] = ['doc' => (string) $doc, 'edited' => in_array((string) $doc, $changedPaths, true), 'because' => $because];
            }
        }
        usort($affected, static fn(array $a, array $b): int => strcmp($a['doc'], $b['doc']));

        return $affected;
    }
}
