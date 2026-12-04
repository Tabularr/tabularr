<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The password sign-in of each connection type that offers one.
 *
 * @extends ConnectionPortRegistry<ConnectionPasswordSignIn>
 */
final class ConnectionPasswordSignInRegistry extends ConnectionPortRegistry {}
