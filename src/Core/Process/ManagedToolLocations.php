<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Where a tool the app installed itself would be found.
 *
 * It is a port, declared here and implemented in `App\Tools\Provisioning`, because the
 * dependency points that way. `App\Core` is the foundation every domain builds on, so
 * `ToolLocator` cannot reach into the provisioning domain for the catalog without making
 * Core unusable without it. Core states the question and Tools answers it.
 *
 * The question is where the tool would be rather than whether it is there. Whether the file
 * exists and will execute is {@see ToolLocator}'s job, and it has a different failure mode:
 * a path that exists and a path that runs are not the same thing on either platform.
 */
interface ManagedToolLocations
{
    /**
     * The absolute path an app-installed copy of `$tool` would occupy, or null when the app
     * does not know how to install it.
     */
    public function pathFor(ExternalTool $tool): ?string;
}
