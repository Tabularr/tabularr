<?php

declare(strict_types=1);

namespace PresetSite;

use PresetSite\Http\WebRequest;
use Site\Http\Response;

/**
 * Answers a part of the site's paths.
 */
interface PageHandler
{
    public function answers(string $path): bool;

    public function handle(WebRequest $request): Response;
}
