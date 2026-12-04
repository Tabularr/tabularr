<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\UnreadInput;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The lines are what FFmpeg 7.1 and mkvmerge 92 printed for a disk whose reads fail partway through a file. */
final class UnreadInputTest extends TestCase
{
    #[TestWith(["[in#0/mov @ 0x5] corrupt input packet in stream 0\n[in#0/mov @ 0x5] Error during demuxing: Input/output error\nframe=  431\n", 'Error during demuxing: Input/output error'])]
    #[TestWith(["frame=  431\n/media/a.mp4: Input/output error\n", '/media/a.mp4: Input/output error'])]
    #[TestWith(["Progress: 4%\rWarning: kax_file_c::read_next_level1_element(): an exception occurred (message: end of file error / Input/output error; type: N3mtx5mm_io13end_of_file_xE). This usually indicates a damaged file structure. The file will not be processed further.\nProgress: 100%\r", 'This usually indicates a damaged file structure. The file will not be processed further.'])]
    #[TestWith(["Warning: Quicktime/MP4 reader: Could not read chunk number 430/2880 with size 11008 from position 5084248. Aborting.\n", 'Could not read chunk number 430/2880 with size 11008 from position 5084248. Aborting.'])]
    public function testAToolThatStoppedReadingIsAFailure(string $output, string $line): void
    {
        $failure = UnreadInput::failure($output);

        self::assertNotNull($failure);
        self::assertTrue($failure->isCommandFailure());
        self::assertSame("The source could not be read to its end\n" . $line, $failure->getMessage());
    }

    /** A source that ends early or is damaged in one place is read on, and the length checks judge it. */
    #[TestWith([''])]
    #[TestWith(["[in#0/matroska,webm @ 0x1] File ended prematurely\nframe= 2880\n"])]
    #[TestWith(["Warning: holed.mkv: Error in the Matroska file structure at position 12495132. Resyncing to the next level 1 element.\nWarning: Resyncing successful at position 17542547.\n"])]
    #[TestWith(["Progress: 100%\rMultiplexing took 0 seconds.\n"])]
    public function testAToolThatReadOnIsNone(string $output): void
    {
        self::assertNull(UnreadInput::failure($output));
    }
}
