<?php

declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

$escape = static fn(string $value): string => ViewEscape::escape(trim($value));
