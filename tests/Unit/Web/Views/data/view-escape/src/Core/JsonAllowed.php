<?php

declare(strict_types=1);

namespace ViewEscapeFixture;

return static fn(mixed $value): string|false => json_encode($value);
