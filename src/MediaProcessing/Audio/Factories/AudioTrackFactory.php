<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\Factories;

use App\MediaProcessing\Audio\Models\AudioTrack;

class AudioTrackFactory
{
    public function create(): AudioTrack
    {
        return new AudioTrack();
    }
}
