<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

/**
 * Who says where a preset came from. It is stored with the preset and is in no file, so no file decides it.
 */
enum PresetOrigin: string
{
    /** The website said so, to this install's Online. */
    case Online = 'online';

    /** A file said so, which nothing here can check. */
    case File = 'file';

    /** It comes with the app, which this install compared. */
    case Included = 'included';
}
