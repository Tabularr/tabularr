<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Files\TempDirectoryNames;

/**
 * The formats ffmpeg and ffprobe may read a file as, given to every run of either.
 *
 * Left out are the ones that go on to open what the file names, which are playlists, manifests,
 * and composition lists, AviSynth, which runs its file as a script, and the module players. On
 * Windows such a name can be a network share, and opening it signs in there as the server's
 * account. Each format kept reads the file it is given and no other, except that a VobSub index
 * is read with the pictures of the same name beside it, and an image may be one of a sequence.
 */
final class ToolInputFormats
{
    /** What a library file is read as. */
    public const string MEDIA = 'matroska,webm,mov,mp4,m4a,3gp,3g2,mj2,avi,asf,asf_o,flv,live_flv,mpeg,mpegts,mpegvideo,'
        . 'h264,hevc,vvc,av1,obu,ivf,m4v,vc1,vc1test,rm,ogg,mp3,aac,ac3,eac3,ac4,truehd,mlp,dts,dtshd,flac,wav,w64,aiff,caf,'
        . 'ape,wv,tta,tak,amr,amrnb,amrwb,dsf,iff,mpc,mpc8,shn,au,gxf,mxf,nut,wtv,dv,nsv,nuv,pva,ty,'
        . self::SUBTITLES . ',png_pipe,jpeg_pipe,gif,gif_pipe,webp_pipe,bmp_pipe,tiff_pipe,jpegxl_pipe,jpegxl_anim';

    /**
     * What a subtitle file is read as. MPEG is among them because ffmpeg reads the pictures beside
     * a VobSub index as MPEG and holds that read to this list, so without it every index is refused.
     */
    private const string SUBTITLES = 'ass,srt,webvtt,microdvd,sami,sup,subviewer,subviewer1,mpl2,mpsub,jacosub,pjs,realtext,stl,'
        . 'aqtitle,vplayer,lrc,vobsub,mpeg';

    /** A command takes one input per subtitle, and Windows takes a command line of 32,767 characters. */
    private const array SUBTITLE_EXTENSIONS = ['srt', 'ass', 'ssa', 'vtt', 'sup', 'sub', 'idx', 'smi', 'lrc'];

    private function __construct() {}

    /**
     * The argument vector with the list added for each file it reads. An input whose format or
     * list the command states is left alone, and so is one that is a pipe or a URL.
     *
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    public static function limit(ExternalTool $tool, array $argv): array
    {
        return match ($tool) {
            ExternalTool::Ffprobe => self::statesItsOwn(array_slice($argv, 1))
                ? $argv
                : [$argv[0], '-format_whitelist', self::MEDIA, ...array_slice($argv, 1)],
            ExternalTool::Ffmpeg => self::limitInputs($argv),
            default              => $argv,
        };
    }

    /**
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    private static function limitInputs(array $argv): array
    {
        $limited = [$argv[0]];
        $options = [];
        $count = count($argv);
        for ($at = 1; $at < $count; $at++) {
            if ($argv[$at] !== '-i' || !isset($argv[$at + 1])) {
                $options[] = $argv[$at];
                continue;
            }
            $input = $argv[++$at];
            $limited = [
                ...$limited,
                ...$options,
                ...(self::statesItsOwn($options) || !self::isFile($input) ? [] : ['-format_whitelist', self::listFor($input)]),
                '-i',
                $input,
            ];
            $options = [];
        }

        return [...$limited, ...$options];
    }

    /** @param list<string> $options */
    private static function statesItsOwn(array $options): bool
    {
        return in_array('-f', $options, true) || in_array('-format_whitelist', $options, true);
    }

    private static function isFile(string $input): bool
    {
        return $input !== '-' && !str_starts_with($input, 'pipe:') && !str_contains($input, '://');
    }

    private static function listFor(string $input): string
    {
        // ffmpeg reads a lone image as a sequence of one.
        return in_array(strtolower(TempDirectoryNames::extensionOf($input)), self::SUBTITLE_EXTENSIONS, true)
            ? self::SUBTITLES
            : self::MEDIA . ',image2';
    }
}
