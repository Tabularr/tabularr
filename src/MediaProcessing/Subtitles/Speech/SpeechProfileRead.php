<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * What one ask's read came to: a profile kept, a refusal kept with its reason, a file that is
 * gone, or a read a scan or a cancel stopped, which leaves the ask waiting.
 */
final readonly class SpeechProfileRead
{
    public const string READ = 'read';
    public const string REFUSED = 'refused';
    public const string GONE = 'gone';
    public const string STOPPED = 'stopped';

    /**
     * @param self::READ|self::REFUSED|self::GONE|self::STOPPED $outcome
     * @param int $readMs How long FFmpeg's read took, for a read.
     * @param float $seconds How many seconds of audio the profile covers, for a read.
     */
    public function __construct(
        public string $outcome,
        public ?SpeechProfileRefusal $refusal = null,
        public int $readMs = 0,
        public float $seconds = 0.0,
    ) {}
}
