<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * Whether a connection type's service takes an API key. Only a required key decides whether a
 * connection is usable, and only a type that takes none hides the dialog's key field.
 */
enum ApiKeyUse
{
    /** The service refuses a request without a key. */
    case Required;

    /** The service answers without a key, and checks one when it is set up to. */
    case Optional;

    /** The service has no keys at all. */
    case None;
}
