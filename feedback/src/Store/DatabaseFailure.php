<?php

declare(strict_types=1);

namespace FeedbackSite\Store;

use RuntimeException;

/**
 * MariaDB refused or did not answer. The message names the error's number and nothing the statement held.
 */
final class DatabaseFailure extends RuntimeException {}
