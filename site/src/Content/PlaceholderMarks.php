<?php

declare(strict_types=1);

namespace Site\Content;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Parser\MarkdownParser;
use Site\Api\ApiReference;
use Site\Api\RequestSamples;
use Site\Markdown\Highlighter;

/**
 * Finds each code block of a page and each sample of the API reference whose `[[value]]`
 * placeholder mark reads two ways, as `Highlighter::markProblems()` defines one.
 *
 * A page's problem names the file's own line. An API sample's names its line in the API
 * description's source, or the sample alone when no line of the source holds the value.
 */
final readonly class PlaceholderMarks
{
    /** The source of the API description, which a person edits, under the repository. */
    public const string SPEC_SOURCE = 'api/openapi.yaml';

    /**
     * @param string $file The page's file under `content/`, as a problem names it.
     * @param string $body The page's Markdown without its header.
     * @param int $bodyLine The file line the body starts on.
     * @return list<string>
     */
    public static function pageProblems(string $file, string $body, int $bodyLine): array
    {
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $document = (new MarkdownParser($environment))->parse($body);

        $problems = [];
        foreach ($document->iterator() as $node) {
            if (!$node instanceof FencedCode && !$node instanceof IndentedCode) {
                continue;
            }
            $firstLine = $bodyLine + (int) $node->getStartLine() - ($node instanceof FencedCode ? 0 : 1);
            foreach (Highlighter::markProblems(rtrim($node->getLiteral(), "\n")) as $mark) {
                $problems[] = sprintf('%s line %d %s', $file, $firstLine + $mark['line'] - 1, $mark['problem']);
            }
        }

        return $problems;
    }

    /**
     * Every curl and Python sample and every JSON example the API reference shows.
     *
     * @param string $source The API description's source, whose lines a problem names.
     * @return list<string>
     */
    public static function apiProblems(ApiReference $api, string $source): array
    {
        $samples = [];
        foreach ($api->data['groups'] as $group) {
            foreach ($group['operations'] as $operation) {
                $samples[] = ['the curl sample of ' . $operation['id'], $operation['curl']];
                $samples[] = ['the Python sample of ' . $operation['id'], $operation['python']];
                foreach ($operation['examples'] as $example) {
                    $samples[] = ['the example ' . $example['name'] . ' of ' . $operation['id'], $example['json']];
                }
            }
        }
        foreach ($api->data['errorExamples'] as $example) {
            $samples[] = ['the error example ' . $example['label'], $example['json']];
        }
        foreach ($api->data['webhooks'] as $webhook) {
            foreach ($webhook['examples'] as $example) {
                $samples[] = ['the example ' . $example['name'] . ' of the notification ' . $webhook['type'], $example['json']];
            }
        }

        $lines    = explode("\n", $source);
        $problems = [];
        foreach ($samples as [$label, $code]) {
            $codeLines = explode("\n", $code);
            foreach (Highlighter::markProblems($code) as $mark) {
                $line = self::sourceLine($lines, $codeLines[$mark['line'] - 1] ?? '');
                $problems[] = sprintf(
                    '%s%s, line %d of %s, %s',
                    self::SPEC_SOURCE,
                    $line === null ? '' : ' line ' . $line,
                    $mark['line'],
                    $label,
                    $mark['problem'],
                );
            }
        }

        return $problems;
    }

    /**
     * The first source line that holds a marked string of the sample line, read as JSON, with
     * the sample's own address in front of a path left out.
     *
     * @param list<string> $lines
     */
    private static function sourceLine(array $lines, string $sampleLine): ?int
    {
        preg_match_all('/"(?:\\\\.|[^"\\\\])*"/', $sampleLine, $strings);
        foreach ($strings[0] as $string) {
            $value = json_decode($string);
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($value, RequestSamples::SAMPLE_BASE_URL)) {
                $value = substr($value, strlen(RequestSamples::SAMPLE_BASE_URL));
            }
            if (!str_contains($value, '[[') && !str_contains($value, ']]')) {
                continue;
            }
            foreach ($lines as $index => $line) {
                if (str_contains($line, $value)) {
                    return $index + 1;
                }
            }
        }

        return null;
    }
}
