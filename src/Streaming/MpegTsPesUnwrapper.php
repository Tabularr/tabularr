<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Takes an MPEG-TS stream in pieces and gives back the PES packets its transport packets carry,
 * joined whole, so a DVB subtitle track reaches the browser renderer in the one layout libbitsub
 * reads it from. FFmpeg has no muxer that writes bare PES packets, but its MPEG-TS muxer writes a
 * DVB track's PES packets with the data identifier and the end marker a DVB reader expects.
 *
 * The stream is the first one whose packet starts with a PES start code. The tables FFmpeg writes,
 * the PAT, the PMT, and the SDT, start with a pointer field and a table ID instead, so they are
 * left out with the payload of every other stream. A stream the controller makes holds one
 * subtitle track, because it maps only that one.
 */
final class MpegTsPesUnwrapper
{
    private const int PACKET_BYTES = 188;
    private const int SYNC_BYTE = 0x47;
    private const int NULL_PID = 0x1fff;

    /** What came after the last whole transport packet, kept for the next piece. */
    private string $pending = '';

    private ?int $pid = null;

    /** Returns the PES bytes of every transport packet this piece completes. */
    public function push(string $bytes): string
    {
        $buffer = $this->pending . $bytes;
        $length = strlen($buffer);
        $out = '';
        $at = 0;
        while ($at + self::PACKET_BYTES <= $length) {
            if (ord($buffer[$at]) !== self::SYNC_BYTE) {
                // A stream out of step finds the next sync byte, and the packet it starts is read as usual.
                $next = strpos($buffer, chr(self::SYNC_BYTE), $at + 1);
                $at = $next === false ? $length : $next;
                continue;
            }
            $out .= $this->payloadOf(substr($buffer, $at, self::PACKET_BYTES));
            $at += self::PACKET_BYTES;
        }
        $this->pending = $at < $length ? substr($buffer, $at) : '';

        return $out;
    }

    private function payloadOf(string $packet): string
    {
        $startsUnit = (ord($packet[1]) & 0x40) !== 0;
        $pid = ((ord($packet[1]) & 0x1f) << 8) | ord($packet[2]);
        $adaptation = (ord($packet[3]) >> 4) & 0x03;
        if ($pid === self::NULL_PID || ($adaptation & 0x01) === 0) {
            return '';
        }
        $start = 4;
        if ($adaptation === 0x03) {
            $start += 1 + ord($packet[4]);
        }
        if ($start >= self::PACKET_BYTES) {
            return '';
        }
        $payload = substr($packet, $start);
        if ($this->pid === null && $startsUnit && str_starts_with($payload, "\x00\x00\x01")) {
            $this->pid = $pid;
        }

        return $pid === $this->pid ? $payload : '';
    }
}
