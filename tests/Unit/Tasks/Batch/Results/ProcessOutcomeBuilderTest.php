<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use PHPUnit\Framework\TestCase;

final class ProcessOutcomeBuilderTest extends TestCase
{
    public function testDefaultBuildsEvaluatedNoEffect(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->build();

        $this->assertSame(ItemResolution::Evaluated, $outcome->resolution);
        $this->assertFalse($outcome->hasEffect());
    }

    public function testMarkChanged(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->build();

        $this->assertTrue($outcome->isEvaluated());
        $this->assertTrue($outcome->changed);
        $this->assertTrue($outcome->needsUpdate);
    }

    public function testMarkMatched(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->markMatched()->build();

        $this->assertTrue($outcome->matched);
        $this->assertFalse($outcome->changed);
    }

    public function testMarkSkipped(): void
    {
        // A skipped resolution carries no effect (the effect invariants are
        // statically enforced by ProcessOutcomeEffectInvariantsRule).
        $outcome = (new ProcessOutcomeBuilder())->markSkipped()->build();

        $this->assertSame(ItemResolution::Skipped, $outcome->resolution);
        $this->assertFalse($outcome->hasEffect());
    }

    public function testMarkFailed(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->markFailed()->build();

        $this->assertSame(ItemResolution::Failed, $outcome->resolution);
        $this->assertFalse($outcome->hasEffect());
    }

    public function testMarkWouldChange(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->markWouldChange()->build();

        $this->assertTrue($outcome->wouldChange);
        $this->assertFalse($outcome->changed);
    }

    public function testNeedsUpdateRequiresAnEvaluatedChange(): void
    {
        self::assertFalse((new ProcessOutcomeBuilder())->build()->needsUpdate);
        $builder = new ProcessOutcomeBuilder();
        $builder->markChanged()->markNeedsUpdate();
        $builder->markSkipped();

        self::assertFalse($builder->build()->needsUpdate);
    }

    public function testResolveSetsResolution(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->resolve(ItemResolution::Skipped)->build();

        $this->assertSame(ItemResolution::Skipped, $outcome->resolution);
    }

    public function testWithOutputsAndTrash(): void
    {
        $output = new OutputFile('/tmp/out.mkv', OutputKind::Move);
        $outcome = (new ProcessOutcomeBuilder())
            ->markChanged()
            ->withOutput($output)
            ->withTrashFiles(['/tmp/old.mkv'])
            ->build();

        $this->assertSame([$output], $outcome->outputs);
        $this->assertSame(['/tmp/old.mkv'], $outcome->trashFiles);
    }

    public function testDisableRunHistory(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->markChanged()->disableRunHistory()->build();

        $this->assertFalse($outcome->writeRunHistory);
    }

    /**
 * Recording a fact and claiming `changed` are one action: a fact that left the
 * run counting as a no-op would be a fact nobody reads, and that is exactly how
 * an accomplished Servarr-tagging run came to report "1 file processed".
 */
    public function testRecordMetadataChangeAlsoMarksChanged(): void
    {
        $outcome = (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('-flux'))
            ->build();

        $this->assertTrue($outcome->changed);
        $this->assertTrue($outcome->isEvaluated());
        $this->assertTrue($outcome->hasMetadataChanges());
        $this->assertCount(1, $outcome->metadataChanges);
        $this->assertSame(MetadataChangeKind::MediaManagerTagAdded, $outcome->metadataChanges[0]->kind);
    }

    public function testMetadataFactsAccumulateInOrder(): void
    {
        $outcome = (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagRemoved('-old'))
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('-flux'))
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('nf'))
            ->build();

        $this->assertSame(
            ['-old', '-flux', 'nf'],
            array_map(static fn(MetadataChangeFact $f): string => $f->detail, $outcome->metadataChanges),
        );
    }

    /**
 * A skipped outcome writes no history. Its facts are dropped so the persistence
 * layer receives no durable event row for a skipped item.
 */
    public function testFactsAreDroppedOnASkip(): void
    {
        // Built in steps rather than as one fluent chain on purpose: the chain form
        // is what ProcessOutcomeEffectInvariantsRule statically forbids, and this
        // test asserts the runtime normalization that backs that rule up.
        $builder = new ProcessOutcomeBuilder();
        $builder->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('-flux'));
        $builder->markSkipped();
        $outcome = $builder->build();

        $this->assertTrue($outcome->isSkipped());
        $this->assertFalse($outcome->changed);
        $this->assertSame([], $outcome->metadataChanges);
        $this->assertFalse($outcome->hasMetadataChanges());
    }
    /** Accepted metadata changes survive a failure without counting the file as changed. */
    public function testFactsAreKeptOnAFailureWithoutEffects(): void
    {
        $fact = MetadataChangeFact::mediaManagerTagRemoved('-other');
        $builder = new ProcessOutcomeBuilder();
        $builder->recordMetadataChange($fact)->markMatched()->markWouldChange()->markNeedsUpdate();
        $builder->markFailed();
        $outcome = $builder->build();

        self::assertTrue($outcome->isFailed());
        self::assertSame([$fact], $outcome->metadataChanges);
        self::assertTrue($outcome->hasMetadataChanges());
        self::assertFalse($outcome->changed);
        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->wouldChange);
        self::assertFalse($outcome->needsUpdate);
    }
}
