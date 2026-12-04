<?php

declare(strict_types=1);

namespace App\MediaInfo\Display;

/**
 * Supplied lists of values in MediaInfo's own notation, which task options and builder
 * fields compare raw.
 *
 * A channel layout is MediaInfo's `ChannelLayout`, such as `L R C LFE Ls Rs`, and its order
 * follows the codec, so AAC writes 5.1 as `C L R Ls Rs LFE`. A format level is
 * MediaInfo's `Format_Level`, such as `4.1`, written without a trailing `.0`.
 */
final class MediaInfoValueLists
{
    /**
     * The common channel layouts MediaInfo reports, each with the name of its speaker
     * arrangement. Two layouts share a name when two codecs order the same speakers apart.
     *
     * @var array<string, string>
     */
    public const array CHANNEL_LAYOUTS = [
        'M'                               => 'Mono',
        'L R'                             => 'Stereo',
        'Lt Rt'                           => 'Matrix stereo',
        'L R LFE'                         => '2.1',
        'L R C'                           => '3.0',
        'C L R'                           => '3.0',
        'L R C LFE'                       => '3.1',
        'L R Ls Rs'                       => 'Quad',
        'L R C Cb'                        => '4.0',
        'C L R Cb'                        => '4.0',
        'L R LFE Ls Rs'                   => '4.1',
        'L R C LFE Cb'                    => '4.1',
        'L R C Ls Rs'                     => '5.0',
        'C L R Ls Rs'                     => '5.0',
        'L R C LFE Ls Rs'                 => '5.1',
        'C L R Ls Rs LFE'                 => '5.1',
        'L R C LFE Lb Rb'                 => '5.1 back',
        'L R C Lb Rb LFE'                 => '5.1 back',
        'L R C Cb Lb Rb'                  => 'Hexagonal',
        'L R C LFE Ls Rs Cb'              => '6.1',
        'C L R Ls Rs Cb LFE'              => '6.1',
        'C L R Ls Rs LFE Cb'              => '6.1',
        'L R C LFE Ls Rs Lb Rb'           => '7.1',
        'L R C Ls Rs Lb Rb LFE'           => '7.1',
        'L R C LFE Lb Rb Ls Rs'           => '7.1',
        'C L R Ls Rs Lb Rb LFE'           => '7.1',
        'C L R Ls Rs LFE Lb Rb'           => '7.1',
        'C L R LFE Lb Rb Lss Rss'         => '7.1',
        'C L R Ls Rs Lw Rw LFE'           => '7.1 wide',
        'C L R Ls Rs LFE Lw Rw'           => '7.1 wide',
        'C L R LFE Lb Rb Lss Rss Objects' => '7.1 with objects',
    ];

    /**
     * The levels H.264 defines, which include every HEVC level, in ascending order.
     *
     * @var list<string>
     */
    public const array FORMAT_LEVELS = [
        '1', '1b', '1.1', '1.2', '1.3',
        '2', '2.1', '2.2',
        '3', '3.1', '3.2',
        '4', '4.1', '4.2',
        '5', '5.1', '5.2',
        '6', '6.1', '6.2',
    ];
}
