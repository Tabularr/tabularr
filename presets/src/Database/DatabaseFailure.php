<?php

declare(strict_types=1);

namespace PresetSite\Database;

use RuntimeException;

/**
 * The database refused a statement or did not answer. The message holds the server's error number
 * and no value, because the server's own text names the values of the row it refused.
 */
final class DatabaseFailure extends RuntimeException {}
