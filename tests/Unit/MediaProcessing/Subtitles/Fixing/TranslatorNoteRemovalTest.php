<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Behavioral tests for `remove_translator_notes`, pinning the fix for two bugs.
 *
 * Bug 1. The flag interaction. `parenthesis_to_sdh` used to run first and rewrite
 * "(T/N: …)" into "[T/N: …]"; the note-removal pattern only matches parentheses, so with
 * both flags on a full-line note was never removed. Removal now runs first.
 *
 * Bug 2. The greedy match. The pattern was `\(\s*(T\/N|…).+\)` with `/s`: a greedy
 * `.+` that ran to the LAST ")" anywhere in the cue, taking any following parenthetical,
 * including real dialogue, with it. That was live in the remove-alone configuration, and
 * fixing bug 1 alone would have carried it into the both-on configuration too. The pattern
 * is now paren-balanced.
 *
 *  Why these tests exist alongside the goldens
 * {@see SubFixerGoldenTest} covers the two flags only ever *together*, via the
 * "everything-on" profile, and its fixture holds nothing but well-formed full-line notes.
 * So the goldens cannot see: the remove-alone path, the SDH-alone path, or either bug's
 * blast radius. Each test below drives the real pipeline through
 * {@see SubFixerPipelineFactory}, the same wiring production uses, over one purpose-built
 * cue, so a regression names the broken case instead of dumping a whole-file diff.
 *
 * Assertions are presence/absence of specific cue text rather than exact whole-file
 * equality: the on-by-default plugins (move-SDH-up, split-long-lines, …) reflow the file
 * around these cues, and freezing that reflow here would only duplicate the goldens and
 * break on unrelated changes.
 */
final class TranslatorNoteRemovalTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Both flags are off unless the run turns them on. */
    private const array BOTH_OFF = [];
    private const array REMOVE_ONLY = ['remove-translator-notes' => true];
    private const array SDH_ONLY = ['parenthesis-to-sdh' => true];
    private const array BOTH_ON = [...self::REMOVE_ONLY, ...self::SDH_ONLY];

    /** Appended to every fixture; see {@see fix()}. */
    private const string KEEPER = "\n2\n00:00:10,000 --> 00:00:13,000\nA plain line of dialogue.\n";

    private ?string $tempDir = null;

    protected function tearDown(): void
    {
        $this->tempDir = null;

        parent::tearDown();
    }

    /** Bug 1: the reported bug. Both flags on, and the note is gone. */
    public function testBothFlagsOnRemovesAFullLineTranslatorNote(): void
    {
        $srt = $this->fix(self::BOTH_ON, "1\n00:00:01,000 --> 00:00:04,000\n(T/N: the original says \"first light\")\n");

        self::assertStringNotContainsString('T/N', $srt);
        self::assertStringNotContainsString('first light', $srt);
    }

    /** The regression the fix must not cause: removal still works on its own. */
    public function testRemoveFlagAloneRemovesAFullLineTranslatorNote(): void
    {
        $srt = $this->fix(self::REMOVE_ONLY, "1\n00:00:01,000 --> 00:00:04,000\n(Translation taken from the 1978 edition)\n");

        self::assertStringNotContainsString('Translation taken from', $srt);
    }

    /** Mid-line notes were already removed before the fix (the SDH pattern is line-anchored). */
    public function testAMidLineNoteIsRemovedButItsSurroundingDialogueSurvives(): void
    {
        $srt = $this->fix(self::BOTH_ON, "1\n00:00:01,000 --> 00:00:04,000\nHello (T/N: a note) world\n");

        self::assertStringNotContainsString('T/N', $srt);
        self::assertStringContainsString('Hello', $srt);
        self::assertStringContainsString('world', $srt);
    }

    /**
     * Bug 2, both-on: a naive reorder deletes the sound cue along with the note,
     * because the greedy `.+` runs past it to the last ")" in the cue.
     */
    public function testANoteFollowedByASoundCueLeavesTheSoundCueIntact(): void
    {
        $srt = $this->fix(self::BOTH_ON, "1\n00:00:01,000 --> 00:00:04,000\n(T/N: a note)\n(CRYING)\n");

        self::assertStringNotContainsString('T/N', $srt);
        self::assertStringContainsString('[CRYING]', $srt, 'The sound cue must survive and still convert to SDH.');
    }

    /**
     * Bug 2, remove-alone: this is the data-loss case. Before the fix this cue came out
     * as " goodbye.". The greedy match ate the note, the newline and most of the line
     * below it, stopping only at the ")" of "(softly)".
     */
    public function testANoteFollowedByDialogueContainingParenthesesDoesNotEatTheDialogue(): void
    {
        $srt = $this->fix(self::REMOVE_ONLY, "1\n00:00:01,000 --> 00:00:04,000\n(T/N: a note)\nShe said (softly) goodbye.\n");

        self::assertStringNotContainsString('T/N', $srt);
        self::assertStringContainsString('She said', $srt);
        self::assertStringContainsString('goodbye.', $srt);
    }

    /** The balanced match must still swallow a note that contains its own parentheses. */
    public function testANoteContainingInnerParenthesesIsRemovedWhole(): void
    {
        $srt = $this->fix(self::REMOVE_ONLY, "1\n00:00:01,000 --> 00:00:04,000\n(T/N: says \"first light (dawn)\")\n");

        self::assertStringNotContainsString('T/N', $srt);
        self::assertStringNotContainsString('dawn', $srt);
        self::assertStringNotContainsString('"', $srt, 'A lazy quantifier would stop at "(dawn)" and strand the trailing \'")\'.');
    }

    /** `/s` earns its place: a note wrapped across two display lines is still one note. */
    public function testANoteWrappedAcrossTwoDisplayLinesIsRemoved(): void
    {
        $srt = $this->fix(self::REMOVE_ONLY, "1\n00:00:01,000 --> 00:00:04,000\n(T/N: the original\nsays \"first light\")\n");

        self::assertStringNotContainsString('T/N', $srt);
        self::assertStringNotContainsString('first light', $srt);
    }

    /** Without the flag the note is left alone. The removal is opt-in. */
    public function testNeitherFlagLeavesTheNoteExactlyAsAuthored(): void
    {
        $srt = $this->fix(self::BOTH_OFF, "1\n00:00:01,000 --> 00:00:04,000\n(T/N: a note)\n");

        self::assertStringContainsString('(T/N: a note)', $srt);
    }

    /** SDH-alone is unchanged by the fix: it still classifies the note as a sound effect. */
    public function testSdhFlagAloneStillRewritesTheNoteToBrackets(): void
    {
        $srt = $this->fix(self::SDH_ONLY, "1\n00:00:01,000 --> 00:00:04,000\n(T/N: a note)\n");

        self::assertStringContainsString('[T/N: a note]', $srt);
    }

    /** A note already authored with brackets is out of scope. The pattern is paren-only. */
    public function testABracketStyleNoteIsNotRemoved(): void
    {
        $srt = $this->fix(self::BOTH_ON, "1\n00:00:01,000 --> 00:00:04,000\n[T/N: already bracketed]\n");

        self::assertStringContainsString('[T/N: already bracketed]', $srt);
    }

    /**
     * Push one SRT body through a real pipeline and return the text SubFixer would write.
     *
     * Every fixture gets {@see KEEPER} appended, for two reasons. It asserts the negative
     * space, no test can pass by deleting the whole file, and it keeps these tests clear
     * of a *pre-existing* crash: when every cue in a file is removed, `newTotalLines` hits
     * 0 and ConsoleReportPrinter's percentage column divides by it
     * (`DivisionByZeroError`, ConsoleReportPrinter.php:158). That reproduces on the
     * pre-fix code via `remove_translator_notes` on a notes-only file, so it is not this
     * change's doing and not this test's subject. Real subtitles are not 100% notes.
     *
     * @param array<string, bool> $flags
     */
    private function fix(array $flags, string $body): string
    {
        $this->tempDir = $this->createTemporaryDirectory('subfixer-tn');
        $file = $this->tempDir . '/note.srt';
        file_put_contents($file, $body . self::KEEPER);

        $factory = SubFixerPipelines::factory();
        $created = $factory->create(new SubFixerOptions($flags));
        self::assertFalse($created->isFailure(), 'pipeline wiring failed: ' . $created->getMessage());

        $srtFile = $factory->createSrtFile($created->getValue(), $file);

        // The pipeline narrates to stdout; this suite is about the SRT it produces.
        ob_start();
        try {
            $srtFile->process();
        } finally {
            ob_end_clean();
        }

        self::assertStringContainsString(
            'A plain line of dialogue.',
            $srtFile->srtText,
            'The unrelated keeper cue was destroyed — an over-broad match, not a passing test.',
        );

        return $srtFile->srtText;
    }
}
