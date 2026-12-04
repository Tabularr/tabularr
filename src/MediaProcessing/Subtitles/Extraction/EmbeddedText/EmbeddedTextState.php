<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

/** Where a video's embedded text stands for the request that asked for it. */
enum EmbeddedTextState: string
{
    /** An extraction is starting or running, and its end is published on Mercure. */
    case Pending = 'pending';

    /** The tracks are on disk and the manifest lists them. */
    case Ready = 'ready';

    /** The last extraction failed, and the next request after the retry delay starts another. */
    case Failed = 'failed';
}
