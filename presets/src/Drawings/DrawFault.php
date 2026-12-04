<?php

declare(strict_types=1);

namespace PresetSite\Drawings;

/**
 * Why a preset was not drawn although it may be fine.
 */
enum DrawFault
{
    /** Others are being drawn. It passes by itself. */
    case Busy;

    /** The drawing failed, and the log says so. */
    case Broken;
}
