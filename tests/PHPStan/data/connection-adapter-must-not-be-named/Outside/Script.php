<?php

declare(strict_types=1);

// Not flagged: the rule checks src/ only.

use App\Connections\Servarr\Updates\ServarrProcessor;

/** @var ServarrProcessor $processor */
echo get_class($processor);
