<?php

declare(strict_types=1);

namespace App\Web\Confirm;

/** What keeping the libraries the Bulk Delete Guard holds takes out of config.json, as its dialog lists it. */
enum KeptHeldLibraries implements Consequence
{
    case Replaced;

    public function text(): string
    {
        return 'The paths and settings of the libraries it replaces, such as their media managers and media servers';
    }

    public function writes(): array
    {
        return ['config.libraries'];
    }
}
