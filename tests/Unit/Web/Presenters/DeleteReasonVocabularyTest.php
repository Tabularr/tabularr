<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\Files\DeleteReason;
use App\Web\Presenters\DeleteReasonVocabulary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `media_files.deleted_reason` turned into words, and the substring heuristic behind the
 * typed vocabulary.
 *
 * This class is the one place the column becomes readable, and it is read by two surfaces
 * that have to agree. The file-history timeline and Settings to Trash. Two things about it
 * are easy to get wrong and invisible once wrong:
 *
 *  - `processed` means the opposite of what it sounds like. In the task dashboard it
 *    reads as "attempted, examined" ({@see \App\Web\Presenters\TaskResultPresenter}); here
 *    it means the file's content was rewritten and the original went to the trash.
 *    `ucfirst($reason)` shipped that collision to the reader once already.
 *  - The color key drives CSS, so a key that drifts silently unstyles the row: the
 *    `.history-version--{key}` class only exists for live / moved / replaced / missing /
 *    removed.
 *
 * The fallback heuristic matters as much as the typed map. Rows written before the typed
 * vocabulary existed carry free text ("upgraded", "replaced by conversion"), and without
 * the heuristic every one of them would collapse into "Removed". Which is the reading
 * that loses the successor relationship a reader is following the timeline to find.
 */
final class DeleteReasonVocabularyTest extends TestCase
{
    /** The five keys the stylesheet knows. A sixth would render unstyled. */
    private const array STYLED_KEYS = ['live', 'moved', 'replaced', 'missing', 'removed'];

    public function testTaskChangeVerbNamesAProcessedReplacement(): void
    {
        $converted = DeleteReasonVocabulary::of(DeleteReason::PROCESSED, 'converted');
        self::assertSame('Converted', $converted['label']);
        self::assertSame('replaced', $converted['key']);
        self::assertStringContainsString('converted', $converted['explanation']);
        self::assertSame('Edited', DeleteReasonVocabulary::of(DeleteReason::PROCESSED, 'edited')['label']);
        self::assertSame('Replaced', DeleteReasonVocabulary::of(DeleteReason::PROCESSED, 'modified')['label']);
        self::assertSame('Trashed', DeleteReasonVocabulary::of(DeleteReason::TRASHED, 'converted')['label']);
        self::assertSame('Split', DeleteReasonVocabulary::of(DeleteReason::TRASHED, 'split')['label']);
        self::assertSame('Split', DeleteReasonVocabulary::of(DeleteReason::CONSUMED, 'split')['label']);
    }

    public function testEveryStoredReasonHasItsOwnWording(): void
    {
        $reasons = [];
        foreach ((new \ReflectionClass(DeleteReason::class))->getConstants() as $value) {
            self::assertIsString($value);
            $reasons[] = $value;
        }
        $texts = array_map(DeleteReasonVocabulary::reasonText(...), $reasons);

        self::assertSame($texts, array_values(array_unique($texts)), 'Two reasons read the same.');
        foreach ($reasons as $i => $reason) {
            self::assertNotSame($reason, $texts[$i], 'A stored value reached the reader unworded.');
            self::assertStringNotContainsString('_', $texts[$i]);
        }
        self::assertSame('Rewritten by a task', DeleteReasonVocabulary::reasonText(DeleteReason::PROCESSED));
    }

    public function testFreeTextReasonReadsAsItsStatusLabel(): void
    {
        self::assertSame('Replaced', DeleteReasonVocabulary::reasonText('replaced by conversion'));
        self::assertSame('Removed', DeleteReasonVocabulary::reasonText('something_unknown'));
    }

