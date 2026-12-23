<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;

/**
 * Whether Exact Cuts can cut every track of a file, told from its streams before anything is encoded.
 *
 * Every part but an MP4's is put together in a Matroska file, as {@see ExactCutter::writePart()} says, and
 * FFmpeg refuses to write some kinds of track into one: every data track, and the sound and the subtitles
 * listed here. A lab guest wrote each kind it could make, and read FFmpeg 7.1.6's own list of what its
 * Matroska muxer takes for the others (the private verify/exact-cuts-leftovers-2026-12-23). A file
 * with such a track is cut on keyframes, and the reason names the track.
 */
final class ExactCutTracks
{
    /** The kinds of track that may be refused, by ffprobe's name of the type, with the name a person reads. */
    private const array TYPES = ['audio' => 'audio track', 'subtitle' => 'subtitle track', 'data' => 'data track'];

    /** The name a person reads of each codec FFmpeg does not write into Matroska, by FFmpeg's name. */
    private const array REFUSED = [
        'pcm_bluray' => 'Blu-ray PCM', 'pcm_dvd' => 'DVD PCM', 's302m' => 'SMPTE 302M PCM', 'nellymoser' => 'Nellymoser',
        'ac4' => 'AC-4', 'mpegh_3d_audio' => 'MPEG-H 3D Audio', 'dolby_e' => 'Dolby E', 'qcelp' => 'QCELP',
        'dvb_teletext' => 'teletext', 'eia_608' => 'EIA-608 captions', 'mov_text' => '3GPP Timed Text', 'xsub' => 'XSUB', 'ttml' => 'TTML',
    ];

    /** The name a person reads of the data tracks FFmpeg names. */
    private const array DATA = ['scte_35' => 'SCTE-35', 'timed_id3' => 'timed ID3 tags', 'klv' => 'KLV metadata', 'epg' => 'a program guide', 'smpte_2038' => 'SMPTE 2038'];

    /**
     * Why a file with these streams keeps the cuts a stream copy makes, as the end of a sentence such as
     * "because subtitle track 1 of this file is teletext, which Exact Cuts cannot cut", or null when
     * every track can be cut.
     *
     * @param list<array<string, mixed>> $streams The file's streams, as ffprobe reports them.
     */
    public static function refusal(array $streams): ?string
    {
        $numbers = [];
        foreach ($streams as $stream) {
            $type = Cast::toString($stream['codec_type'] ?? '');
            if (!isset(self::TYPES[$type]) || FfmpegStreamMap::isCover($stream)) {
                continue;
            }
            $numbers[$type] = ($numbers[$type] ?? 0) + 1;
            $codec = Cast::toString($stream['codec_name'] ?? '');
            $name = ($type === 'data' ? self::DATA : self::REFUSED)[$codec] ?? null;
            if ($name !== null) {
                return sprintf('because %s %d of this file is %s, which %s cannot cut', self::TYPES[$type], $numbers[$type], $name, NameMark::of('Exact Cuts'));
            }
            if ($type === 'data') {
                return sprintf('because %s %d of this file is of a kind %s cannot cut', self::TYPES[$type], $numbers[$type], NameMark::of('Exact Cuts'));
            }
        }

        return null;
    }
}
