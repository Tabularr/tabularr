<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

/**
 * Why {@see MediaServerProviderSetup::add()} refused, where the caller acts on it, read with
 * `Result::getFailureReason()`.
 */
enum ProviderSetupFailure
{
    /**
     * The media server was asked to give the agent to a library before it refused, so which
     * libraries have Tabularr as their primary provider may have changed and is read again. A
     * refusal without this reason changed no library, so reading the server again would only wait
     * for it a second time.
     */
    case LibrariesChangedFirst;
}
