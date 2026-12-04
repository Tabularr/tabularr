<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Services\ServarrReleaseEditor;
use App\Connections\Servarr\Services\ServarrReleaseEdits;
use App\Connections\Servarr\Services\ServarrReleasePayload;
use App\MediaManager\Models\MediaManagerReleaseChange;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Models\MediaManagerReleaseTarget;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\ReleaseEditFixtureFactory;

/** Sonarr's and Radarr's release editor port carries the payload builder's answer unchanged. */
final class ServarrReleaseEditsTest extends TestCase
{
    public function testItServesSonarrAndRadarrAndInspectsThroughTheEditor(): void
    {
        $selection = new MediaManagerReleaseSelection([], [3 => 'offline'], [3]);
        $editor = $this->createMock(ServarrReleaseEditor::class);
        $editor->expects(self::once())->method('inspect')->with([3 => '/media/3.mkv'])->willReturn($selection);
        $edits = new ServarrReleaseEdits($editor, new ServarrReleasePayload());

        self::assertSame(['sonarr', 'radarr'], $edits->types());
        self::assertSame($selection, $edits->inspect([3 => '/media/3.mkv']));
    }

    public function testPrepareCarriesTheFieldsThePushedFieldsAndTheNormalizedRevision(): void
    {
        $payload = new ServarrReleasePayload();
        $target = ReleaseEditFixtureFactory::target('radarr', 1, 3, true);
        $facts = $target->facts()->withChanged(['repack' => false, 'release_group' => 'NEW']);
        $changed = ['release_group', 'repack'];

        $change = (new ServarrReleaseEdits(self::createStub(ServarrReleaseEditor::class), $payload))->prepare($target, $facts, $changed)->getValue();

        $fields = $payload->build($target, $facts, $changed)->getValue();
        self::assertSame($fields, $change->fields);
        self::assertSame($payload->pushedFields($target, $changed), $change->pushed);
        self::assertEquals($payload->normalizeRevision($facts, $fields, $changed), $change->facts);
    }

    public function testAChangeThatSendsNothingPushesNoField(): void
    {
        $target = ReleaseEditFixtureFactory::target();
        $facts = $target->facts()->withChanged(['notes' => 'local']);

        $change = (new ServarrReleaseEdits(self::createStub(ServarrReleaseEditor::class), new ServarrReleasePayload()))->prepare($target, $facts, ['notes'])->getValue();

        self::assertSame([[], []], [$change->fields, $change->pushed]);
    }

    public function testPrepareRefusesATargetAnotherAdapterVerified(): void
    {
        $target = self::createStub(MediaManagerReleaseTarget::class);
        $target->method('type')->willReturn('melody');

        $refused = (new ServarrReleaseEdits(self::createStub(ServarrReleaseEditor::class), new ServarrReleasePayload()))
            ->prepare($target, ReleaseEditFixtureFactory::local(), ['release_group']);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('A melody file was not verified by Sonarr or Radarr.', $refused->getMessage());
    }

    public function testPrepareReturnsThePayloadsRefusal(): void
    {
        $target = ReleaseEditFixtureFactory::target();
        $facts = $target->facts()->withChanged(['quality_name' => 'invented']);

        $refused = (new ServarrReleaseEdits(self::createStub(ServarrReleaseEditor::class), new ServarrReleasePayload()))
            ->prepare($target, $facts, ['quality_name']);

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertSame('The selected quality is unavailable in Sonarr.', $refused->getMessage());
    }

    public function testUpdateSendsEachChangesFieldsToTheEditor(): void
    {
        $selection = new MediaManagerReleaseSelection([1 => ReleaseEditFixtureFactory::target()]);
        $facts = ReleaseEditFixtureFactory::local();
        $editor = $this->createMock(ServarrReleaseEditor::class);
        $editor->expects(self::once())->method('update')
            ->with($selection, [1 => ['releaseGroup' => 'NEW'], 2 => []])
            ->willReturn(['updated' => [1], 'failed' => []]);

        $report = (new ServarrReleaseEdits($editor, new ServarrReleasePayload()))->update($selection, [
            1 => new MediaManagerReleaseChange(['releaseGroup' => 'NEW'], ['release_group'], $facts),
            2 => new MediaManagerReleaseChange([], [], $facts),
        ]);

        self::assertSame(['updated' => [1], 'failed' => []], $report);
    }
}
