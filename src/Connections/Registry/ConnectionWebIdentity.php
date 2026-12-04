<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * Asks whether a Web URL answers as the kind of service the connection says it is.
 *
 * A type with no implementation gets the Unknown verdict with no message, because there is
 * nothing to compare an answer against.
 */
interface ConnectionWebIdentity extends ConnectionPort
{
    /**
     * @param string $type the connection's type, lowercase and trimmed
     * @param string $url the Web URL with no trailing slash, never empty
     * @return array{verdict: WebUrlIdentityVerdict, message: string}
     */
    public function check(string $type, string $url, #[\SensitiveParameter] string $apiKey): array;
}
