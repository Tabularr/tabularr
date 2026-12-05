<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\AppDataRoot;
use App\Config\Config;

/**
 * The port the running server serves, which is the one its rendered Caddyfile names.
 *
 * A person changes `server.port` in config.json, and the server moves to it only when a start or
 * a reload renders the Caddyfile again, so between the edit and the restart config.json names a
 * port nothing serves yet. Whatever asks this server on its own port, such as the live updates
 * Tabularr publishes to its hub, the probes that release idle workers' memory, and the rules that
 * recognize a browser on this computer and refuse a request to Tabularr's own port, reads the port
 * here. The file is read at each call, because a reload renders it again while the process runs,
 * and it is a few lines long. Without a Caddyfile, as under a development server that runs PHP's
 * own, or with one that names no port, the setting is the answer.
 */
final class ServedPort
{
    private function __construct() {}

    /** The port the server serves now, or `server.port` when no rendered Caddyfile names one. */
    public static function of(Config $config): int
    {
        return self::rendered() ?? $config->fileSettingInt('server.port');
    }

    /**
     * The port the Caddyfile rendered into this data root names, or null when there is none.
     *
     * Every installed Tabularr renders its Caddyfile there before its server starts, so the port
     * is one a server of this same install serves. A data root no server renders into, such as a
     * development data root or a copy of a database, has none, and then `server.port` holds only
     * the default, 7676, which is the port of a Tabularr installed on the same computer. What must
     * reach this install and no other, such as the hub Tabularr publishes its live updates to,
     * reads this rather than {@see self::of()}.
     */
    public static function rendered(): ?int
    {
        $rendered = @file_get_contents(AppDataRoot::caddyfilePath());

        return is_string($rendered) ? CaddyfileRenderer::servedPort($rendered) : null;
    }
}
