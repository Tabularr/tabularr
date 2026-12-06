<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

/**
 * What a {@see ConnectionSignIn} needs to know about the dialog asking it.
 *
 * `$baseUrl` is the service's API address from the dialog's fields, or '' for a service signed
 * in to on the internet. `$webUrl` is the address the user's browser opens the service at.
 * `$returnUrl` is this app's page a sign-in on another site sends the browser back to, or '' when
 * the browser comes back to no page, as from the desktop window, which finishes the sign-in itself.
 * `$clientId` names this sign-in to the service, and stays the same from start to finish.
 */
final readonly class SignInRequest
{
    public function __construct(
        public string $type,
        public string $baseUrl,
        public string $webUrl,
        public string $returnUrl,
        public string $clientId,
        public string $product,
        public string $version,
    ) {}
}
