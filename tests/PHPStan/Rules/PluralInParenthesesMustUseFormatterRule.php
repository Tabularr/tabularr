<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a noun written with its plural in parentheses, such as "file(s)", "match(es)", or
 * "librar(ies)", in a string in `src/`, because a person then reads "Added 1 librar(ies)." on the
 * Events page or in a task's log, where `CountFormatter::withNoun()` writes "Added 1 library.".
 *
 * A plural in parentheses is "(s)", "(es)", or "(ies)" right after a letter. One followed by a
 * regular expression's quantifier, such as `Subtitle(s)?` or `Movie(s)+`, is a pattern's group and
 * is left alone. A text with no count, such as an option's description, writes the one form it
 * needs instead. Single-quoted, double-quoted, and heredoc strings are each read, the literal parts
 * of an interpolated string included, and an error names the line the string starts on.
 *
 * A migration step that shipped in a release is left alone, because `ReleasedSchemasTest` holds
 * every such step to the hash of what it does as it shipped, its messages included, so its text
 * can no longer change. `tools/released-schemas.json` names those steps.
 *
 * @implements Rule<Node\Scalar>
 */
final class PluralInParenthesesMustUseFormatterRule implements Rule
{
    /** A plural in parentheses after a letter, not followed by a regular expression's quantifier. */
    private const string PATTERN = '/\p{L}+\((?:s|es|ies)\)(?![?*+{])/u';

    /** The release record that names every step that shipped. */
    private const string RELEASE_RECORD = __DIR__ . '/../../../tools/released-schemas.json';

    /** @var array<string, true> The released steps, by their folder and class, such as `Steps/V99TitleTagSyncTables`. */
    private readonly array $releasedSteps;

    /** @param list<string>|null $releasedSteps The released steps, or null to read them from the release record. */
    public function __construct(?array $releasedSteps = null)
    {
        $this->releasedSteps = array_fill_keys($releasedSteps ?? self::readReleasedSteps(), true);
    }

    public function getNodeType(): string
    {
        return Node\Scalar::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = str_replace('\\', '/', $scope->getFile());
        if (!self::isAppSource($file) || $this->isReleasedStep($file)) {
            return [];
        }
        if ($node instanceof Node\Scalar\String_) {
            return self::errorsIn($node->value, $node->getStartLine());
        }
        if (!$node instanceof Node\Scalar\InterpolatedString) {
            return [];
        }
        $errors = [];
        foreach ($node->parts as $part) {
            if ($part instanceof Node\InterpolatedStringPart) {
                array_push($errors, ...self::errorsIn($part->value, $node->getStartLine()));
            }
        }

        return $errors;
    }

    /** @return list<IdentifierRuleError> */
    private static function errorsIn(string $text, int $line): array
    {
        if (preg_match_all(self::PATTERN, $text, $matches) < 1) {
            return [];
        }
        $errors = [];
        foreach ($matches[0] as $word) {
            $errors[] = RuleErrorBuilder::message(sprintf(
                '"%s" writes a noun\'s plural in parentheses. Use CountFormatter::withNoun() or CountFormatter::noun() for a noun a count chooses, or write the one form the text needs.',
                $word,
            ))->identifier('count.pluralInParentheses')->line($line)->build();
        }

        return $errors;
    }

    /** Whether the file is a migration step that shipped in a release. */
    private function isReleasedStep(string $file): bool
    {
        return preg_match('#/src/Core/Database/Migration/((?:Steps|RuntimeSteps|PresetShapes)/[^/]+)\.php$#', $file, $match) === 1
            && isset($this->releasedSteps[$match[1]]);
    }

    /** @return list<string> */
    private static function readReleasedSteps(): array
    {
        $json = file_get_contents(self::RELEASE_RECORD);
        $record = is_string($json) ? json_decode($json, true) : null;
        $steps = [];
        foreach (is_array($record) && is_array($record['releases'] ?? null) ? $record['releases'] : [] as $release) {
            if (is_array($release) && is_array($release['steps'] ?? null)) {
                foreach (array_keys($release['steps']) as $step) {
                    $steps[] = (string) $step;
                }
            }
        }

        return $steps;
    }

    /** Whether the file is Tabularr's own source, which the websites under site/, presets/, and feedback/ are not. */
    private static function isAppSource(string $file): bool
    {
        return str_contains($file, '/src/') && preg_match('#/(?:site|presets|feedback)/src/#', $file) !== 1;
    }
}
