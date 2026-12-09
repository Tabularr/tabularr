<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * The rules for prose put understanding first, and no rule asks a text to be short or chopped.
 *
 * Both prose sections of CODING_STANDARDS, "Prose — comments, docblocks and docs" and "Prose —
 * text the user reads", open with the rule that their reader understands a text on first
 * reading, because every other rule in them gives way to that one. The phrases that made a
 * count a hard limit, or that told a writer to cut one thought into short sentences, stay out of
 * every tracked Markdown file so that they do not come back.
 */
final class ProseRulesPutUnderstandingFirstTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** Phrases of retired prose rules, each with the file that held it. */
    private const array RETIRED_PHRASES = [
        'There is no third sentence'                 => 'docs/CODING_STANDARDS.md',
        'A section description is one sentence or absent' => 'docs/CODING_STANDARDS.md',
        'of about twenty words, with a verb'          => 'docs/CODING_STANDARDS.md',
        'A docblock is at most five lines'            => 'docs/CODING_STANDARDS.md',
        'parallel items of one or two sentences'      => 'docs/CODING_STANDARDS.md',
        'A status, a toast, or an empty-state message is one sentence' => 'docs/CODING_STANDARDS.md',
        'the consequence in one sentence'             => 'docs/CODING_STANDARDS.md',
        'One idea per sentence'                       => 'docs/CODING_STANDARDS.md',
        'Where a semicolon or a dash would join two clauses' => 'docs/CODING_STANDARDS.md',
        'One or two sentences, at most 100 characters' => 'docs/STYLE_GUIDELINES.md',
        'At most three short paragraphs'              => 'docs/STYLE_GUIDELINES.md',
        'A longer text is shortened'                  => 'docs/STYLE_GUIDELINES.md',
        'shorten/drop decorative text and labels'     => 'docs/STYLE_GUIDELINES.md',
        'A fold holds two to five sentences'          => 'site/README.md',
        'a docblock is five lines'                    => 'AGENTS.md',
        'each rule here is a line or two'             => 'AGENTS.md',
        'A message is short and actionable'           => 'docs/RESULT_FLOW.md',
        'its message one sentence'                    => 'docs/SETTINGS_UI.md',
        'one clipped line, hidden below 960px'        => 'docs/SETTINGS_UI.md',
    ];

    public function testTheSectionOnTextAPersonReadsOpensWithTheRuleToBeUnderstandable(): void
    {
        $opening = $this->openingOf('Prose — text the user reads');

        $where = 'The opening of CODING_STANDARDS "Prose — text the user reads"';
        self::assertSays('The first rule of every text a person reads is to be understandable.', $opening, $where);
        self::assertSays('understands the text on first reading', $opening, $where);
    }

    public function testTheSectionOnCommentsAndDocsOpensWithTheRuleToBeUnderstandable(): void
    {
        $opening = $this->openingOf('Prose — comments, docblocks and docs');

        $where = 'The opening of CODING_STANDARDS "Prose — comments, docblocks and docs"';
        self::assertSays('The first rule of every comment, docblock, and doc is to be understandable.', $opening, $where);
        self::assertSays('a developer who has not seen the code yet', $opening, $where);
        self::assertSays('understands the text on first reading', $opening, $where);
        self::assertSays('comes before every other rule in this section', $opening, $where);
    }

    public function testTheSectionOnCommentsAndDocsAsksForJoinedWholeSentences(): void
    {
        $section = $this->sectionOf('Prose — comments, docblocks and docs');

        $where = 'CODING_STANDARDS "Prose — comments, docblocks and docs"';
        self::assertSays('Write whole sentences, with their articles and prepositions.', $section, $where);
        self::assertSays('Never cut words to make a text shorter', $section, $where);
        self::assertSays('A sentence joins a fact and its reason, or a rule and its exception,', $section, $where);
        self::assertSays('One thought split into short sentences', $section, $where);
    }

    public function testTheProjectInstructionsCarryTheRule(): void
    {
        $instructions = $this->unwrap($this->read('AGENTS.md'));

        self::assertSays('never cut words to make a text shorter', $instructions, 'AGENTS.md');
        self::assertSays('join a fact and its reason', $instructions, 'AGENTS.md');
    }

    public function testNoTrackedDocumentKeepsARetiredRule(): void
    {
        $found = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->retiredPhrasesIn($this->read($file)) as $phrase) {
                $found[] = $file . ': ' . $phrase;
            }
        }

        self::assertSame([], $found, 'Each prose rule gives way to understanding, as both prose sections of CODING_STANDARDS say.');
    }

    public function testTheScanFindsARetiredPhraseInAnyCaseAndAcrossALineBreak(): void
    {
        $planted = "- ONE IDEA PER SENTENCE, with a verb.\n- Give the consequence\n  in one sentence.\n";

        self::assertSame(['the consequence in one sentence', 'One idea per sentence'], $this->retiredPhrasesIn($planted));
    }

    /** A limit Tabularr stores is not a retired rule, because the hover's 100 characters and a label's 32 belong to names and storage. */
    public function testTheScanLeavesALimitTabularrStoresAlone(): void
    {
        self::assertSame([], $this->retiredPhrasesIn('| Control hover | Up to `HelpIcon::MAX_HOVER_LENGTH`, 100 characters. A longer text becomes a help icon or visible text, with its words kept |'));
        self::assertSame([], $this->retiredPhrasesIn("`UiOptionLabelsAreNamesTest` holds every `title` to `HelpIcon::MAX_HOVER_LENGTH`, 100\n  characters, and an option label to 32 characters."));
    }

    public function testAMissingPhraseIsNamedInTheFailure(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('AGENTS.md no longer says "join a fact and its reason".');

        self::assertSays('join a fact and its reason', 'A text with nothing of the rule in it.', 'AGENTS.md');
    }

    public function testTheScanReadsTheFilesThatHeldTheRetiredRules(): void
    {
        $files = $this->markdownFiles();

        foreach (array_unique(self::RETIRED_PHRASES) as $file) {
            self::assertContains($file, $files, $file . ' is no longer scanned, so this test checks less than it says.');
        }
    }

    /** The first paragraph under a heading of CODING_STANDARDS, which states the section's first rule. */
    private function openingOf(string $heading): string
    {
        $standards = $this->read('docs/CODING_STANDARDS.md');
        if (preg_match('/^## ' . preg_quote($heading, '/') . '\n\n(.+?)\n\n/ms', $standards, $match) !== 1) {
            self::fail('CODING_STANDARDS has no section "' . $heading . '" with an opening paragraph.');
        }

        return $this->unwrap($match[1]);
    }

    /** A whole section of CODING_STANDARDS, up to the next level-two heading or horizontal rule. */
    private function sectionOf(string $heading): string
    {
        $standards = $this->read('docs/CODING_STANDARDS.md');
        if (preg_match('/^## ' . preg_quote($heading, '/') . '\n(.+?)(?=^## |^---$)/ms', $standards, $match) !== 1) {
            self::fail('CODING_STANDARDS has no section "' . $heading . '".');
        }

        return $this->unwrap($match[1]);
    }

    /** Fails with the missing phrase alone, because a whole document in the message hides it. */
    private static function assertSays(string $phrase, string $text, string $where): void
    {
        self::assertTrue(str_contains($text, $phrase), $where . ' no longer says "' . $phrase . '".');
    }

    /**
     * The retired phrases a text holds, in the order of the list.
     *
     * Both the text and each phrase are lowercased and unwrapped before they are compared,
     * because a phrase that comes back capitalized or broken across two lines is the same rule.
     *
     * @return list<string>
     */
    private function retiredPhrasesIn(string $text): array
    {
        $text = strtolower($this->unwrap($text));
        $found = [];
        foreach (array_keys(self::RETIRED_PHRASES) as $phrase) {
            if (str_contains($text, strtolower($this->unwrap($phrase)))) {
                $found[] = $phrase;
            }
        }

        return $found;
    }

    /** Joins the lines of wrapped Markdown, so that a phrase is found wherever a line breaks it. */
    private function unwrap(string $text): string
    {
        return (string) preg_replace('/\s*\n\s*/', ' ', $text);
    }

    /** @return list<string> */
    private function markdownFiles(): array
    {
        $listed = [];
        exec('git -C ' . escapeshellarg(self::ROOT) . ' ls-files -- "*.md"', $listed, $code);
        self::assertSame(0, $code, 'git ls-files failed.');

        return array_values(array_filter($listed, static fn(string $file): bool => $file !== 'CHANGELOG.md'));
    }

    private function read(string $file): string
    {
        $text = file_get_contents(self::ROOT . '/' . $file);
        self::assertIsString($text, $file);

        return str_replace("\r\n", "\n", $text);
    }
}
