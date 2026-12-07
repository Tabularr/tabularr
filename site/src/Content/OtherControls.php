<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * The controls a help page names that `UiNames` cannot read from the app's code as a whole string,
 * so `tools/export-site-names.php` writes them into `site/data/app-names.json` and a page can mark
 * each one.
 *
 * A control of another app, such as a menu item of Plex, gives the app and where a person finds it.
 * A control of Tabularr that the code builds from parts, or that a file `UiNames` does not read
 * shows, gives that file and the words it holds, so `OtherControlsTest` fails when the control is
 * renamed and the help pages would name it by its old name.
 *
 * @phpstan-type Place array{app: string, where: string}|array{file: string, text: string}
 */
final class OtherControls
{
    /** @var array<string, Place> */
    public const array NAMES = [
        'Refresh Metadata' => ['app' => 'Plex', 'where' => 'the menu of a show or a movie'],
        'Fix Match' => ['app' => 'Plex', 'where' => 'the menu of a show or a movie'],
        'Upgrade Matching' => ['app' => 'Plex', 'where' => 'the Manage Library menu of a library'],
        'Show Legacy Agent during library set up' => ['app' => 'Plex', 'where' => 'the Library page of the server\'s settings'],
        'Add Provider' => ['app' => 'Plex', 'where' => 'the Metadata Agents page of the server\'s settings'],
        'Add Agent' => ['app' => 'Plex', 'where' => 'the Metadata Agents page of the server\'s settings'],
        'Primary metadata provider' => ['app' => 'Plex', 'where' => 'the dialog that Add Agent opens'],
        'Additional Providers' => ['app' => 'Plex', 'where' => 'the dialog that Add Agent opens'],
        'Refresh All Metadata' => ['app' => 'Plex', 'where' => 'the Manage Library menu of a library'],
        'Manage Library' => ['app' => 'Plex', 'where' => 'the menu of a library'],
        'Start Server' => ['file' => 'desktop/src/tray.rs', 'text' => '"Start Server"'],
        'Stop Server' => ['file' => 'desktop/src/tray.rs', 'text' => '"Stop Server"'],
        'Remove from Sonarr' => ['file' => 'src/MediaManager/MediaManagerUpdateOptionsResolver.php', 'text' => '\'Remove from\''],
        'Subs' => ['file' => 'web/assets/js/app/preview-modals.js', 'text' => ' Subs:</label>'],
        'Subtitle managers' => ['file' => 'src/Connections/Registry/ConnectionRole.php', 'text' => 'self::SubtitleManager => \'Subtitle manager\''],
        'Sonarr Connection' => ['file' => 'src/Web/Views/partials/settings/connections/connection-modal.php', 'text' => '<?= ViewEscape::escape($followsLabel) ?> Connection</label>'],
        'Radarr Connection' => ['file' => 'src/Web/Views/partials/settings/connections/connection-modal.php', 'text' => '<?= ViewEscape::escape($followsLabel) ?> Connection</label>'],
        'Verbose' => ['file' => 'src/Web/Presenters/LogThresholdOptions.php', 'text' => '\'label\' => ucfirst($threshold->value)'],
        'Notice' => ['file' => 'src/Web/Presenters/LogThresholdOptions.php', 'text' => '\'label\' => ucfirst($threshold->value)'],
        'Silent' => ['file' => 'src/Web/Presenters/LogThresholdOptions.php', 'text' => '\'label\' => ucfirst($threshold->value)'],
        'TMDB Details' => ['file' => 'src/MetadataProvider/Support/MetadataProviderColumnGroups.php', 'text' => '\'label\' => \'Details\''],
        'TVDB Details' => ['file' => 'src/MetadataProvider/Support/MetadataProviderColumnGroups.php', 'text' => '\'label\' => \'Details\''],
        'As Set in Bazarr' => ['file' => 'src/Web/Views/partials/settings/connections/connection-modal.php', 'text' => '$followsAsSet = \'As Set in \' . $followsService;'],
        'Set in Bazarr' => ['file' => 'src/Web/Views/partials/settings/triggers/wizard-modal.php', 'text' => '>Set in <?= ViewEscape::name($subtitleManager[\'name\']) ?></span></button>'],
        'Show in Ready to Switch' => ['file' => 'src/Web/Presenters/EpisodeOrderReviewRow.php', 'text' => '\'label\'   => \'Show in \' . $name'],
        'Show in Needs You' => ['file' => 'src/Web/Presenters/EpisodeOrderReviewRow.php', 'text' => '\'label\'   => \'Show in \' . $name'],
        'Show in Wrong Episodes' => ['file' => 'src/Web/Presenters/EpisodeOrderReviewRow.php', 'text' => ': \'Wrong Episodes\';'],
        'Show in Waiting for Episode Matching' => ['file' => 'src/Web/Presenters/EpisodeOrderReviewRow.php', 'text' => '$waiting ? \'Waiting for Episode Matching\''],
        'Add to Sonarr' => ['file' => 'src/Web/Views/partials/settings/triggers/wizard-modal.php', 'text' => '>Add to <?= ViewEscape::escape($appLabel) ?></button>'],
        'Add to Radarr' => ['file' => 'src/Web/Views/partials/settings/triggers/wizard-modal.php', 'text' => '>Add to <?= ViewEscape::escape($appLabel) ?></button>'],
        'Add to Lidarr' => ['file' => 'src/Web/Views/partials/settings/triggers/wizard-modal.php', 'text' => '>Add to <?= ViewEscape::escape($appLabel) ?></button>'],
        'Open tag settings in Sonarr' => ['file' => 'src/Web/Views/partials/tags/title-strip.php', 'text' => '\'Open tag settings in \' . ConnectionTypeCatalog::label('],
        'Open tag settings in Radarr' => ['file' => 'src/Web/Views/partials/tags/title-strip.php', 'text' => '\'Open tag settings in \' . ConnectionTypeCatalog::label('],
    ];
}
