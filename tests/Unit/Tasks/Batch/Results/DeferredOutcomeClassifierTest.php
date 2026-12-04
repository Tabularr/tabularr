<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\DeferredOutcomeClassifier;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Table test for the defer-vs-immediate predicate. Inverting the predicate is the first
 * mutation check, and must fail at least one of these rows.
 */
final class DeferredOutcomeClassifierTest extends TestCase
{
    /**
 * @return iterable<string, array{ProcessOutcome, bool, bool}>
 */
    public static function outcomes(): iterable
    {
        // [outcome, hasTrashFiles, expectedDeferrable]
        yield 'skipped, no trash → deferred'          => [ProcessOutcome::skipped(), false, true];
        yield 'evaluated no-op, no trash → deferred'  => [ProcessOutcome::evaluated(), false, true];

        yield 'failed → immediate'                    => [ProcessOutcome::failed(), false, false];
        yield 'changed → immediate'                   => [ProcessOutcome::changed(), false, false];
        yield 'changed+needsUpdate → immediate'       => [ProcessOutcome::changed(true), false, false];
        yield 'matched → immediate'                   => [ProcessOutcome::matched(), false, false];
        yield 'wouldChange → immediate'               => [ProcessOutcome::wouldChange(), false, false];
        yield 'needsUpdate-only → immediate'          => [
            new ProcessOutcome(\App\Tasks\Batch\Results\ItemResolution::Evaluated, needsUpdate: true),
            false,
            false,
        ];

        // A metadata fact owes a durable media_file_events row and a monitor emit,
        // so it must never be batched away with the no-ops. The builder always sets
        // `changed` beside a fact; this pins the direct-construction path too, which
        // is the one that would otherwise slip through looking like an evaluated no-op.
        yield 'metadata fact → immediate'             => [
            new ProcessOutcome(
                \App\Tasks\Batch\Results\ItemResolution::Evaluated,
                metadataChanges: [MetadataChangeFact::mediaManagerTagAdded('-flux')],
            ),
            false,
            false,
        ];

        // Trash present flips an otherwise-deferrable outcome to immediate. Test the
        // non-first classification axis so a predicate that ignores trash is caught.
        yield 'evaluated no-op WITH trash → immediate' => [ProcessOutcome::evaluated(), true, false];
        yield 'skipped WITH trash → immediate'         => [ProcessOutcome::skipped(), true, false];
    }

    #[DataProvider('outcomes')]
    public function testClassification(ProcessOutcome $outcome, bool $hasTrashFiles, bool $expected): void
    {
        self::assertSame($expected, DeferredOutcomeClassifier::isDeferrable($outcome, $hasTrashFiles));
    }
}
