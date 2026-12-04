<?php

declare(strict_types=1);

// Not flagged: the test allowlists this file.

namespace App\Listed;

use App\Connections\Servarr\Updates\ServarrProcessor;

final class Allowed
{
    public function __construct(private readonly ServarrProcessor $processor) {}
}
