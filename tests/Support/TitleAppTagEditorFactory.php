<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\ServarrDeepLink;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\TitleTagMappingExclusionRepository;
use App\MediaManager\MediaManagerDeepLinks;
use App\Web\Presenters\AppTagWarningPresenter;
use App\Web\Presenters\TitleAppTagEditor;
use App\Web\Query\AppTagWarningQuery;
use App\Web\Query\TitleAppTagEditorQuery;

/** Builds the editor's real database readers with remote writes replaced by recording gateways. */
final class TitleAppTagEditorFactory
{
    public static function create(MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $factory, ?ConnectionRegistry $connections = null): TitleAppTagEditor
    {
        $gateway = new RecordingRemoteTagGateway();
        $links = new ServarrDeepLink();

        return new TitleAppTagEditor(
            new TitleAppTagEditorQuery($main, $logger, $factory, new ResultHandler($logger)),
            new TagSyncSettingsRepository($main, $logger, $factory),
            new RemoteTagGatewayRegistry(array_fill_keys(['sonarr', 'radarr', 'lidarr', 'plex'], $gateway)),
            new TitleTagMappingExclusionRepository($main, $logger, $factory),
            new TitleTagOwedPushRepository($main, $logger, $factory),
            new AppTagWarningPresenter(new AppTagWarningQuery($main, $logger, $factory)),
            $connections ?? StubConnectionRegistry::withTypes('sonarr', 'radarr', 'lidarr', 'plex'),
            new MediaManagerDeepLinks(array_fill_keys($links->types(), $links)),
            new ResultHandler($logger),
        );
    }
}
