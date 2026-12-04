<?php

declare(strict_types=1);

namespace ViewEscapeFixture;

return static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
