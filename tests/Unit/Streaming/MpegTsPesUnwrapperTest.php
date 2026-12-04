<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\MpegTsPesUnwrapper;
use PHPUnit\Framework\TestCase;

/**
 * MpegTsPesUnwrapper joins the payloads of the MPEG-TS packets that carry PES packets, so a DVB
 * subtitle stream reaches the browser renderer as whole PES packets, which is the only way
 * libbitsub reads DVB.
 */
final class MpegTsPesUnwrapperTest extends TestCase
{
    public function testAPesPacketSplitAcrossTransportPacketsIsJoinedWhole(): void
    {
        $pes = self::pes(400);
        $stream = self::table(0x0000) . self::table(0x1000) . self::carry(0x0100, $pes);

        self::assertSame($pes, (new MpegTsPesUnwrapper())->push($stream));
    }

    public function testBytesArrivingInPiecesGiveTheSameStream(): void
    {
        $first = self::pes(300);
        $second = self::pes(25);
        $stream = self::table(0x0000) . self::table(0x1000) . self::carry(0x0100, $first) . self::carry(0x0100, $second);

        $unwrapper = new MpegTsPesUnwrapper();
        $out = '';
        foreach (str_split($stream, 97) as $piece) {
            $out .= $unwrapper->push($piece);
        }

        self::assertSame($first . $second, $out);
    }

    public function testThePayloadOfAnotherStreamIsLeftOut(): void
    {
        $pes = self::pes(120);
        $stream = self::carry(0x0100, $pes) . self::carry(0x0101, self::pes(50)) . self::table(0x0011);

        self::assertSame($pes, (new MpegTsPesUnwrapper())->push($stream));
    }

    public function testBytesBeforeTheFirstSyncByteAreSkipped(): void
    {
        $pes = self::pes(60);

        self::assertSame($pes, (new MpegTsPesUnwrapper())->push("\x00\x12\x34" . self::carry(0x0100, $pes)));
    }

    /** A PES packet: its start code, the private stream 1 ID, its length, a PTS header, and its data. */
    private static function pes(int $dataBytes): string
    {
        $header = "\x80\x80\x05\x21\x00\x01\x00\x01";
        $data = "\x20\x00" . str_repeat("\x0f", $dataBytes) . "\xff";

        return "\x00\x00\x01\xbd" . pack('n', strlen($header) + strlen($data)) . $header . $data;
    }

    /** Splits a PES packet into transport packets on `$pid`, the last one padded with adaptation field stuffing. */
    private static function carry(int $pid, string $pes): string
    {
        $out = '';
        $counter = 0;
        foreach (str_split($pes, 184) as $index => $piece) {
            $start = $index === 0 ? 0x40 : 0x00;
            $head = "\x47" . chr(($start | ($pid >> 8)) & 0xff) . chr($pid & 0xff);
            if (strlen($piece) === 184) {
                $out .= $head . chr(0x10 | ($counter++ & 0x0f)) . $piece;
                continue;
            }
            $stuffing = max(0, 183 - strlen($piece));
            $adaptation = $stuffing === 0 ? '' : "\x00" . str_repeat("\xff", $stuffing - 1);
            $out .= $head . chr(0x30 | ($counter++ & 0x0f)) . chr($stuffing) . $adaptation . $piece;
        }

        return $out;
    }

    /** A packet carrying a table section, as the PAT, the PMT, and the SDT do. */
    private static function table(int $pid): string
    {
        $section = "\x00\x02\xb0\x17\x00\x01\xc1\x00\x00\xe1\x00\xf0\x00\x06\xe1\x00\xf0\x00";

        return "\x47" . chr((0x40 | ($pid >> 8)) & 0xff) . chr($pid & 0xff) . "\x10" . $section . str_repeat("\xff", 184 - strlen($section));
    }
}
