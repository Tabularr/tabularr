<?php

declare(strict_types=1);

/**
 * A `php -S` router that answers every request with a 302 to the `to` query parameter, for
 * {@see \Tests\Integration\Core\Http\HttpClientDestinationPolicyTest}.
 */

$to = $_GET['to'] ?? '';
header('Location: ' . (is_string($to) ? $to : ''), true, 302);
