<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\MetadataChangeKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The non-file evidence for a `changed` outcome: a task's own record of what it
 * altered about a file when it altered nothing IN the file.
 *
 * Two contracts are pinned here. The named constructors must map to the right
 * kind. A tag removal filed as an addition is a durable lie in the file history.
 * And each kind's backing value must remain the `media_file_events.kind`
 * string it is written as, because two separate readers parse it back: the
 * history modal's disposition mapping and any future query over the log. Renaming
 * a case value silently orphans every row already written under the old one.
 */
final class MetadataChangeFactTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTitleFolderRequestCarriesTheAcceptedPathField(): void
    {
        $fact = MetadataChangeFact::mediaManagerTitlePathUpdated('New Folder');
        self::assertSame(MetadataChangeKind::MediaManagerTitlePathUpdated, $fact->kind);
        self::assertSame('media_manager_title_path_updated', $fact->kind->value);
        self::assertSame('Media manager title path updated: New Folder', $fact->describe());
    }

    public function testNamedConstructorsCarryTheirKindAndDetail(): void
    {
        $added = MetadataChangeFact::mediaManagerTagAdded('-flux');
        self::assertSame(MetadataChangeKind::MediaManagerTagAdded, $added->kind);
        self::assertSame('-flux', $added->detail);

        $removed = MetadataChangeFact::mediaManagerTagRemoved('-beta');
        self::assertSame(MetadataChangeKind::MediaManagerTagRemoved, $removed->kind);
        self::assertSame('-beta', $removed->detail);

        $field = MetadataChangeFact::mediaManagerFieldUpdated('language');
        self::assertSame(MetadataChangeKind::MediaManagerFieldUpdated, $field->kind);
        self::assertSame('language', $field->detail);

        $sidecar = MetadataChangeFact::sidecarWritten('mediainfo');
        self::assertSame(MetadataChangeKind::SidecarWritten, $sidecar->kind);
        self::assertSame('', $sidecar->path);
        self::assertSame(['tvshow.nfo', '/tv/A/tvshow.nfo', 'Sidecar written: tvshow.nfo'], [
            MetadataChangeFact::sidecarWritten('tvshow.nfo', '/tv/A/tvshow.nfo')->detail,
            MetadataChangeFact::sidecarWritten('tvshow.nfo', '/tv/A/tvshow.nfo')->path,
            MetadataChangeFact::sidecarWritten('tvshow.nfo', '/tv/A/tvshow.nfo')->describe(),
        ]);
        self::assertSame('mediainfo', $sidecar->detail);
    }

    /**
     * A sidecar the task names by its whole path is read right after the write, so the task
     * monitor compares the file with its own time and size later, not with the clock of the
     * computer that ran the task.
     */
    public function testAWrittenSidecarKeepsTheTimeAndSizeOfTheFileItWrote(): void
    {
        $dir = $this->createTemporaryDirectory('written-sidecar');
        file_put_contents($dir . '/tvshow.nfo', "<tvshow/>\n");
        touch($dir . '/tvshow.nfo', 1764500000);

        $fact = MetadataChangeFact::sidecarWritten('tvshow.nfo', $dir . '/tvshow.nfo');

        self::assertEquals(new \App\Library\Files\WrittenStamp(1764500000, 10), $fact->written);
        self::assertNull(MetadataChangeFact::sidecarWritten('mediainfo')->written);
        self::assertNull(MetadataChangeFact::sidecarWritten('tvshow.nfo', $dir . '/missing.nfo')->written);
    }

    /**
 * The stored `kind` vocabulary. Changing one of these strings is a data
 * migration, not a rename. Rows already in media_file_events keep the old
 * value and stop resolving to a label.
 */
    public function testKindValuesAreTheStoredEventTypes(): void
    {
        self::assertSame('media_manager_tag_added', MetadataChangeKind::MediaManagerTagAdded->value);
        self::assertSame('media_manager_tag_removed', MetadataChangeKind::MediaManagerTagRemoved->value);
        self::assertSame('media_manager_field_updated', MetadataChangeKind::MediaManagerFieldUpdated->value);
        self::assertSame('sidecar_written', MetadataChangeKind::SidecarWritten->value);
    }

    public function testEveryKindHasAHumanLabel(): void
    {
        foreach (MetadataChangeKind::cases() as $kind) {
            $label = $kind->label();
            self::assertNotSame('', trim($label), $kind->value . ' has no label');
            // A label is reader vocabulary, never the raw token echoed back.
            self::assertNotSame($kind->value, $label);
        }
    }

    public function testDescribeJoinsTheLabelAndDetail(): void
    {
        self::assertSame('Media manager tag added: -flux', MetadataChangeFact::mediaManagerTagAdded('-flux')->describe());
    }

    /** A detail-less fact still describes itself rather than trailing a bare colon. */
    public function testDescribeOmitsAnEmptyDetail(): void
    {
        self::assertSame('Media manager tag added', MetadataChangeFact::mediaManagerTagAdded('')->describe());
    }
}
