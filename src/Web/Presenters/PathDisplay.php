<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Config;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;

/**
 * The single authority for how a filesystem path is shown to a human.
 *
 * Paths are stored, queried and operated on in server form, which is what the media rows
 * contain, such as `/srv/library/media/Movies/X`. A user browsing from a machine that
 * mounts the same storage under a drive letter would rather read `Z:\Movies\X`, so
 * `ui.path_display` selects between the two and this class applies the choice. The rewrite
 * itself belongs to the configured mount map, through
 * {@see MountMapResolver::mapServerToClient()} over config.json
 * `path_mappings.client_mounts`, which is edited under Settings, Media Table, Client
 * Path Translation.
 *
 * It is display only. Nothing here may reach a value the app reads back, so `data-*`
 * attributes, form inputs, hx payloads, SQL, sort keys and filter terms all stay in server
 * form. A wrong display is cosmetic, while a translated value that reaches a file
 * operation targets the wrong path. A view calls this on the text and tooltips it emits
 * and on nothing else.
 *
 * Client output uses the configured filesystem's native separators, and matching and
 * navigation values remain canonical server paths.
 *
 * Separator presentation is not decided here. Every path this returns is finished by
 * {@see PathNormalizer::forDisplay()}, the app-wide rule for which slash a path is shown
 * with, and this class chooses only which path to show, server form or its client
 * translation. An app-host path, such as the log or database directory or a backup file,
 * is never mount-translated and does not come through here. A view renders those with
 * `$showHostPath`, which is `PathNormalizer::forDisplay()` on its own. See
 * `partials/_path-display.php`.
 *
 * It is request-scoped by construction, reading the setting through the `Config` it is
 * handed, which {@see \App\Config\Loading\ConfigSettingsHydrator} refreshes before each
 * request. Never memoize the resolved mode on a long-lived object, because under
 * FrankenPHP worker mode that pins every later request in that worker to the value the
 * setting had at boot.
 */
final class PathDisplay
{
    /** `ui.path_display` value selecting the client (mount-mapped) form. */
    private const string MODE_CLIENT = 'client';

    public function __construct(
        private readonly Config $config,
        private readonly MountMapResolver $mountMapResolver,
    ) {}

    /**
     * Renders one path in the user's configured form. Server mode, an unmapped path and a
     * deployment with no mappings all skip the translation, so a caller never asks which
     * case it is in. Every branch still lands on one separator style, which is why an
     * unchanged path passes through {@see PathNormalizer::forDisplay()} rather than
     * returning early.
     */
    public function display(string $path): string
    {
        if ($path === '') {
            return $path;
        }

        $shown = $this->isClientMode()
            ? $this->mountMapResolver->mapServerToClient($path)
            : $path;

        return PathNormalizer::forDisplay($shown);
    }

    /**
     * Whether paths are currently shown in client form. Exposed for the layout,
     * which publishes the mode to JS so the client-built surfaces (path-nav
     * breadcrumbs, the move/copy live preview) can mirror this decision.
     */
    public function isClientMode(): bool
    {
        return $this->config->settingString('ui.path_display') === self::MODE_CLIENT;
    }

    /**
     * The mount `$path` sits under, as `[client root, server mount root]`, or null when
     * client display is off or no configured mount covers the path.
     *
     * It exists for the breadcrumb builders, which cannot translate the path and split it.
     * Translating collapses several leading server segments, such as "/srv/library/media",
     * into one client prefix such as "Z:", which changes the crumb count, and each crumb
     * still has to carry its server path in `data-path` for navigation to work. Handing
     * them the boundary lets them render one crumb for the mount root and leave the rest of
     * the walk, and every `data-path`, in server form.
     *
     * The matching rule, a segment-aligned leading root where the longest mount wins, lives
     * in {@see \App\Config\Model\MountMap::serverMountFor()}. {@see display()} translates
     * by the same rule, so the breadcrumb and the path cells beside it agree on which mount
     * a path belongs to.
     *
     * @return array{0: string, 1: string}|null
     */
    public function clientMountFor(string $path): ?array
    {
        if (!$this->isClientMode()) {
            return null;
        }

        return $this->config->getMountMap()->serverMountFor($path);
    }

    /** Separator to place between client-form breadcrumb labels. */
    public function clientSeparator(): string
    {
        return $this->config->getMountMap()->clientFilesystem()->separator();
    }
}
