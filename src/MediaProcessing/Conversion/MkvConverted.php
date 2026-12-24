<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

/** What a conversion to MKV wrote, measured before the install replaced the source. */
final readonly class MkvConverted
{
    /**
     * @param string $output the path the MKV was written to before the install
     * @param string $leftOut what mkvmerge left out, as {@see TracksLeftOut::between()} says it, or ''
     * @param string $note what a person is told of a whole MKV, or ''
     */
    public function __construct(
        public string $output,
        public ?int $sourceBytes,
        public ?int $outputBytes,
        public string $leftOut,
        public string $note = '',
    ) {}
}
