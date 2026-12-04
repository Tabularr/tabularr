<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Library\Rename\SidecarMove;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use PHPUnit\Framework\TestCase;

final class OutputFileTest extends TestCase
{
    public function testConstructorSetsAllProperties(): void
    {
        $output = new OutputFile('/tmp/output.mkv', OutputKind::Move);

        $this->assertSame('/tmp/output.mkv', $output->path);
        $this->assertSame(OutputKind::Move, $output->kind);
        $this->assertNull($output->fromPath);
    }

    public function testEachMovedSidecarIsAnAuxiliaryMoveFromItsOldPath(): void
    {
        $outputs = OutputFile::movedSidecars([new SidecarMove('/library/Old.en.srt', '/library/New.en.srt')]);

        $this->assertCount(1, $outputs);
        $this->assertSame('/library/New.en.srt', $outputs[0]->path);
        $this->assertSame(OutputKind::MoveAuxiliary, $outputs[0]->kind);
        $this->assertSame('/library/Old.en.srt', $outputs[0]->fromPath);
    }
}
