<?php

declare(strict_types=1);

namespace Tests\Support\Streams;

use Override;

/** Captures stream writes through the callback supplied as filter parameters. */
final class CapturingStreamFilter extends \php_user_filter
{
    /**
     * @param resource $in
     * @param resource $out
     * @param int $consumed
     */
    #[Override]
    public function filter(mixed $in, mixed $out, mixed &$consumed, bool $closing): int
    {
        if (!$this->params instanceof \Closure) {
            return PSFS_ERR_FATAL;
        }
        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
            ($this->params)($bucket->data);
        }
        return PSFS_PASS_ON;
    }
}
