<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Web\Http\Response;

/** Captures response bytes while preserving the stream callback's flush behavior. */
trait CapturesResponseBytes
{
    private function responseBytes(Response $response): string
    {
        $level = ob_get_level();
        ob_start();
        ob_start();
        try {
            $response->send();
            ob_end_flush();
            return (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