    #[DataProvider('typedReasonProvider')]
    public function testEachTypedReasonHasItsOwnLabelAndColorKey(string $reason, string $key, string $label): void
    {
        $row = DeleteReasonVocabulary::of($reason);

        self::assertSame($key, $row['key'], 'The color key drives the .history-version--{key} class.');
        self::assertSame($label, $row['label']);
        self::assertNotSame('', $row['icon'], 'Every row carries an icon; a blank one renders an empty box.');
        self::assertNotSame('', $row['explanation'], 'The explanation is the tooltip — it is the "why".');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function typedReasonProvider(): array
    {
        return [
            // Two reasons share the "moved" color and must NOT share a label: a rename in
            // place and a move to another folder are different things to look for.
            'moved'               => [DeleteReason::MOVED, 'moved', 'Moved'],
            'renamed'             => [DeleteReason::RENAMED, 'moved', 'Renamed'],
            // The collision: `processed` reads as "examined" everywhere else.
            'processed'           => [DeleteReason::PROCESSED, 'replaced', 'Replaced'],
            'consumed'            => [DeleteReason::CONSUMED, 'replaced', 'Consumed'],
            'upload replaced'     => [DeleteReason::UPLOAD_REPLACED, 'replaced', 'Replaced'],
            'changed'             => [DeleteReason::CHANGED, 'replaced', 'Changed'],
            'manager upgrade'     => [DeleteReason::MEDIA_MANAGER_UPGRADED, 'replaced', 'Replaced by an upgrade'],
            'missing'             => [DeleteReason::MISSING, 'missing', 'Missing'],
            // The four that used to collapse into a generic "Removed". Same color key,
            // deliberately distinct labels.
            'rolled back'         => [DeleteReason::ROLLED_BACK, 'removed', 'Rolled back'],
            'trashed'             => [DeleteReason::TRASHED, 'removed', 'Trashed'],
            'folder trashed'      => [DeleteReason::FOLDER_TRASHED, 'removed', 'Trashed'],
            'duplicate live path' => [DeleteReason::DUPLICATE_LIVE_PATH, 'removed', 'Deduplicated'],
            'library deleted'     => [DeleteReason::LIBRARY_DELETED, 'removed', 'Library deleted'],
            'library path'        => [DeleteReason::LIBRARY_PATH_DELETED, 'removed', 'Path removed'],
        ];
    }

    /**
     * Free text from before the typed vocabulary classifies by substring, in the order the
     * branches are written.
     *
     * The order is the contract, not an accident: a note carrying both senses. "replaced,
     * moved to archive". Is read as the move, because the file went somewhere and the
     * entry at the new path is the same version. Reordering the branches would file it as
     * a rewrite and break the successor link the timeline draws from it.
     *
     * The match is on the whole word `moved`, not on `move`, which is why "replaced by
     * move" lands on the rewrite branch instead. Both are here: one pins the precedence,
     * the other pins what the precedence is actually testing for.
     */
    #[DataProvider('freeTextProvider')]
    public function testHistoricalFreeTextStillClassifiesSensibly(string $reason, string $key, string $label): void
    {
        $row = DeleteReasonVocabulary::of($reason);

        self::assertSame($key, $row['key']);
        self::assertSame($label, $row['label']);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function freeTextProvider(): array
    {
        return [
            'moved by hand'         => ['moved by hand', 'moved', 'Moved'],
            'renamed by sonarr'     => ['renamed by sonarr', 'moved', 'Moved'],
            'replaced by an import' => ['replaced by an import', 'replaced', 'Replaced'],
            'upgraded'              => ['upgraded', 'replaced', 'Replaced'],
            'replaced by conversion' => ['replaced by conversion', 'replaced', 'Replaced'],
            'processing rewrote it' => ['processing rewrote it', 'replaced', 'Replaced'],
            'consumed by a split'   => ['consumed into parts', 'replaced', 'Replaced'],
            'missing from disk'     => ['missing from disk', 'missing', 'Missing'],
            // Order-dependent: a note carrying BOTH senses is read as the move.
            'replaced, moved away'  => ['replaced, moved to archive', 'moved', 'Moved'],
            // And the near miss that proves the match is on "moved", not "move": this one
            // carries only the rewrite sense.
            'replaced by move'      => ['replaced by move', 'replaced', 'Replaced'],
            // Nothing recognizable, and nothing invented.
            'unrecognized'          => ['some ancient note', 'removed', 'Removed'],
            'empty'                 => ['', 'removed', 'Removed'],
        ];
    }

    /**
     * Casing and padding come off before matching. The column is not curated.
     *
     * `renamed` is the value that proves the trim, and it has to be this one: for most
     * reasons the heuristic reaches the same verdict the typed map would, so padding them
     * changes nothing observable. A padded `renamed` misses the typed row and lands on the
     * `rename` branch of the heuristic instead, which answers "Moved". The same color,
     * a different word, and the reader loses the distinction between a file that moved
     * folders and one renamed where it stood.
     */
    public function testTheReasonIsNormalizedBeforeItIsMatched(): void
    {
        self::assertSame('Replaced', DeleteReasonVocabulary::of('  PROCESSED  ')['label']);
        self::assertSame('Missing', DeleteReasonVocabulary::of('MISSING')['label']);
        self::assertSame('Renamed', DeleteReasonVocabulary::of('  renamed  ')['label']);
        self::assertSame('Deduplicated', DeleteReasonVocabulary::of("\tduplicate_live_path\n")['label']);
    }

    /**
     * A typed reason keeps its own explanation, which is more specific than the one the
     * heuristic would fall back to.
     *
     * This is the assertion that makes the typed map load-bearing rather than decorative:
     * drop the `moved` row and the heuristic still answers key `moved` and label "Moved",
     * so a test reading only those two cannot tell the map is gone. While the tooltip
     * quietly changes from "moved to a different folder" to a sentence that also offers
     * "or was renamed", which is the ambiguity the typed vocabulary exists to remove.
     */
    public function testATypedReasonKeepsItsOwnExplanationRatherThanTheHeuristics(): void
    {
        self::assertSame(
            'The file moved to a different folder, and the entry at the new path is the same version.',
            DeleteReasonVocabulary::of(DeleteReason::MOVED)['explanation'],
        );
        self::assertSame(
            'The file was renamed in the same folder, and the entry under the new name is the same version.',
            DeleteReasonVocabulary::of(DeleteReason::RENAMED)['explanation'],
        );
        self::assertSame(
            'A task rewrote this file and the rewritten copy took its place; the original went to trash.',
            DeleteReasonVocabulary::of(DeleteReason::PROCESSED)['explanation'],
        );
        self::assertSame(
            'A library scan found this path gone from disk. Nothing in Tabularr removed it.',
            DeleteReasonVocabulary::of(DeleteReason::MISSING)['explanation'],
        );

        // The heuristic's own wording, for contrast. The two must not be the same string.
        self::assertSame(
            'The file moved or was renamed, and the entry at the new path is the same version.',
            DeleteReasonVocabulary::of('moved by hand')['explanation'],
        );
    }

    /**
     * `live()` is not a delete reason. It is the status of the version still on disk.
     * but it shares the shape because every caller renders it beside the others.
     */
    public function testTheLiveRowSharesTheShapeOfADeleteReason(): void
    {
        $live = DeleteReasonVocabulary::live();

        self::assertSame('live', $live['key']);
        self::assertSame('Live', $live['label']);
        self::assertNotSame('', $live['icon']);
        self::assertStringContainsString('currently on disk', $live['explanation']);
    }

    /**
     * Every key this vocabulary can produce has a stylesheet rule behind it.
     *
     * A new key is a silent regression: the row renders, the class is emitted, and
     * nothing colors it. The list is short enough to state, which is the point. Adding a
     * sixth means writing the CSS as well.
     */
    public function testEveryKeyIsOneTheStylesheetKnows(): void
    {
        $keys = [DeleteReasonVocabulary::live()['key']];

        foreach (self::typedReasonProvider() as [$reason]) {
            $keys[] = DeleteReasonVocabulary::of($reason)['key'];
        }
        foreach (self::freeTextProvider() as [$reason]) {
            $keys[] = DeleteReasonVocabulary::of($reason)['key'];
        }

        self::assertSame(
            [],
            array_values(array_diff(array_unique($keys), self::STYLED_KEYS)),
            'A key with no .history-version--{key} rule renders the row unstyled.',
        );
    }

    /**
     * `restored_from_missing` is a delete reason the typed map deliberately does not
     * carry, and it must not be mistaken for one that is.
     *
     * It contains neither "missing" as its leading sense nor any rewrite word. Except it
     * *does* contain "missing", which is what makes it worth pinning: the heuristic reads
     * it as Missing, and that is the honest reading for a row whose path had gone.
     */
    public function testAReasonOutsideTheTypedMapFallsToTheHeuristic(): void
    {
        $row = DeleteReasonVocabulary::of(DeleteReason::RESTORED_FROM_MISSING);

        self::assertSame('missing', $row['key']);
        self::assertSame('Missing', $row['label']);
    }
}
