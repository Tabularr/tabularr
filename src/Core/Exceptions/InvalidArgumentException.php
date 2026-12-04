<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * An invalid argument as this app's exception, apart from the SPL one.
 *
 * It is a programmer error in a pure helper, not a runtime condition a caller can act on. The
 * batch pipeline catches it as an {@see AbstractException}. No class in `src/` throws it.
 */
class InvalidArgumentException extends AbstractException {}
