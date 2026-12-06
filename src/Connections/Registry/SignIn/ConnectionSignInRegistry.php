<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The sign-in of each connection type that offers one.
 *
 * @extends ConnectionPortRegistry<ConnectionSignIn>
 */
final class ConnectionSignInRegistry extends ConnectionPortRegistry
{
    /**
     * The sign-in each type that offers one shows in the connection dialog: its button, whether
     * its approval page sends the browser back, whether it needs the address first, and the site
     * whose page approves it.
     *
     * @return array<string, array{label: string, returns_here: bool, needs_address: bool, site: string}>
     */
    public function dialogChoices(): array
    {
        $choices = [];
        foreach ($this->types() as $type) {
            $signIn = $this->forType($type);
            if ($signIn !== null) {
                $choices[$type] = ['label' => $signIn->buttonLabel(), 'returns_here' => $signIn->returnsHere(), 'needs_address' => $signIn->needsAddress(), 'site' => $signIn->approvalSite()];
            }
        }

        return $choices;
    }
}
