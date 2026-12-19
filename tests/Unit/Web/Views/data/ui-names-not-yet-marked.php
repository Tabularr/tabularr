<?php

declare(strict_types=1);

/**
 * The texts written as plain text outside the views that still name a control, an option, a page,
 * or a task without its mark, by file. UiNamesAreMarkedTest lets each listed text pass until it is
 * written with its names between asterisks, and then asks that it leave the list, so the list only
 * shrinks. A new text marks its names from the start.
 */
return [
    'src/Auth/ApiCallSubject.php' => [
        'so give it a token from the API Tokens section of',
    ],
    'src/Backup/BackupService.php' => [
        'The backup folder cannot be written: %s%s No backup can be created until',
        'Run Optimize Databases to check the database. If the check fails, restore a backup',
        'This backup stopped before it finished, so it cannot be restored. Restore a backup whose status is Created.',
        'This backup failed, so it has no file to restore. Restore a backup whose status is Created.',
        'This row is not a finished backup, so it cannot be restored. Restore a backup whose status is Created.',
        'To restore without that backup, turn off Backup Before Restore in',
        ', because Restore would refuse it:',
    ],
    'src/Backup/BackupStaging.php' => [
        'this; use a backup made from the Backups page. Nothing was changed.',
    ],
    'src/Backup/ConfigRestoreSection.php' => [
        'page, then turn on the connection\'s Enabled switch.',
        'page, then turn on each connection\'s Enabled switch.',
    ],
    'src/Backup/LandingBackup.php' => [
        'Backup Before Restore is off.',
    ],
    'src/Backup/LibraryList/LibraryListExporter.php' => [
        'Library List Folder ready.',
    ],
    'src/Backup/LibraryList/LibraryListFolder.php' => [
        'The Library List Folder is inside a library, where a scan would list the exports as library files. Choose a folder outside every library.',
    ],
    'src/Backup/SettingsBundle/MachineBundleSection.php' => [
        'Network Access stays as configured here, because Tabularr is served over plain HTTP, so passwords from other networks would travel unencrypted.',
        'To open it anyway, choose Anywhere under',
        'Working File Location, which needs that Temp Folder',
    ],
    'src/Backup/SettingsBundle/SettingsBundleService.php' => [
        'The Mercure hub address and keys, the database and data folders, Reachable From, Allowed Host Names, and the Tabularr Metadata Provider.',
        'Nothing was imported. Import Notes says why.',
        'The Media Table opens on its default presets, because these last-used presets are not here:',
    ],
    'src/Backup/SupportExport/SupportLogExportService.php' => [
        '[No entries]',
    ],
    'src/Backup/WaitingRestoreHealthCheck.php' => [
        'Everything done until then is lost, because Backup Before Restore is off.',
    ],
    'src/Config/Automatic/AutomaticSettings.php' => [
        'because a larger cache did not make Folder View any faster',
        'Fit Windows Paths, because Tabularr runs on Windows',
        'Fit File Names, because Tabularr runs on %s',
    ],
    'src/Config/Cli/CliArgsParser.php' => [
        'Unknown option: --%s Run \'%s --help\' for usage.',
    ],
    'src/Config/Config.php' => [
        'set on the Scanning settings page',
    ],
    'src/Config/Loading/ConfigNormalizer.php' => [
        '{connection} holds {kinds}, so Media Type of {path} must be {kind}.',
    ],
    'src/Config/Model/NamingFormat.php' => [
        '{Series CleanTitleWithoutYear} {(Series Year)} - S{season:00}E{episode:00} - {Episode CleanTitle:90} {[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo VideoCodec]}{-Release Group}',
        '{Series CleanTitleWithoutYear} {(Series Year)} - S{season:00}E{episode:00} - {absolute:000} - {Episode CleanTitle:90} {[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{MediaInfo AudioLanguages}{[MediaInfo VideoDynamicRangeType]}[{Mediainfo VideoCodec }{MediaInfo VideoBitDepth}bit]{-Release Group}',
        '{Movie CleanTitle} {(Release Year)} {imdb-{ImdbId}} - {edition-{Edition Tags}} {[MediaInfo 3D]}{[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo VideoCodec]}{-Release Group}',
    ],
    'src/Config/SettingsRegistry.php' => [
        'derived per machine. Resolve it through App\\Config\\Automatic\\AutomaticSettings',
        'unregistered operational keys through Config::get*Setting() with an explicit default.',
    ],
    'src/Connections/Jellyfin/Clients/JellyfinFamilyApiClient.php' => [
        '/Episodes?',
        '/Refresh?',
        '/Tags?',
        '/Rating?userId=',
    ],
    'src/Connections/Jellyfin/JellyfinModule.php' => [
        'The "Display order" setting of a show, in the dialog that Edit metadata opens from the show\'s menu in Jellyfin. A library has no setting for it.',
        'The "Preferred download language" setting in a library\'s settings in Jellyfin. A show or a movie has the same setting in the Metadata Settings section of the dialog that Edit metadata opens.',
        'The "Country/Region" setting in a library\'s settings in Jellyfin. A show or a movie has the same setting in the Metadata Settings section of the dialog that Edit metadata opens.',
        'Jellyfin has no setting for it. It keeps a title\'s original name beside the translated one, as "Original title" in the dialog that Edit metadata opens.',
        'The "Display order" setting of a show, in the dialog that Edit Metadata opens from the show\'s menu in Emby. A library has no setting for it.',
        'The "Preferred metadata download language" setting in a library\'s settings in Emby. A show or a movie has the same setting in the Metadata Settings section at the end of the dialog that Edit Metadata opens.',
        'The "Certification country" setting in a library\'s settings in Emby. A show or a movie has a "Country" setting in the Metadata Settings section at the end of the dialog that Edit Metadata opens.',
    ],
    'src/Connections/Jellyfin/Services/JellyfinFamilySyncService.php' => [
        'library "%s": server sent no usable Date header — no incremental baseline this run.',
    ],
    'src/Connections/Jellyfin/SignIn/JellyfinQuickConnect.php' => [
        'Quick Connect is off on this Jellyfin server. Turn it on under Dashboard → General, or enter an API key.',
        'The Quick Connect code expired. Use Quick Connect again.',
        'Jellyfin has not approved the code yet. Enter it under Quick Connect in Jellyfin, then select Continue.',
    ],
    'src/Connections/Plex/PlexModule.php' => [
        'The "Agent" setting, in the Advanced section of a library\'s settings in Plex.',
        'The "Episode Ordering" setting, in the Advanced section of a library\'s settings in Plex. A show has the same setting in the Advanced section of its own settings.',
        'The "Language" setting in a library\'s settings in Plex, next to the library\'s name. A show or a movie has a "Metadata language" setting in the Advanced section of its own settings.',
        'The "Certification Country" setting, in the Advanced section of a library\'s settings in Plex.',
        'The "Use original titles" setting, in the Advanced section of a library\'s settings in Plex. A show or a movie has a "Use original title" setting in the Advanced section of its own settings.',
    ],
    'src/Connections/Plex/ProviderSetup/PlexProviderSetup.php' => [
        'first, or choose Replace Address here.',
        ', then use the Add to Plex button again.',
    ],
    'src/Connections/Plex/SignIn/PlexPinSignIn.php' => [
        'Plex has not confirmed the sign-in yet. Finish signing in on the Plex page, then select Continue.',
        'open Plex Web at app.plex.tv, select Settings, then Authorized Devices under your account, and remove',
    ],
    'src/Connections/Registry/ConnectionAvailabilityHealthCheck.php' => [
        'New Subtitles gets no provider or score for a subtitle',
        'downloads, and Delete and Blacklist and Ask',
    ],
    'src/Connections/Registry/ConnectionChange.php' => [
        'Open %s on the %s page of Settings, and turn on %s under %s.',
    ],
    'src/Connections/Registry/FolderWatchStatus.php' => [
        ', and Scan Requests covers only Tabularr\'s changes.',
        ', and Scan Requests is Off.',
    ],
    'src/Connections/Registry/KeptConnections.php' => [
        'Tabularr turned off %s, because %s now %s, and kept %s with %s data%s. Turn %s on or delete %s in Settings, on the Connections page.',
        'An earlier version of Tabularr stopped using %s without showing %s, so Tabularr brought %s back, turned off and with %s data%s. Turn %s on or delete %s in Settings, on the Connections page.',
        ', and Settings lists',
    ],
    'src/Connections/Registry/MediaServerSyncOption.php' => [
        'checks the file of each item on disk, which fills the File Exists and File Accessible columns of its File group. This takes longer.',
    ],
    'src/Connections/Servarr/Clients/SonarrManualImportClient.php' => [
        'Manual Import files read.',
    ],
    'src/Connections/Servarr/Models/ServarrTitleEditField.php' => [
        'Seasons added later are monitored when this is All seasons.',
        '%s keeps this %s in this folder. Move Title moves it.',
        'Edit Title Tags changes the tags %s keeps on this %s.',
    ],
    'src/Connections/Servarr/Resolution/LidarrArtistResolver.php' => [
        'Probe cap (%d) reached with candidates left; the next Scan & Update resumes where this one stopped.',
    ],
    'src/Connections/Servarr/Resolution/ServarrTitleResolver.php' => [
        'Scan & Update matches it by path, and a path mapping decides whether it can.',
    ],
    'src/Connections/Servarr/ServarrModule.php' => [
        'Sonarr 4 uses English. Sonarr 5 has a language for each series, which the Edit button on the series\' page changes.',
        'The "Movie Info Language" setting, in the Language section of',
        'The "Certification Country" setting, in the Options section of',
    ],
    'src/Connections/Servarr/Services/ServarrReleaseEditor.php' => [
        'No Sonarr or Radarr file match. Run Scan & Update to refresh file matches.',
        'The file match no longer fits its Sonarr or Radarr connection. Run Scan & Update to refresh file matches.',
        'The remote file no longer matches this path. Run Scan & Update to refresh file matches.',
    ],
    'src/Connections/Servarr/Services/ServarrSyncService.php' => [
        'Done. Total=%s Updated=%d Unchanged=%d Skipped=%d Failed=%s NotListed=%s Files=%d/%d matched',
    ],
    'src/Connections/Servarr/Services/ServarrTitleEdits.php' => [
        'Read the Edit Title form of %s %d from %s.',
        'Edit Title stopped a Save to %s that names an option it does not offer.',
        '%s accepted the Save and did not answer the read after it.',
        'Open Edit Title from the title in that folder.',
        'A %s title has no Edit Title.',
        'Edit Title does not change %s in %s.',
        'Read the Edit Title option lists.',
    ],
    'src/Connections/Servarr/Tags/ServarrRemoteTagGateway.php' => [
        '%s holds another %s under ID %d than the one %s read there, so the tag was not sent to it. Run Scan & Update to read %s again.',
        '%s holds other %s under %s of the IDs %s read there, so the tag was not sent to them. Run Scan & Update to read %s again.',
    ],
    'src/Connections/Servarr/Updates/ServarrProcessor.php' => [
        'Skipping *arr rescan; connection has Scan Requests set to Off.',
    ],
    'src/Connections/Servarr/Updates/ServarrTitleRemovalProcessor.php' => [
        '%s holds no MusicBrainz ID for Lidarr album %d, so it cannot tell which album Lidarr means by that ID, and nothing was removed. Run Scan & Update to read Lidarr again.',
        'Lidarr holds another album under ID %d than the one %s read there, so nothing was removed and the files stay in place. Run Scan & Update to read Lidarr again.',
    ],
    'src/Connections/Servarr/Updates/ServarrTrashUnmonitorProcessor.php' => [
        'has not been synced yet, so this file cannot be unmonitored. Run Scan & Update first.',
        'for this folder at the last sync, so this file cannot be unmonitored. Run Scan & Update, or trash it without unmonitoring.',
    ],
    'src/Connections/Tmdb/TmdbEpisodeMapper.php' => [
        'Absolute from Aired',
    ],
    'src/Core/AppAddress.php' => [
        'Tabularr Address must start with http:// or https:// and name a host.',
        'Tabularr Address takes no user name, query, or fragment.',
    ],
    'src/Core/Background/BackgroundSupervisor.php' => [
        'The background runner, pid %d, has been starting for %s and still runs, so no second runner starts. A start waits while Optimize Databases holds the database.',
        'The background runner, pid %d, has not checked in for %s, but it still runs, so no second runner starts. A runner cannot check in while Optimize Databases holds the database.',
    ],
    'src/Core/Database/DatabaseDamageHealthCheck.php' => [
        'runtime.db holds only what Tabularr can build again or do without, such as the Events page,',
        'which begins with an empty Events page and no task logs.',
    ],
    'src/Core/Database/DatabaseDamageWatch.php' => [
        'SQLite reported damage in %s: %s. Run Optimize Databases on the',
    ],
    'src/Core/Database/IdSequenceFloor.php' => [
        'A file of the database a kept Folder view was built from, which a restore never reads, because the restored change journal has a new token and the view is built again.',
        'A file of the database a kept Flat view order was built from, which a restore never reads, because the restored change journal has a new token and the order is built again.',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R100ShortenLongPathsHandle.php' => [
        'Renaming the source of the events Shorten Long Paths for Windows wrote under its former handle',
        'Renamed the event source of Shorten Long Paths for Windows.',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R101RenameFilesTaskHandle.php' => [
        'Renaming the source of the events Rename Files to Episode Order wrote under its former handle',
        'Renamed the event source of Rename Files to Episode Order.',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R103OrderReadsWithoutMarks.php' => [
        'Dropping the watch marks the Set Episode Order in Plex dialog no longer keeps',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R104NewSubtitleAlerts.php' => [
        'Keeping the kinds of alert each row of New Subtitles shows',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R110TemporaryEpisodeTitlesHandle.php' => [
        'Renaming the source of the events Rename Temporary Episode Titles wrote under its former handle',
        'Renamed the event source of Rename Temporary Episode Titles.',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R111KeptSpeechChecksMeetTheCrossingRule.php' => [
        'Could not have a New Subtitles row read again:',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R113NewSubtitlesReadAgainForTheirAudioCheck.php' => [
        'Reading every row of New Subtitles again for its check against the audio',
        'No kinds of alert are kept for New Subtitles.',
        'Could not take away the kinds of alert kept for New Subtitles:',
        'Every row of New Subtitles is read again for its check against the audio.',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R114KeptSpeechChecksMeetTodaysRules.php' => [
        'Have the New Subtitles rows of the kept checks against the audio read again',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R119SpeechReadOnTheClockFromZero.php' => [
        'Have the New Subtitles rows of checks against speech read far from 0 read again',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R120SpeechOfVideosWithoutTrackDelays.php' => [
        'Have the New Subtitles rows of checks against the speech of videos without track delays read again',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R68OwedTrackListings.php' => [
        'Keeping the videos whose subtitle tracks New Subtitles still lists',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R69PlexProviderCallers.php' => [
        'Keeping the requests of each connected Plex apart in Recent Requests',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R76MediaSubtitleRequests.php' => [
        'Keeping the requests New Subtitles sends a subtitle manager',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R79SubtitleContentFactsLanguage.php' => [
        'Keeping the language each subtitle\'s text reads as for the New Subtitles page',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R80SubtitleContentFindings.php' => [
        'Keeping what each check of a subtitle found for the New Subtitles page',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R81TvdbTaskHandle.php' => [
        'Renaming the source of the events Get Latest from TVDB wrote under its former handle',
        'Renamed the event source of Get Latest from TVDB.',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R83ScanOwedTitleReads.php' => [
        'Recording the titles Read Missing MediaInfo changed for the next Library Scan',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R84SubtitleDownloadAsks.php' => [
        'Recording the subtitles the New Subtitles page asks the background to read',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R85TableChangeCounts.php' => [
        'Counting the writes to the runtime tables Metadata Matches counts',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R88EpisodeOrderReads.php' => [
        'Keeping what the Set Episode Order in Plex dialog read from Plex',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R89TrackEditLeftStates.php' => [
        'Remembering how Edit Tracks left a file that its presets would change at every run',
        'Could not create the table of the tracks Edit Tracks left:',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R94KeptFolderViews.php' => [
        'Keeping the counts of Folder views across the writes of a scan',
        'Could not create the tables of the kept Folder views:',
        'The tables of the kept Folder views are ready.',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R97KeptFolderViewReads.php' => [
        'Remembering the Folder views a page read, so a task run builds them as it starts',
        'Could not create the table of the Folder views a page read:',
        'The table of the Folder views a page read is ready.',
    ],
    'src/Core/Database/Migration/RuntimeSteps/R98KeptFlatOrders.php' => [
        'Keeping the order of a Flat view, so each block of it reads its files by position',
        'Could not create the tables of the kept Flat view orders:',
        'The tables of the kept Flat view orders are ready.',
    ],
    'src/Core/Database/Migration/SchemaMigrator.php' => [
        'Migration step to v%d (%s) failed: %s Database left at v%d.',
    ],
    'src/Core/Database/Migration/Steps/V115TrackRecipeVersionTwo.php' => [
        'Moving Edit Tracks presets to version 2 track recipes',
        'Could not migrate Edit Tracks presets:',
        'Edit Tracks presets use version 2 track recipes.',
        'Edit Tracks preset "',
    ],
    'src/Core/Database/Migration/Steps/V116DefaultTrackNumber.php' => [
        'Moving Default track in Edit Tracks presets to Track number',
        'Could not migrate Edit Tracks presets:',
        'Edit Tracks presets pick the default track by number.',
        'Edit Tracks preset "',
    ],
    'src/Core/Database/Migration/Steps/V122RescanStageLabels.php' => [
        'Renaming the stored stage labels that said Update media managers or Update media servers',
    ],
    'src/Core/Database/Migration/Steps/V136FilterPresetConfigObject.php' => [
        'Storing each filter preset as its rules and its default Filter context',
        'Rewrote %d filter presets to hold their rules and default Filter context.',
        'Filter presets store their default Filter context.',
    ],
    'src/Core/Database/Migration/Steps/V137LongNamesOption.php' => [
        'Storing the Long names choice of Rename Files in Media Manager in place of its checkbox',
        'Rename Files in Media Manager stores the Long names choice.',
    ],
    'src/Core/Database/Migration/Steps/V145SameTrackRules.php' => [
        'Marking the filter and title tag rules that shared one track as Same',
        'Could not begin the Same track migration:',
        'Could not commit the Same track migration:',
        'Rules that shared one track are Same rules.',
        'Could not prepare the Same track migration:',
    ],
    'src/Core/Database/Migration/Steps/V156FilterClearSettings.php' => [
        'Replacing the Clear Filters settings with the jump rules',
        'Replaced the Clear Filters settings with the jump rules, %d row changes.',
        'The Clear Filters settings follow the jump rules.',
        'Could not prepare the Clear Filters migration:',
        'Could not migrate the Clear Filters settings:',
        'Migrated the Clear Filters settings.',
    ],
    'src/Core/Database/Migration/Steps/V160MediaTableSettings.php' => [
        'Moving the Media Table settings to their own name',
        'Moved the Media Table settings to their own name, %d row changes.',
        'The Media Table settings carry its name.',
        'Could not prepare the Media Table settings migration:',
        'Could not move the Media Table settings:',
        'Moved the Media Table settings.',
    ],
    'src/Core/Database/Migration/Steps/V169RetiredMediaTableSettings.php' => [
        'Deleting the stored rows of the retired Media Table rendering settings',
        'Could not prepare the delete of the retired Media Table settings:',
        'Could not delete the retired Media Table settings:',
        'Retired Media Table settings deleted.',
    ],
    'src/Core/Database/Migration/Steps/V190MetadataProviderHidden.php' => [
        'Recording titles a person hid from Metadata Matches',
    ],
    'src/Core/Database/Migration/Steps/V193ParallelTasksAutomatic.php' => [
        'Making Max Parallel Workers an Automatic setting',
        'Max Parallel Workers was set to %s and is now Automatic. Set it again on the Tasks settings page to keep %s.',
        'Max Parallel Workers moved to config.json as Automatic.',
    ],
    'src/Core/Database/Migration/Steps/V196MovedTitlePairs.php' => [
        '%d title(s) whose files are all gone carry the folder name and ID of a title at another folder. Metadata Matches offers each pair on Moved Titles.',
    ],
    'src/Core/Database/Migration/Steps/V200AskConnectionsToRescan.php' => [
        'Joining the two rescan tasks and the two rescan options into Ask Connections to Rescan',
    ],
    'src/Core/Database/Migration/Steps/V204TriggerConnection.php' => [
        'Recording which connection a trigger Setup made is for',
        'Triggers Setup made name their connection.',
    ],
    'src/Core/Database/Migration/Steps/V215MediaManagerCollection.php' => [
        'Could not store the order of Collection:',
    ],
    'src/Core/Database/Migration/Steps/V235TaskLabels.php' => [
        'Default - System:',
    ],
    'src/Core/Database/Migration/Steps/V243NfoFilledTags.php' => [
        'Recording the tags Write NFO Files adds to files somebody else wrote',
    ],
    'src/Core/Database/Migration/Steps/V245FolderRowStyle.php' => [
        'Turning Dim Folder Rows into Folder Row Style',
        'Turned Dim Folder Rows into Folder Row Style, %d row changes.',
        'Could not prepare the Folder Row Style migration:',
    ],
    'src/Core/Database/Migration/Steps/V252PostersView.php' => [
        'Storing the choices of the Media Table\'s Posters view, which was called Titles, under its new name',
        'The Posters view keeps the choices of the Titles view.',
    ],
    'src/Core/Database/Migration/Steps/V254TaskCatalogNames.php' => [
        '%s schedule(s) and trigger(s) of Add Locking Tags tagged streaming services too, and each has a twin under Add Streaming Service Tags. A twin trigger starts off, with a new URL.',
        'had the Add Release Group Tags switch off when this task was Add Locking Tags, and the task Add Release Group Tags always adds release group tags in Sonarr and Radarr.',
    ],
    'src/Core/Database/Migration/Steps/V255NewSubtitleStates.php' => [
        'The columns of the New Subtitles states are ensured.',
    ],
    'src/Core/Database/Migration/Steps/V262TagRowsThatAddNoGroups.php' => [
        '%s schedule(s) and trigger(s) of Add Release Group Tags ran with that switch off before the update, so they are off now, and each row says why.',
        '%s schedule(s) and trigger(s) of Add Release Group Tags have no run from before the update that says whether that switch was off, so they are left as they are.',
    ],
    'src/Core/Database/Migration/Steps/V274TvdbTaskName.php' => [
        'Naming the presets and triggers Tabularr stored after Get Latest from TVDB, which was Get Latest from TheTVDB',
        'The names Tabularr stored follow the label of Get Latest from TVDB.',
    ],
    'src/Core/Database/Migration/Steps/V275ColumnTemplatesLeaveTitle.php' => [
        'Taking the Title column out of the unchanged column presets saved from a template',
        'Could not begin taking the Title column out of the column presets:',
        'Could not commit taking the Title column out of the column presets:',
        'out the Title column, because the Filename column already names the title and the templates now leave it out.',
        'Save a column preset without the Title column',
    ],
    'src/Core/Database/Migration/Steps/V278DetailedMediaInfo.php' => [
        'Indexing the files that wait for their Detailed MediaInfo',
        'MediaInfo Parse Speed was Standard and is replaced by Detailed MediaInfo, which now reads each file fast during a scan and in detail afterwards.',
        'To read every file in detail during the scan again, set Detailed MediaInfo to During the Scan on the Scanning settings page.',
        'The files that wait for their Detailed MediaInfo are indexed.',
    ],
    'src/Core/Database/Migration/Steps/V279TableChangeCounts.php' => [
        'Counting the writes to the tables Metadata Matches counts',
    ],
    'src/Core/Database/Migration/Steps/V281OtherNamesInTitleGroup.php' => [
        'Moving the Other Names column of TMDB and TVDB to their Title groups',
        'Other Names moved to the Title groups.',
    ],
    'src/Core/Database/Migration/Steps/V283DetailedMediaInfoAutomatic.php' => [
        'Making Automatic the choice of Detailed MediaInfo',
        'Could not prepare the move of Detailed MediaInfo to Automatic:',
        'Could not move Detailed MediaInfo to Automatic:',
        'Detailed MediaInfo moved from After a Fast Scan to Automatic.',
    ],
    'src/Core/Database/Migration/Steps/V291MatchesCountIndexes.php' => [
        'Adding the indexes the counts of Metadata Matches read',
        'Could not commit the Metadata Matches count indexes:',
        'Metadata Matches count indexes made.',
    ],
    'src/Core/Database/Migration/Steps/V292MediaChangeJournal.php' => [
        'Writing down the files that change, so a Folder view counts only what changed',
    ],
    'src/Core/Database/Migration/Steps/V293MatchesFetchedIndex.php' => [
        'Adding the index of the fetched provider records that the counts of Metadata Matches read',
    ],
    'src/Core/Database/Migration/Steps/V295MediaInfoGeneralJournal.php' => [
        'Writing down the files whose general MediaInfo changes, so a Folder view that reads it counts only what changed',
    ],
    'src/Core/Database/Migration/Steps/V297MediaInfoTrackJournal.php' => [
        'Writing down the files whose video, audio, or text tracks change, so a Folder view that reads them counts only what changed',
    ],
    'src/Core/Database/Migration/Steps/V299FileNameSearchIndex.php' => [
        'Indexing the file names for the search of the Media Table',
        'The file names are indexed for the search of the Media Table.',
    ],
    'src/Core/Database/Migration/Steps/V302ShortenLongPaths.php' => [
        'Naming what Tabularr stored after Shorten Long Paths for Windows, and keeping the names it shortens',
        'The names Tabularr stored follow Shorten Long Paths for Windows.',
    ],
    'src/Core/Database/Migration/Steps/V303RenameFilesTaskName.php' => [
        'Naming the presets and triggers Tabularr stored after Rename Files to Episode Order, which was Rename to Episode Order',
        'The names Tabularr stored follow the label of Rename Files to Episode Order.',
    ],
    'src/Core/Database/Migration/Steps/V304ShortenTitleFloor.php' => [
        'Giving a saved run of Shorten Long Paths for Windows the new fewest characters of a title',
        'A saved run of Shorten Long Paths for Windows that held the old default keeps 12 characters of a title.',
    ],
    'src/Core/Database/Migration/Steps/V305SubtitleLanguagesKeepDefault.php' => [
        'Taking und out of a saved run of Remove Subtitles in Other Languages that held the old default',
        'A saved run of Remove Subtitles in Other Languages that held the old default keeps English and Multiple languages.',
    ],
    'src/Core/Database/Migration/Steps/V306AudioLanguagesKeepDefault.php' => [
        'Taking und out of a saved run of Remove Audio in Other Languages that held the old default',
        'A saved run of Remove Audio in Other Languages that held the old default keeps English and Multiple languages.',
    ],
    'src/Core/Database/Migration/Steps/V307TmdbOwnAbsoluteName.php' => [
        'Absolute from Aired',
        'Naming Tabularr\'s own TMDB Absolute order Absolute from Aired',
        'Rename TMDB\'s own Absolute order',
        'Tabularr\'s own TMDB Absolute order is named Absolute from Aired.',
    ],
    'src/Core/Database/Migration/Steps/V308ProviderIdSearchIndexes.php' => [
        'Adding the indexes of the provider records by the IDs they name, which a search of Metadata Matches by an ID reads',
    ],
    'src/Core/Database/Migration/Steps/V310EpisodeOrderGroupRules.php' => [
        'Grouping every series again by the episode orders of every provider and what every media server shows, and naming the presets and triggers Tabularr stored after the two lock tasks and Set Episode Order, which now name Media Servers',
    ],
    'src/Core/Database/Migration/Steps/V313TemplateCopiesTakeTheirFixes.php' => [
        'column|Audio Review',
        'column|Encoding Details',
        'column|Folder Review',
        'column|HDR and Color',
        'column|Library Links',
        'column|Metadata Compare',
        'column|Quality Review',
        'column|Release Details',
        'column|Storage Review',
        'column|Subtitle Review',
        'column|Tabularr Metadata Provider',
        'filter|DTS-HD Audio',
        'filter|Lossless Audio',
        'filter|Sidecar Subtitles',
        'Episodes with a File',
    ],
    'src/Core/Database/Migration/Steps/V314TemplateCopiesTakeTheSecondFixes.php' => [
        'column|Library Links',
        'column|Media Tracks',
        'column|Metadata Compare',
        'column|Video Tracks',
    ],
    'src/Core/Database/Migration/Steps/V315TemplateCopiesTakeTheThirdFixes.php' => [
        'column|Media Tracks',
        'column|Audio Tracks',
        'column|Subtitle Tracks',
        'column|Track Titles',
        'column|Video Tracks',
        'filter|AAC Video',
    ],
    'src/Core/Database/Migration/Steps/V316TemporaryEpisodeTitlesTaskName.php' => [
        'Naming the presets and triggers Tabularr named after Rename Temporary Episode Names after Rename Temporary Episode Titles',
        'Could not prepare a rename of the presets and triggers of Rename Temporary Episode Titles:',
    ],
    'src/Core/Database/Migration/Steps/V318MediaTracksCopiesShowFormats.php' => [
        'Shows each file\'s audio tracks with their titles, codecs, channels, languages, and Default and Forced flags, for a screen too narrow for Media Tracks.',
        'Shows each file\'s audio tracks with their titles, formats, channels, languages, and Default and Forced flags, for a screen too narrow for Media Tracks.',
    ],
    'src/Core/Database/Migration/Steps/V329SearchMatchDatesLeaveTheTitle.php' => [
        '%d titles that hold a release date a search match gave are merged again by the next scan or by Prune History and Logs.',
    ],
    'src/Core/Database/Migration/Steps/V331TitleMergeAndHistory.php' => [
        'Could not begin the Title History transaction:',
        'Could not commit the Title History:',
        'Could not create the Title History:',
        'Could not cancel Keep as One Title:',
    ],
    'src/Core/Database/Migration/Steps/V333ColumnWidthsLeftToAuto.php' => [
        'Leaving the column widths of the unchanged column presets saved from their templates to Auto',
        'Could not begin leaving the widths of the saved column presets to Auto:',
        'Could not commit the Auto widths of the saved column presets:',
        'A column preset saved from its template sets its columns to Auto as the template does, because nobody changed it.',
        'column presets saved from their templates set their columns to Auto as the templates do, because nobody changed them.',
        'Left the widths of the unchanged column presets to Auto.',
    ],
    'src/Core/Database/Migration/Steps/V343FinishedOutputValues.php' => [
        'Giving the Finished Output setting the value the Auto-accept Output setting had',
        'Move the Auto-accept Output setting to Finished Output',
        'The Auto-accept Output setting is the Finished Output setting.',
    ],
    'src/Core/Database/Migration/Steps/V348GeneratedNamesAndOptionVersions.php' => [
        'Write .plexmatch Files',
        'Remove .plexmatch Files',
    ],
    'src/Core/Database/Migration/Steps/V352TrackAndStarterCopiesFollowTheirTemplate.php' => [
        'Edit Tracks preset',
        'Edit Tracks presets',
        'Auto Tagging rule',
        'Auto Tagging rules',
        'Read the Edit Tracks presets',
        'Read the Auto Tagging rules',
    ],
    'src/Core/Database/Migration/Steps/V354TitleHistoryStart.php' => [
        'Recording when the Title History began',
        'Could not create the start of the Title History:',
        'The Title History needs no start.',
        'Could not record the start of the Title History:',
        'The Title History records when it began.',
    ],
    'src/Core/Database/Migration/Steps/V357JobMessageIsFailureCount.php' => [
        '/^Finished with [\\d,]+ error\\(s\\) \\(.*\\)\\.$/',
    ],
    'src/Core/Database/Migration/Steps/V83StagedOutputs.php' => [
        'Adding staged_outputs so a live run can hold its output for Accept or Reject',
    ],
    'src/Core/Database/Schema/SchemaDdlOperations.php' => [
        '[SchemaMigrator] Created covering index',
        '[SchemaMigrator] Failed to prepare the sqlite_master probe for',
        '[SchemaMigrator] Failed to prepare the',
    ],
    'src/Core/Diagnostics/HostFirewall.php' => [
        '/^Status: active\\s*$/m',
        '/^Default: (allow|deny|reject) \\(incoming\\)/m',
    ],
    'src/Core/Diagnostics/Kernel32ProcessTable.php' => [
        'typedef void *HANDLE; typedef struct { uint16_t Length; uint16_t MaximumLength; uint16_t *Buffer; } UNICODE_STRING; int32_t NtQueryInformationProcess(HANDLE ProcessHandle, int32_t ProcessInformationClass, void *ProcessInformation, uint32_t ProcessInformationLength, uint32_t *ReturnLength);',
    ],
    'src/Core/Diagnostics/PortConflictReport.php' => [
        '- Open that copy instead of this one.',
        '- Close the program that uses the port.',
        '- Close that program.',
        '- Close those programs.',
    ],
    'src/Core/Files/FileSystemFailureWords.php' => [
        '\\. It is a second name of that file, and Clean Up Tabularr Data removes it\\.$/su',
        ', which Clean Up Tabularr Data removes.',
    ],
    'src/Core/Files/FileTransfer.php' => [
        'so nothing was copied. To clear the attribute, open the file\'s Properties in File Explorer and uncheck Read-only on the General tab,',
        'The staging name %s stayed after the copy took the name %s (%s). It is a second name of that file, and Clean Up Tabularr Data removes it.',
    ],
    'src/Core/Files/LongNamePolicy.php' => [
        'the Long Name Handling option of this task',
    ],
    'src/Core/Files/OutputTempPathProvider.php' => [
        'Working File Location is Custom Folder, and Temp Folder is empty. Choose a Temp Folder in',
        ', or set Working File Location back to Beside the File.',
    ],
    'src/Core/Files/WritePolicy.php' => [
        'Library Access is read only. Change it in',
    ],
    'src/Core/Health/TrashSizeHealthCheck.php' => [
        'Could not check the size of the Trash folder',
        'its last measurement of the Trash folder',
        'all of the Trash folder at its last measurement',
        'the Trash folder is larger than your warning size',
        'Tabularr has not measured the Trash folder yet, so it does not know whether the Trash folder is larger than your warning size.',
        'The Clean Up Tabularr Data task measures it on its schedule, and Measure Now in the Storage section measures it at once.',
    ],
    'src/Core/Lifecycle/ContainerData.php' => [
        'Open a terminal with the >_ button at the bottom right of Docker Desktop\'s window, choose Enable if Docker Desktop asks, and run the two commands below,',
        'Then start a new container from the Run button on Docker Desktop\'s Images page, and under Optional settings type',
        '# Replace what mounts',
    ],
    'src/Core/Lifecycle/ServiceFolderAdvice.php' => [
        'Run Setup again and choose Reinstall (repair), which gives the service\'s account access',
        'Run Setup again and choose Reinstall (repair) to let the Windows service',
    ],
    'src/Core/Logging/BootErrorHealthCheck.php' => [
        '. Read them on the Status page, then clear the record.',
    ],
    'src/Core/Logging/JobChildLog.php' => [
        '[TaskLogCapture] Later lines from the child processes are left out of this log, because they passed its size limit. The task\'s log file keeps them, unless Write to Log File was off for the run.',
    ],
    'src/Core/Logging/LogCategory.php' => [
        'A Result names its category.',
    ],
    'src/Core/Logging/TaskLogCapture.php' => [
        '[TaskLogCapture] Previous file scope was force-closed (unbalanced beginFileScope).',
    ],
    'src/Core/Models/LogLevel.php' => [
        'A Result factory takes a level.',
    ],
    'src/Core/Models/Result.php' => [
        'Every answer is a Result.',
        'Nullable Result value does not match its declared object class.',
        'Result::getValue() called on a failure Result ("',
    ],
    'src/Core/Net/UrlRedactor.php' => [
        '~(?:(?<![a-z0-9_-])|(?<=\\\\[nrt]))((?:Authorization["\']?[ \\t]*:[ \\t]*["\']?(?:Bearer|Basic|Token)[ \\t]+|(?:X-Api-Key|X-(?:Plex|Emby|MediaBrowser)-Token)["\']?[ \\t]*:[ \\t]*["\']?))(?!\\[redacted\\])[^\\s,;"\'\\\\]+~i',
    ],
    'src/Core/Process/ExternalTool.php' => [
        'The language an undetermined audio track speaks is heard, so Set Languages of Undetermined Audio Tracks can confirm it.',
    ],
    'src/Core/Process/ToolAvailability.php' => [
        'Customu{00A0}Executableu{00A0}Paths.',
    ],
    'src/Core/Process/UnreadInput.php' => [
        '/Error during demuxing: .+/',
    ],
    'src/Core/Utils/PathReachability.php' => [
        'Choose Allow there, then Check Again.',
        'Its share may be asleep or not answering. Check Again once it is up.',
        'or run Setup again and choose',
        'Or run Setup again and choose',
        'to Server, or plug the disk in.',
    ],
    'src/Core/Utils/ResultHandler.php' => [
        'The base constructor takes it, and Result::log() needs it.',
    ],
    'src/Core/Utils/SettingsPath.php' => [
        'The one way Tabularr writes the name of a Settings page, so no line ends at "Settings →".',
    ],
    'src/Core/Utils/Win32PathError.php' => [
        'typedef struct { uint16_t Length; uint16_t MaximumLength; void *Buffer; } UNICODE_STRING;',
        'typedef struct { uint32_t Length; void *RootDirectory; UNICODE_STRING *ObjectName; uint32_t Attributes;',
    ],
    'src/Library/Cleanup/LibraryDataPurger.php' => [
        'Remove Empty Titles keeps %s that hold tags or choices a person made.',
    ],
    'src/Library/Cleanup/TrashFileMover.php' => [
        'Trash only handles files in Movie, Series, and Music libraries, and this file is in a work folder: %s',
        'Trash only handles Movie, Series, and Music paths, and the library path "%s" is set to',
    ],
    'src/Library/Extensions/ExtensionGroupUsageFinder.php' => [
        'Exclude Extensions under Indexing Scope',
        'Exclude Extensions under Metadata Enrichment',
        'Only These Extensions under Indexing Scope',
        'Only These Extensions under Metadata Enrichment',
        'Auto Tagging rules that name the group found.',
    ],
    'src/Library/Extensions/OpeningRules/OpeningChoice.php' => [
        'A browser fallback must be Preview or Edit Subtitles.',
        'Choose an app for One of Your Apps.',
    ],
    'src/Library/FileUse/FileUseCause.php' => [
        'waiting for Detailed MediaInfo',
    ],
    'src/Library/FileUse/MediaCompletenessInspector.php' => [
        '/Duration: (\\d+):(\\d{2}):(\\d{2}(?:\\.\\d+)?), start: (-?\\d+(?:\\.\\d+)?)/',
        'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File',
    ],
    'src/Library/FileUse/Probes/MtimeRecencyProbe.php' => [
        'Edit Subtitles read %s, modified %d s ago, so its task compares it with that read in place of the wait.',
    ],
    'src/Library/Health/LibrariesKeptAsideHealthCheck.php' => [
        'The libraries in config.json would have taken %s indexed files%s out of the Media Table, so Tabularr kept the libraries its database held.',
    ],
    'src/Library/Health/MissingLibraryRootHealthCheck.php' => [
        'in the Security tab of the folder\'s properties.',
        ', such as \\\\server\\share\\Movies, or run Setup again and',
    ],
    'src/Library/Health/OwedRefreshHealthCheck.php' => [
        'page says what each refresh is for, with a Run button that starts it',
        'and a Dismiss button for a refresh whose data you do not need.',
    ],
    'src/Library/Health/RefusedScanHealthCheck.php' => [
        'raise Bulk Delete Guard on',
        'scan your libraries yourself, and raise Bulk Delete Guard on',
    ],
    'src/Library/Health/SeriesFilesAtTitleDepthHealthCheck.php' => [
        'Could not check where the Series paths keep their episode files',
        'a Series path holds episode files where its series folders belong',
        'Tabularr makes a title of each folder where a Series path keeps its series, so an episode file that sits there',
    ],
    'src/Library/Health/TitleFoldersHoldTitlesHealthCheck.php' => [
        'page and add the folder under Title Folder Exceptions.',
        'page and add each folder under Title Folder Exceptions.',
        'When every folder of a path reads this way, change the path\'s Title Folders setting instead.',
    ],
    'src/Library/Libraries/Location/MediaLocationMover.php' => [
        '%s also holds %s of other libraries, such as %s. Change each library\'s location on its own, or use Change Location for All Libraries.',
    ],
    'src/Library/RecentChanges/RecentChangesOutcome.php' => [
        'the next Library Scan reads it again',
        'the next Library Scan reads them again',
    ],
    'src/Library/RecentChanges/RecentChangesSync.php' => [
        '%s saved %s of the %s items it holds again, so the scan reads none of its changes and leaves them to Get Recent Changes from Managers and Servers.',
        'The recent changes of %s name %s outside the scanned folders, so this scan reads none of %s and keeps the saved position of the changes, and Get Recent Changes from Managers and Servers reads them.',
    ],
    'src/Library/Rename/FilenameTemplateTokenTable.php' => [
        'Custom Format prints one named format.',
        'Original title when stored.',
    ],
    'src/Library/Rename/RenameRuleEngine.php' => [
        'With uses %s and Find has %s. Remove the extra ones from With.',
    ],
    'src/Library/Scanner/FileNameIndexPause.php' => [
        'The index of the file names was built in %s s, and the search of the Media Table reads it again.',
    ],
    'src/Library/Scanner/MercureRowUpdatePublisher.php' => [
        'Suppressed %d row mutation(s) (no Media Table).',
        'Suppressed %d scanning badge(s) (no Media Table).',
    ],
    'src/Library/Scanner/ScanEnrichmentRunner.php' => [
        'Force mediainfo: Processed=%d Refreshed=%d Skipped=%d Failed=%d Gone=%d',
        'Read MediaInfo in Library Scans is off, so this scan read no MediaInfo, and %s found or changed %s for Read Missing MediaInfo or a later scan.',
        'MediaInfo populate: Processed=%d Refreshed=%d Skipped=%d Failed=%d Gone=%d',
    ],
    'src/Library/Scanner/ScanOutcomeSentence.php' => [
        ', so the next Deep Scan & Update checks',
        'raise Bulk Delete Guard in',
    ],
    'src/Library/Scanner/ScanOwedTitleReads.php' => [
        'Reading %s from the media managers and the media servers, because Read Missing MediaInfo changed them after the scan that found them.',
    ],
    'src/Library/Scanner/ScannedFilePipeline.php' => [
        'raise Bulk Delete Guard in',
        'New file insert transaction failed:',
        'New file added:',
        'Scan write phases completed. Total=%s FastPath=%d SlowPath=%d New=%d Renamed=%d Moved=%d Relinked=%d Changed=%d Missing=%d',
    ],
    'src/Library/Services/LibrariesAndConnectionsImport.php' => [
        'The Bulk Delete Guard is off.',
    ],
    'src/Library/Services/LibrariesAndConnectionsStart.php' => [
        'The libraries in config.json would have taken %s out of the Media Table, so Tabularr kept the libraries its database held. config.json as it was is in %s.',
    ],
    'src/Library/Services/LiveFileRegistrar.php' => [
        'Not registered, an output that waits in Staged Files:',
    ],
    'src/Library/Services/ProcessedFileLineageService.php' => [
        'New file does not exist: %s',
    ],
    'src/Library/TitleTags/Sync/TagFilter.php' => [
        'has an unsupported Name operator.',
        'needs a Name value.',
        'needs a nonnegative Titles count.',
    ],
    'src/Library/TitleTags/Sync/TagLinkService.php' => [
        'Choose Pull or Both Ways.',
        '%s has no tag named %s. Choose Both Ways to create it there.',
        'Choose links and Pull or Both Ways.',
    ],
    'src/Library/TitleTags/Sync/TagReviewService.php' => [
        'The connection is not on Review.',
    ],
    'src/Library/TitleTags/Sync/TagSyncSettingsService.php' => [
        'Choose Off, Review, or Automatic for the mode.',
        'Choose Pull or Both Ways for the direction.',
        'Choose All, All Except, or Only Matching for the tags.',
        'Choose Archive, Keep, or Delete for a tag deleted in the linked connection.',
        'Choose either Random or Follow Group for each appearance setting.',
    ],
    'src/Library/TitleTags/TagSets/TagSetImporter.php' => [
        'is a tag here. Choose Use Yours or Rename for it.',
    ],
    'src/Library/TitleTags/TitleAppTagEditService.php' => [
        'Made the tag %s for the connection tag Save created.',
    ],
    'src/Library/TitleTags/TitleTagFileScope.php' => [
        'Tabularr has no extension group named %s. The Extension Groups section of the Scanning settings page lists the groups, such as @video and @audio.',
    ],
    'src/Library/TitleTags/TitleTagPolicyService.php' => [
        'Choose Keep Both Files to upload it under a new name.',
    ],
    'src/Library/TitleTags/TitleTagRepository.php' => [
        'Media Panel visibility saved.',
    ],
    'src/Library/TitleTags/TitleTagRuleService.php' => [
        'The rule "%s" waits for Sync Title Tags. %s',
        'Auto Tagging rule',
        'Auto Tagging rules',
        'Choose a title and an Auto Tagging rule.',
        'The Auto Tagging rule no longer exists.',
        '%s is on. The next Sync Title Tags run applies it.',
    ],
    'src/Library/TitleTags/TitleTagService.php' => [
        'Choose a color, icon, or Media Panel change.',
    ],
    'src/MediaInfo/Database/MediaInfoRepository.php' => [
        'SELECT /* bulk-read-allow: one id per file whose MediaInfo read timed out, read by Scan & Update */ mf.id FROM media_files mf',
    ],
    'src/MediaInfo/DetailedMediaInfoMode.php' => [
        'new files, it reads the Detailed MediaInfo of each one right away. When it finds more, it reads them fast so they appear sooner, and Tabularr reads the Detailed MediaInfo in the background, newest files first.',
        'A scan reads the Detailed MediaInfo of each file itself, which can make the scan',
    ],
    'src/MediaInfo/History/MediaInfoHistory.php' => [
        'MediaInfo History keeps none (0 days).',
    ],
    'src/MediaInfo/Models/MediaInfoVideo.php' => [
        'colour_range_Source',
        'colour_description_present_Source',
        'colour_primaries_Source',
        'transfer_characteristics_Source',
        'matrix_coefficients_Source',
    ],
    'src/MediaInfo/Parsing/MediaInfoFieldNames.php' => [
        'colour_range_Source',
        'colour_description_present_Source',
        'colour_primaries_Source',
        'transfer_characteristics_Source',
        'matrix_coefficients_Source',
    ],
    'src/MediaInfo/Services/MediaInfoService.php' => [
        'MediaInfo timed out again on %s, so the file stays marked as unreadable. The next Scan & Update reads it once more, and a plain scan skips it until the file changes.',
        'It is read again when the file changes, once by each Scan & Update, or by Re-read MediaInfo.',
        'It is read again when the file changes, or by Re-read MediaInfo.',
        'Detailed MediaInfo reads finished.',
        'MediaInfo could not be started, so no Detailed MediaInfo was read:',
        'MediaInfo could not read the Detailed MediaInfo of',
        'MediaInfo did not read the Detailed MediaInfo of',
        'It is read again when the file changes, or when Read Detailed MediaInfo is run on it.',
        'MediaInfo output missing General track for media_file_id=',
    ],
    'src/MediaInfo/Services/MediaInfoSyncRunner.php' => [
        'Elapsed=%.2fs Throughput=%.2f files/s Workers=%s',
    ],
    'src/MediaInfo/Services/StatisticsWriterReader.php' => [
        'Until it is installed, Tabularr cannot tell which program wrote the statistics tags of an MKV file, so the Bitrate column and Find Low Bitrate for Resolution read such a file by its overall bitrate.',
    ],
    'src/MediaInfo/VideoBitrate.php' => [
        'The bitrate Tabularr reads for a video track, which the Bitrate column shows.',
    ],
    'src/MediaInfo/Worker/MediaInfoReadPace.php' => [
        'which is the most that Automatic allows on this computer',
    ],
    'src/MediaManager/MediaManagerOwedReads.php' => [
        'Read %s title(s) %d times without their media manager listing every file, so they are no longer read on each scan. A change their media manager reports, or Scan & Update, reads them again: %s.',
    ],
    'src/MediaManager/MediaManagerReleases.php' => [
        'No Sonarr or Radarr file match. Run Scan & Update to refresh file matches.',
    ],
    'src/MediaManager/MediaManagerTitleEditService.php' => [
        'No title, so no Edit Title connections.',
        'Listed the Edit Title connections of title %d.',
        '%s has no Edit Title.',
        'Resolved the Edit Title target.',
        'The Edit Title satellite update transaction failed.',
        'The Edit Title tag mirror transaction failed.',
    ],
    'src/MediaManager/MediaManagerUpdateOptionsResolver.php' => [
        'Remove from Media Manager',
    ],
    'src/MediaManager/Repositories/MediaManagerTitleRepository.php' => [
        'No connection holds the title for Edit Title.',
        'Found the Edit Title row.',
        'Read the connections holding the title for Edit Title.',
    ],
    'src/MediaManager/SeriesTypes/SeriesTypes.php' => [
        'Sonarr does not find the series at this folder. Run Scan & Update on the folder, or check the path mappings of the Sonarr connection.',
    ],
    'src/MediaManager/TrashUnmonitorCoordinator.php' => [
        'is gone, disabled, or has Scan Requests set to Off, so',
    ],
    'src/MediaProcessing/Audio/Processors/AudioProcessor.php' => [
        'Creating padded audio for Track',
    ],
    'src/MediaProcessing/Conversion/DurationToleranceValidator.php' => [
        'Duration mismatch after remux. Original=%.3f s Output=%.3f s Diff=%.3f s Allowed=%.3f s',
    ],
    'src/MediaProcessing/Loudness/LoudnessMeter.php' => [
        'astats=measure_perchannel=none:measure_overall=Number_of_samples,',
        '/Audio: [^,]+, \\d+ Hz, (mono|stereo|[0-9.]+(?:\\(side\\))?)[,\\s]/',
    ],
    'src/MediaProcessing/Pipeline/Models/TaskRunFile.php' => [
        'rather than from the first output. Run this task with Finished Output set to Install.',
    ],
    'src/MediaProcessing/Pipeline/Services/FileInstaller.php' => [
        'The output could not be held for Staged Files:',
        'New file waiting in Staged Files:',
    ],
    'src/MediaProcessing/Pipeline/Services/HardLinkGuard.php' => [
        'Skipping "%s": it has %d hard links, and Hard-Linked Files is set to Skip.',
        'The hard-linked file was skipped, because Hard-Linked Files is set to Skip.',
    ],
    'src/MediaProcessing/Pipeline/Services/Mp4TrackDefaults.php' => [
        'An MP4 cannot hold this edit, because it needs a Default %s track. Turn on Convert Unsupported Videos to MKV to edit it.',
    ],
    'src/MediaProcessing/Pipeline/Services/TrackEditOutputVerifier.php' => [
        'Track edit output stream %d did not retain the requested Default flag; the original is preserved.',
    ],
    'src/MediaProcessing/Subtitles/Analysis/AssSubtitleAnalyzer.php' => [
        'Layer Found in line',
        'Actor Found in line',
        'Margins Found in line',
        'Effect Found in line',
    ],
    'src/MediaProcessing/Subtitles/Checks/EmbeddedTrackChecks.php' => [
        'New subtitles are not listed while List New Subtitles is off.',
    ],
    'src/MediaProcessing/Subtitles/Checks/ExistingSubtitlesListed.php' => [
        'No new subtitle of %s is listed, because the New Subtitles page lists every one of them already or the settings above leave them out.',
        '%s of %s %s listed on the New Subtitles page.',
    ],
    'src/MediaProcessing/Subtitles/Checks/SubtitleCheckRepository.php' => [
        'Read the new subtitles of the files Edit Subtitles shows',
        'Read the libraries for New Subtitles',
        'Read the name of a library for New Subtitles',
    ],
    'src/MediaProcessing/Subtitles/Checks/SubtitleChecks.php' => [
        'New subtitles are not listed while List New Subtitles is off.',
        'Languages to List and List Subtitles with No Language leave the subtitle\'s language off the page.',
    ],
    'src/MediaProcessing/Subtitles/Cleaning/CleanPreview.php' => [
        'The cue holds a string from Strings to Keep.',
        'The cue holds a string from Strings to Remove.',
    ],
    'src/MediaProcessing/Subtitles/Downloads/SubtitleDownloadRepository.php' => [
        'Read the subtitle downloads of New Subtitles rows',
        'Read the subtitle hashes of New Subtitles rows',
    ],
    'src/MediaProcessing/Subtitles/Downloads/SubtitleManagerRequestRepository.php' => [
        'Read the newest request of New Subtitles rows',
    ],
    'src/MediaProcessing/Subtitles/Downloads/SubtitleManagerRequestRunner.php' => [
        'deleted the subtitle, keeps it from being downloaded again, and saved another one at its name, which New Subtitles lists in its place.',
        'deleted the subtitle, keeps it from being downloaded again, and searches for another one, which New Subtitles lists when',
        'on the Connections page of Settings, and try again once it is available.',
    ],
    'src/MediaProcessing/Subtitles/Embedding/BlankSubtitleFormat.php' => [
        'Dialogue: 0,0:00:00.00,0:00:03.00,Default,,0,0,0,,{\\alpha&HFF&}',
    ],
    'src/MediaProcessing/Subtitles/Facts/EmbeddedTrackCueFacts.php' => [
        'New Subtitles could not read the tracks of',
        'New Subtitles could not read track',
    ],
    'src/MediaProcessing/Subtitles/Facts/SubtitleComparison.php' => [
        'Basic Sync opens with that speed',
        'Basic Sync opens with that offset filled in,',
    ],
    'src/MediaProcessing/Subtitles/Facts/SubtitleComparisonService.php' => [
        'New Subtitles could not read',
        'New Subtitles could not extract the subtitles of',
    ],
    'src/MediaProcessing/Subtitles/Facts/SubtitleContentCheck.php' => [
        'when Repair Text Errors and Subtitle Cleaning are on.',
    ],
    'src/MediaProcessing/Subtitles/Facts/SubtitleContentFactsService.php' => [
        'New Subtitles could not read',
        'New Subtitles found',
    ],
    'src/MediaProcessing/Subtitles/Facts/SubtitleTimingFit.php' => [
        'in Basic Sync changes that.',
    ],
    'src/MediaProcessing/Subtitles/Fixing/FixReason.php' => [
        'corrected the text of the cue or removed it, as Clean Subtitle Files does',
    ],
    'src/MediaProcessing/Subtitles/FixingPlugins/UnBreakLines.php' => [
        '[-] Episode breaks',
    ],
    'src/MediaProcessing/Subtitles/Inventory/WaitingSubtitleFile.php' => [
        'This SRT file waits in Staged Files, so only the Edit step changes it before you accept it.',
    ],
    'src/MediaProcessing/Subtitles/Ocr/OcrRepairs.php' => [
        '/(?<=\\b[Aa]m\\h)1(?=[?!.,]|$)|(?<![\\p{L}\\p{N},.])1(?=\\h(?:am|was|have|had|will|can|think|know|mean|just|don\'t|didn\'t)\\b)/mu',
    ],
    'src/MediaProcessing/Subtitles/Speech/SpeechCheckSetting.php' => [
        'A subtitle is checked when you click Check Against Audio or Sync to Audio.',
    ],
    'src/MediaProcessing/Subtitles/Speech/SpeechCheckStore.php' => [
        '/* bulk-read-allow: one row for each key asked for, a page of New Subtitles at most */',
    ],
    'src/MediaProcessing/Subtitles/Speech/SpeechCheckWords.php' => [
        '. It moved no line, and you can still move the lines yourself with Basic Sync.',
        'Sync to Audio leaves lines less than a quarter of a second early as they are.',
    ],
    'src/MediaProcessing/Subtitles/SubtitlesWorkflow.php' => [
        'Could not fix the subtitle track Track',
    ],
    'src/MediaProcessing/Subtitles/Timing/SubtitleRetimer.php' => [
        'Basic Sync reads SRT, WebVTT, ASS, and SSA subtitles only.',
    ],
    'src/MediaProcessing/Subtitles/Timing/SubtitleSyncChange.php' => [
        'The speed is not one Basic Sync knows.',
    ],
    'src/MediaServer/EpisodeOrders/EpisodeOrderPlan.php' => [
        'The Choose Episodes button on the series\' card under Episode Matching opens such files.',
    ],
    'src/MediaServer/EpisodeOrders/EpisodeOrderPlanner.php' => [
        'Tabularr set its order on another media server than the one at this address now, as the server\'s own ID says. Undo works once that server answers here again. When it will not come back, Forget Earlier Server in',
    ],
    'src/MediaServer/EpisodeOrders/EpisodeOrderRunner.php' => [
        'Set Episode Order in Media Servers, before the change',
        'may show some files as the wrong episode until Write .plexmatch Files runs again',
    ],
    'src/MediaServer/EpisodeOrders/OrderTargetRepository.php' => [
        'on the Connections page of Settings, so Tabularr can fetch the list.',
    ],
    'src/MediaServer/Health/MediaServerNoMatchHealthCheck.php' => [
        'page and uncheck the server under Media Servers.',
    ],
    'src/MediaServer/MetadataLocks/LockText.php' => [
        'Run Get Latest from All',
    ],
    'src/MediaServer/NfoReads/NfoReadDuty.php' => [
        'No media server was asked to read the NFO files of %s, because another task held the series for a day: %s Refresh the series in each server to have it read them.',
    ],
    'src/MediaServer/Notify/MediaServerNotifyOptionsResolver.php' => [
        'Work folder files are in no media server library, so there is nothing to update.',
        'No media server that is set up in Tabularr is chosen under Media Servers in the settings of',
        'Every media server chosen under Media Servers in the settings of this selection\'s library path',
        'None of the media servers chosen under Media Servers in the settings of this selection\'s library path',
    ],
    'src/MediaServer/Plexmatch/PlexmatchRun.php' => [
        'Its .plexmatch by Tabularr is still there. Remove .plexmatch Files takes it away.',
        'Watch history was saved, and Restore Watch History puts it back after that.',
        'The watch history is saved, and Restore Watch History puts it back after that.',
        'The watch history is saved, and Restore Watch History puts it back.',
        '%s no line for want of a sure episode in this order. Compare, on the Order tab, is where you say which it is.',
    ],
    'src/MediaServer/Plexmatch/PlexmatchText.php' => [
        '# Written by Tabularr. Changes made here are kept, and Tabularr then leaves the file alone.',
    ],
    'src/MediaServer/Plexmatch/PlexmatchWatchHistory.php' => [
        'Restore Watch History puts it back.',
    ],
    'src/MediaServer/ProviderSetup/ProviderPrimaryWords.php' => [
        'Until the library is moved back, chosen posters and the IMDb, TMDB, and TVDB IDs are gone, the same series in another library shows no watched marks, and Restore Watch History has to wait.',
        'no longer has Tabularr as its primary provider, so Restore Watch History can run.',
        'Tabularr stands above Plex Movie in this agent, so the text that Tabularr sends replaces Plex\'s in this library. Nothing else changes.',
        'Tabularr stands above Plex Series in this agent, so the text that Tabularr sends, and the still images of episodes, replace Plex\'s in this library. Nothing else changes.',
    ],
    'src/MediaServer/SeriesWriters/SeriesWriters.php' => [
        'Write .plexmatch Files',
        'Remove .plexmatch Files',
    ],
    'src/MediaServer/Support/MediaServerOverlapDiagnostic.php' => [
        'no library path has this connection checked under Media Servers in',
    ],
    'src/MediaServer/Sync/MediaServerOwedReads.php' => [
        '%s scanned the library holding "%s" %d times and did not list %s changed %s. Scan & Update reads %s.',
        'Scan & Update reads',
        '%s gave no answer for %s changed %s of "%s" in %d days, so the wait ended. Scan & Update reads %s.',
    ],
    'src/MediaServer/WatchHistory/PutBack/WatchPutBackService.php' => [
        ', and Restore Watch History with Clear Marks Not in the Save puts it back once that server answers again.',
    ],
    'src/MediaServer/WatchHistory/WatchHistoryServers.php' => [
        'from its database, and the Events page says why.',
    ],
    'src/MediaTable/Fields/CalculatedFieldCatalog.php' => [
        'Entries with a File',
        'Size Deviation from Title %',
    ],
    'src/MediaTable/Fields/MediaTableMetadata.php' => [
        'Episodes with Files',
    ],
    'src/MediaTable/Presets/ColumnPresetCheck.php' => [
        'is Auto.',
    ],
    'src/MediaTable/Presets/FilterRuleCheck.php' => [
        'is not an Also Show choice this version knows.',
        'Only When takes at most',
    ],
    'src/MediaTable/Presets/ImportedPresetCheck.php' => [
        'This file is not a Media Table preset.',
    ],
    'src/MetadataProvider/MetadataProviderExpiry.php' => [
        'Deleted %s waiting in Metadata Matches since more than %d days ago, to be searched again.',
    ],
    'src/MetadataProvider/MetadataProviderGoneMatches.php' => [
        'Use Search Match to choose another.',
    ],
    'src/MetadataProvider/MetadataProviderSyncStats.php' => [
        'Episodes: %d series, %d in Aired for want of their order, %d failed.',
    ],
    'src/MetadataProvider/MetadataProviderTitleSync.php' => [
        'A plain scan does not ask for it again, but Scan & Update does.',
        '%s answered %d title(s) with a failure %d times, so they are no longer owed. Scan & Update asks for them again.',
        'The next Deep Scan & Update checks the titles it did not reach.',
    ],
    'src/MetadataProvider/Repositories/MetadataProviderMatchRepository.php' => [
        'Metadata Matches read.',
    ],
    'src/MetadataProvider/SearchMatchHolds.php' => [
        'Confirm it in Metadata Matches, in the Edit menu of the title\'s right-click menu, and run the task again',
        '. Confirm it in Metadata Matches, in the Edit menu of the title\'s right-click menu.',
    ],
    'src/Nfo/OtherWriters/NfoOtherWriterText.php' => [
        '%s saves NFO files in %s. Its file replaces Tabularr\'s, which then leaves it alone. Clear Nfo under Metadata savers of %s there.',
    ],
    'src/Nfo/Writing/NfoMark.php' => [
        '<!-- Written by Tabularr installation',
        '<!-- Written by Tabularr, which writes it again while nobody changes it.',
    ],
    'src/Realtime/Mercure/MercurePublisher.php' => [
        'Suppressed add_remove_many (no Media Table).',
        'Suppressed row mutation (no Media Table).',
    ],
    'src/Scheduling/AutomaticScheduleInterval.php' => [
        'Automatic intervals are available for Scan & Update system schedules.',
    ],
    'src/Scheduling/DatabaseOptimizeExpediter.php' => [
        'There is no Optimize Databases schedule to bring forward yet.',
        'The Optimize Databases schedule is disabled.',
        'A schema upgrade left %s free inside the database, so Optimize Databases is',
    ],
    'src/Scheduling/DetailedMediaInfoScheduleSkips.php' => [
        'Skipped because Detailed MediaInfo is set to',
        'Skipped because no file waits for its Detailed MediaInfo.',
        'Skipped because every file that waits for its Detailed MediaInfo is on %s, which %s not answer.',
    ],
    'src/Scheduling/Models/SystemScheduleGroup.php' => [
        'Routine housekeeping. Maintenance prunes database rows and log archives; Clean Up Tabularr Data deletes files; Optimize Databases vacuums every SQLite file once a week.',
    ],
    'src/Scheduling/ScheduleZoneRealigner.php' => [
        'The new Timezone could not be read:',
    ],
    'src/Scheduling/SchedulingDuty.php' => [
        '"%s": %s Next due %s UTC.',
    ],
    'src/Tasks/AudioTracks/AbstractAddAudioTrackTask.php' => [
        'The main audio track is in a format the task does not make its track from, such as AAC for Add AC3 Track from DTS or TrueHD.',
        'no audio track is marked Default, so Tabularr took the first of',
    ],
    'src/Tasks/Batch/DetailedMediaInfoCheck.php' => [
        'This task cannot act on this file yet, because its Detailed MediaInfo is still being read. Try again later.',
        'This task cannot act on this file yet, because its Detailed MediaInfo is still being read. The schedule takes the file on its next run.',
        'This task needs the Detailed MediaInfo of this file. Run the task Read Detailed MediaInfo on the file, or set Detailed MediaInfo to Automatic on the Scanning page in Settings.',
        'This task needs the Detailed MediaInfo of this file, and the last read of it failed. Run the task Read Detailed MediaInfo on the file.',
        'This task needs the Detailed MediaInfo of this file, and reading it failed',
        'Tabularr could not tell whether this file still waits for its Detailed MediaInfo',
    ],
    'src/Tasks/Batch/Models/ReportUnit.php' => [
        'What #[Task(reportUnit: …)] declares.',
    ],
    'src/Tasks/Batch/Processors/AbstractBatchProcessor.php' => [
        'was not written down, so Undo does not put it back.',
        'in Staged Files.',
    ],
    'src/Tasks/Batch/Processors/BatchRunReporter.php' => [
        'Starting File(s) Scan:',
        'Include Paths:',
        'Exclude Paths:',
        'Include Extensions:',
        'Ignore Errors: true',
        'Skip Hidden: false',
    ],
    'src/Tasks/Batch/Processors/OutputFileReconciler.php' => [
        'declared a Move output that does not exist on disk: %s',
        'declared a Move output but the source file has no media_file_id',
        'declared a Trash output but the source file has no media_file_id',
    ],
    'src/Tasks/Batch/Results/FileReport.php' => [
        'Output is waiting in Staged Files',
        'The output of %s is waiting in Staged Files, so accept or reject it first',
    ],
    'src/Tasks/Batch/Results/FileUseCheckReport.php' => [
        '%s found the file in use. It is one of the checks of Skip Files in Use, set at %s.',
    ],
    'src/Tasks/Batch/Results/ProcessOutcome.php' => [
        'What processItem() returns inside its Result.',
    ],
    'src/Tasks/Cli/CliTaskRunner.php' => [
        'run.php --list List all available tasks',
        'run.php --help Show this help',
        'run.php --version Show the Tabularr version',
        '--dry-run Show what would change and change nothing.',
    ],
    'src/Tasks/Contracts/Schedulable.php' => [
        'it needs choices that only its own dialog or page gives, such as the copies picked on the Trash page or the columns of a table',
    ],
    'src/Tasks/Execution/BatchTaskAdapter.php' => [
        'This task needs a path. Add one under Target Paths.',
    ],
    'src/Tasks/Execution/EditDryRunOptions.php' => [
        'is not a dry run, so it has no Edit Options.',
        'Run Task does not start',
        ', so its dry run has no Edit Options.',
    ],
    'src/Tasks/Execution/EditorAdjustment.php' => [
        'This file no longer waits in Staged Files, because it was accepted or rejected.',
        'Read what Edit Tracks opens on.',
    ],
    'src/Tasks/Execution/FoundFilesOffer.php' => [
        'is checked. Check one under Would Change to run it for real.',
    ],
    'src/Tasks/Execution/History/TaskFileHistoryRepository.php' => [
        'Files that wait for their Detailed MediaInfo read.',
        'Files that wait for their Detailed MediaInfo counted.',
    ],
    'src/Tasks/Execution/ItemsAdjustment.php' => [
        'This file no longer waits in Staged Files, because it was accepted or rejected.',
        ', so they cannot be chosen here. Run Again with Other Options runs it again.',
    ],
    'src/Tasks/Execution/Models/MasterOptions.php' => [
        'The subtitle and audio tracks a task extracts to work on are deleted as each file finishes. When this is off, they stay in the temp folder for troubleshooting until Clean Up Tabularr Data removes them.',
        'The connections that cover the titles this run changes are asked to rescan them, when their Scan Requests choice permits Tabularr\'s changes.',
        'After the rescan, the files this run changed are renamed to the names Sonarr or Radarr suggests, in a Rename Files in Media Manager run of their own. It runs only when Ask Connections to Rescan is on.',
        'The run is written to its log file in the logs folder. When this is off, its warnings and errors stay out of Tabularr\'s log too, and only Task Monitor and',
    ],
    'src/Tasks/Execution/Models/SubtitleCleaningTaskOption.php' => [
        'Cues that credit the people or the company that made, translated, or timed the subtitle are removed, such as Subtitles by followed by a name. A subtitle from a disc or a streaming service holds such credits as well.',
    ],
    'src/Tasks/Execution/Models/TaskEffect.php' => [
        'Changes the files it is given and keeps a way back, the original in the trash, an undo, or a restore in File History.',
    ],
    'src/Tasks/Execution/Models/TaskRunSummary.php' => [
        'waits for its Detailed MediaInfo. The row of the file in this run says what to do.',
        'wait for their Detailed MediaInfo. The row of each file in this run says what to do.',
    ],
    'src/Tasks/Execution/StagedRerun.php' => [
        'The output that waits in Staged Files goes to the trash once this run has a new output for its file, and stays when the run fails, is stopped, or skips the file.',
        'Each output that waits in Staged Files goes to the trash once this run has a new output for its file, and stays when the run fails, is stopped, or skips the file.',
        'This file no longer waits in Staged Files, because it was accepted or rejected.',
        'These files no longer wait in Staged Files, because they were accepted or rejected.',
        'Run Again with Other Options runs one task, and the chosen files wait for',
        'Run Task does not start',
    ],
    'src/Tasks/Execution/Support/TaskRunEventRecorder.php' => [
        'Get Recent Changes from Managers and Servers started this run after a connection reported a change.',
    ],
    'src/Tasks/Execution/TaskHandler.php' => [
        'Edit Tracks requires at least one preset when no explicit plan is supplied.',
        'Edit Tracks launch planner is unavailable.',
    ],
    'src/Tasks/Execution/TaskLifecycleService.php' => [
        'Run for Real on the files a dry run found is not available.',
        'has no files that wait for their Detailed MediaInfo.',
        'Requested files no longer match the saved track-edit plan. Open Edit Tracks to create a new plan.',
        'Tabularr planned these files before their Detailed MediaInfo was read, so run Edit Tracks on them again.',
        'Did not stop process %d for task run #%d, because Tabularr could not confirm that it is the task\'s worker. The run stops when its worker sees the cancellation, or when Cancel is pressed again.',
    ],
    'src/Tasks/Execution/TaskOptionSchemaCheck.php' => [
        ': is required but the Run Task panel skips it',
        ': the Run Task panel skips it, so it needs a default',
    ],
    'src/Tasks/Execution/TaskPresetTransfer.php' => [
        'Preset JSON read.',
        'The track recipe does not fit Edit Tracks:',
    ],
    'src/Tasks/Execution/TaskRegistry.php' => [
        'Every title takes its details again from the sources Tabularr already holds, in the order of Metadata Priority on the',
        'Queued Auto Tagging rules are applied, then every enabled tag mapping is pushed and pulled against Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, which adds and removes tags on both sides. Unknown metadata never removes a tag.',
        'Fetch Tags from Connections',
        'Get Latest from All',
        'Empty Titles purges the titles that hold no file, and Albums Without Audio or Video purges the albums whose files hold no audio or video. None purges a library, a path, or the orphaned files.',
        'Every subtitle that waits on the New Subtitles page and matches its filters is marked as checked. The page starts this task when Mark as Checked takes more subtitles than it marks at once.',
        'The filters of the New Subtitles page whose waiting subtitles are marked, as the page\'s query string. Mark as Checked on the page fills it.',
        'Each subtitle listed on the New Subtitles page is read once, newest first, so the page shows its alerts as soon as it is opened and its Alerts filter finds it. The run pauses while a library scan runs.',
        'The requests of the New Subtitles page to send, by their numbers. Delete and Blacklist and Ask Bazarr to Sync fill it.',
        'The trash copies chosen with Delete on the Trash page are deleted for good, and their records say so. A copy whose trash folder does not answer stays with its record.',
        'The library database is copied with SQLite\'s VACUUM INTO, checked for damage, and compressed unless Compress Backups is off on the',
        'page. The oldest backups beyond the Retention Count are then deleted. The run history and caches in runtime.db are left out.',
        'Each backup that Tabularr made before an update changed the database is compressed in the backup folder, unless Compress Backups is off on the',
        'Each series by its ID, with the order it is to follow. The Set Episode Order dialog fills it in.',
        'The series whose watch history is saved and put back, by ID, when only some of them can have their marks moved. Empty means every series. The Set Episode Order dialog fills it in.',
        'After a rename to an episode order, or a Set Episode Order in Media Servers run that stopped partway, what people watched is put back on the files it was saved from.',
        'Each series by its ID. The Set Episode Order dialog fills it in.',
        'Files a stopped task left in the trash are recorded, so Trash lists them and Restore can put them back. A title Delete Title did not finish gets its files put back.',
        'Files in the trash that no record names are listed, so Trash can show them. A run can record them, so Restore can put them back, or delete them.',
        'List Only names each file in the log and changes nothing. Record in Trash lists them in Trash. Delete removes them for good.',
        'The media table\'s rows are saved as a CSV file, with the columns, filter, and sort the table shows, and the Task Monitor offers the file for download.',
        'The media table view to export, as the table\'s query string. Run Task fills it from the Media Table.',
        'The view\'s filter, sort, and columns in words, which Run Task fills in and the Task Monitor shows as the Table View. The export reads only the Table View.',
        'The keywords, companies, ratings, and official lists that a TMDB or TVDB connection kept while its Details to Keep was Detailed are deleted a range of titles at a time. Everything else the connection fetched stays.',
    ],
    'src/Tasks/Execution/TimelineAdjustment.php' => [
        'cannot be adjusted here. Run Again with Other Options runs it again.',
        'No run of Split Multi-Episode Files has left cuts to choose from for this file yet. Run the task on it, and a file it skips because nothing confirms a cut opens here.',
        'This file no longer waits in Staged Files, because it was accepted or rejected.',
    ],
    'src/Tasks/Extraction/AbstractTrackExtractionTask.php' => [
        'The files are left out of the Media Table and of scans while Skip Hidden Paths is on.',
    ],
    'src/Tasks/Facts/ReleaseSamples.php' => [
        'Whether a video is a release\'s sample, by the rule Remove Release Leftover Files moves samples to the trash by.',
    ],
    'src/Tasks/Housekeeping/MediaInfoHistoryPruner.php' => [
        'MediaInfo History pruned.',
    ],
    'src/Tasks/Jobs/FirstScanHold.php' => [
        'Skipped a scheduled run of %s, because the first scan of %s has not started. A scheduled scan waits until you press Start First Scan on the Media Table or on the Libraries page in Settings.',
        'No scan was queued, because the first scan of %s has not started. Start it on the Media Table or on the Libraries page in Settings.',
    ],
    'src/Tasks/Jobs/ReviewSource.php' => [
        'Reviewed when the Health alert was dismissed',
    ],
    'src/Tasks/Jobs/TaskHistorySearch.php' => [
        'Started manually by Scan Libraries',
        'Started manually by Read Detailed MediaInfo and Run Again',
        'Started automatically by Get Recent Changes from Managers and Servers',
    ],
    'src/Tasks/Plans/RenamePlan.php' => [
        'Direct edits apply only in Edit mode.',
    ],
    'src/Tasks/Scripts/ScriptTaskInspector.php' => [
        'The #[Task] attribute of',
        'carries no #[Task] attribute.',
        'declares fileHistoryRestores, and only a built-in task records the track properties that File History writes back',
    ],
    'src/Tasks/Staging/StagedDecisionReport.php' => [
        'Rejected in Staged Files, and skipped on later runs',
    ],
    'src/Tasks/Staging/StagedOutputDecisions.php' => [
        'Rejected %s of %s. The rest stay in Staged Files: %s',
    ],
    'src/Tasks/Staging/StagedOutputHolder.php' => [
        'Staged %s output file(s) for %s. Accept or reject them in Staged Files.',
        'The install of staged output %d did not finish, so it waits in Staged Files, where Accept puts the rest in place.',
    ],
    'src/Tasks/Staging/StagedOutputInstaller.php' => [
        'The output was not installed, and the original stays where it is. The Staged Files row does not say where the first part goes. Reject the output and run the task again.',
        'The output was not installed, and part of it could not be put back: %s %s Accept puts the rest in place, and Reject tries again to put it back.',
    ],
    'src/Tasks/Staging/StagedOutputRepository.php' => [
        'The functions that read the Staged Files page could not be registered.',
    ],
    'src/Tasks/Staging/StagedOutputReturner.php' => [
        'to Staged Files.',
        'This rejected output kept no review record, so it cannot return to Staged Files.',
        'Another output of this file waits in Staged Files. Accept or reject it first.',
    ],
    'src/Tasks/Staging/StagedReplacement.php' => [
        'The output of %s that waited in Staged Files could not be replaced: %s',
    ],
    'src/Tasks/Staging/StagedSizeHealthCheck.php' => [
        'Staged files use %s. Accept or reject some in Staged Files.',
    ],
    'src/Tasks/Staging/WaitingOutputCheck.php' => [
        'The output of %s is waiting in Staged Files for this file, so accept or reject it first. Nothing was restored.',
    ],
    'src/Tasks/SubtitleApply/ChangedFilesNote.php' => [
        '{file} changed after Edit Subtitles read it, so it was left as it is. Open it in Edit Subtitles again',
        'changed after Edit Subtitles read it, so it was left as it is. Open it in Edit Subtitles again.',
        'changed after Edit Subtitles read them, so they were left as they are. Open them in Edit Subtitles again.',
    ],
    'src/Tasks/SubtitleApply/RefusesPlannedLineChoices.php' => [
        'The run comes from Edit Subtitles with Keep or Remove choices for the file\'s cues, which only Clean Subtitle Files applies.',
    ],
    'src/Tasks/SubtitleApply/SkipsFilesOffThePlan.php' => [
        'The run comes from Edit Subtitles, and its plan does not name the file.',
        'The run comes from Edit Subtitles, and the file could not be read to compare it with what the preview read.',
        'The run comes from Edit Subtitles, and the file\'s size or modification time is no longer what Edit Subtitles read.',
        '{file} changed after Edit Subtitles read it, so it was left as it is. Open it in Edit Subtitles again',
    ],
    'src/Tasks/SubtitleApply/SkipsMovedPlanTracks.php' => [
        'The run comes from Edit Subtitles, and a track it planned is no longer at the position, or no longer carries the ID, its preview read.',
    ],
    'src/Tasks/SubtitleApply/SubtitleApplyGates.php' => [
        'Edit Tracks changes MKV, MP4, and M4V files only.',
        'Extract Subtitles reads tracks from MKV videos only.',
    ],
    'src/Tasks/SubtitleApply/SubtitleApplyRouter.php' => [
        'Cue choices apply only to Clean, and kept lines only to Sync to Audio.',
        'A whole list of cues applies only to Edit.',
        'Another subtitle of this Apply converts to the same name.',
        'Move to Trash could not plan the tracks of video',
    ],
    'src/Tasks/SubtitleApply/UploadSubtitlesPreflight.php' => [
        'Upload Subtitles is not available.',
    ],
    'src/Tasks/SubtitleChecks/BazarrSubtitleArrivals.php' => [
        'A Bazarr hook named a subtitle that is no subtitle file inside a library, so New Subtitles does not list it.',
    ],
    'src/Tasks/SubtitleChecks/ReadNewSubtitlesDuty.php' => [
        'Every subtitle on the New Subtitles page whose alerts Tabularr has not read yet.',
    ],
    'src/Tasks/System/AskSubtitleManagerSystemTask.php' => [
        'Ask the Subtitle Manager runs from Delete and Blacklist or Ask Bazarr to Sync on the New Subtitles page, which name the subtitles.',
        'Ask the Subtitle Manager sends nothing during a dry run.',
        'The New Subtitles page says why on',
    ],
    'src/Tasks/System/BackUpDatabaseSystemTask.php' => [
        'Back Up Database made a backup',
    ],
    'src/Tasks/System/BackupCopyRestoreSystemTask.php' => [
        'Restore Backup Copy requires a backup copy and its path.',
        'to Staged Files.',
    ],
    'src/Tasks/System/CompressUpdateBackupsLauncher.php' => [
        'Compress Update Backups queued after the update, to start once the startup wait ends.',
    ],
    'src/Tasks/System/CompressUpdateBackupsSystemTask.php' => [
        'Compress Update Backups compressed nothing, because Compress Backups is off on the',
    ],
    'src/Tasks/System/ConnectionDataClearLauncher.php' => [
        'Clear Connection Data launched.',
        'No run of Clear Connection Data is needed.',
    ],
    'src/Tasks/System/ConnectionDataClearSystemTask.php' => [
        'Cleared %s. The space returns to the disk after Optimize, in',
    ],
    'src/Tasks/System/DatabaseOptimizeSystemTask.php' => [
        'Starting Optimize Databases (prune + vacuum).',
        'Optimize Databases completed with failures:',
        'Optimize Databases also deleted old cached rows, made the search indexes smaller, and refreshed the statistics that keep lists fast.',
        'Optimize Databases stopped before changing anything, because',
    ],
    'src/Tasks/System/ExportAsCsvSystemTask.php' => [
        'Export Table View as CSV runs from Run Task on the Media Table, which names the view to export.',
        'Export Table View as CSV needs the view to export.',
        'Export Table View as CSV stopped:',
        'Wrote %s, %s.%s Download it from this run\'s Task Monitor.',
    ],
    'src/Tasks/System/FailedRunLine.php' => [
        '. The run\'s Run Info names it.',
        '. The run\'s Run Info says why.',
    ],
    'src/Tasks/System/FetchOtherOrdersOwed.php' => [
        'Fetch Other Orders runs once, because version',
    ],
    'src/Tasks/System/FetchOtherOrdersSystemTask.php' => [
        ', so a later run of Fetch Other Orders asks for',
    ],
    'src/Tasks/System/FileCleanupSystemTask.php' => [
        'Clean Up Tabularr Data found nothing to clean up.',
        'Clean Up Tabularr Data cleaned up',
    ],
    'src/Tasks/System/FileRestoreSystemTask.php' => [
        'Restore File Version requires a file version and its path.',
    ],
    'src/Tasks/System/FindTrashFoldersLauncher.php' => [
        'Record Trash Drives queued after the upgrade.',
    ],
    'src/Tasks/System/FindTrashFoldersSystemTask.php' => [
        '%s more %s for a trash folder that did not answer, and Clean Up Tabularr Data records %s once it does.',
    ],
    'src/Tasks/System/FindUnrecordedTrashLauncher.php' => [
        'Found Files is List Only, Record in Trash, or Delete.',
    ],
    'src/Tasks/System/FindUnrecordedTrashSystemTask.php' => [
        'Found Files is List Only, Record in Trash, or Delete.',
        'None of them had a record before, and Trash lists them now.',
        '%s of them %s the trash copy of a library file, so Restore can put %s back.',
        'The log names each one. A run with Record in Trash lists them in Trash, and one with Delete removes them.',
    ],
    'src/Tasks/System/FinishRestoresSystemTask.php' => [
        'Finish Restores requires a file ID and its restored path.',
    ],
    'src/Tasks/System/InstallExternalToolsSystemTask.php' => [
        'installed, and Install downloads',
    ],
    'src/Tasks/System/InstallUpdateSystemTask.php' => [
        'half-updated. Let them finish (or cancel them) and press Update again.',
        'so wait until the Task Dashboard page shows no running task before you run Setup.',
    ],
    'src/Tasks/System/LibraryScanSystemTask.php' => [
        'This scan covers nothing. Add a path under Target Paths, or turn on Include All Libraries.',
    ],
    'src/Tasks/System/MarkNewSubtitlesCheckedSystemTask.php' => [
        'Mark New Subtitles as Checked runs from Mark as Checked on the New Subtitles page, which names the subtitles to mark.',
        'Mark New Subtitles as Checked marks nothing during a dry run.',
        'marked as checked, and New Subtitles lists',
        'on Checked.',
    ],
    'src/Tasks/System/MatcherCalibrationSystemTask.php' => [
        'Matcher Calibration runs only with development_mode on.',
    ],
    'src/Tasks/System/MediaInfoSyncSystemTask.php' => [
        'Read Missing MediaInfo finished.',
    ],
    'src/Tasks/System/PruneHistoryAndLogsSystemTask.php' => [
        'MediaInfo History (main database)',
        'Starting Prune History and Logs.',
        'Prune History and Logs found nothing to clean up.',
        'Prune History and Logs cleaned up',
        'Refreshed the Automatic formats from',
    ],
    'src/Tasks/System/PurgeScannedDataLauncher.php' => [
        'Purge Scanned Data could not be queued.',
        'Purge Scanned Data queued.',
    ],
    'src/Tasks/System/PurgeScannedDataSystemTask.php' => [
        'Purge Scanned Data deletes nothing during a dry run.',
        'Purge Scanned Data needs one library, one path, the orphaned files, the empty titles, or the albums without audio or video.',
        'Purge Scanned Data purges only the empty titles or the albums without audio or video.',
        'Purge Scanned Data cannot remove that after its purge.',
    ],
    'src/Tasks/System/ReadDetailedMediaInfoSystemTask.php' => [
        'The files that wait for their Detailed MediaInfo could not be listed.',
        'No file in the chosen folders waits for its Detailed MediaInfo.',
        'No file waits for its Detailed MediaInfo.',
        'Reading the Detailed MediaInfo of %s.',
        'Reading the Detailed MediaInfo, %s.',
        'Read Detailed MediaInfo was canceled:',
    ],
    'src/Tasks/System/ReadNewSubtitlesSystemTask.php' => [
        'Read New Subtitles reads nothing during a dry run.',
        'Read New Subtitles was canceled after',
    ],
    'src/Tasks/System/ReadSpeechProfilesSystemTask.php' => [
        'Read Audio for Subtitle Checks reads nothing during a dry run.',
        'Read Audio for Subtitle Checks was canceled',
    ],
    'src/Tasks/System/RebuildEpisodeMatchesSystemTask.php' => [
        'Rebuild Episode Matches was stopped after %s of %s: %s',
    ],
    'src/Tasks/System/RebuildFileAddedDatesSystemTask.php' => [
        'File Added date',
        'File Added dates',
        'Rebuild File Added Dates was stopped after the File Added date of %s changed, and the next run goes on from there.',
    ],
    'src/Tasks/System/RebuildTitleMetadataSystemTask.php' => [
        'The details were taken again in the order of Metadata Priority.',
    ],
    'src/Tasks/System/RecordTrashMovesSystemTask.php' => [
        '%s ended before it recorded %s it had moved to the trash. %s recorded now, so Trash lists %s and Restore can put %s back.',
    ],
    'src/Tasks/System/RereadMediaInfoSystemTask.php' => [
        'This task needs a path. Add one under Target Paths.',
    ],
    'src/Tasks/System/SavePostersSystemTask.php' => [
        'Save Posters saves nothing during a dry run.',
        'Save Posters was stopped before it saved a poster.',
        'Save Posters was stopped.',
        'Save Posters stopped because the space Tabularr keeps for artwork is full, which then keeps pictures only for the',
        'Save Posters stopped because the disk that holds the data of Tabularr is nearly full.',
        'Save Posters stopped because Tabularr could not write to its artwork folder.',
    ],
    'src/Tasks/System/SetEpisodeOrderSystemTask.php' => [
        'Another run of Set Episode Order waits, so this run stops reading the series it set again, and Finish Media Server Reads reads those the server does not show in the new order yet.',
        'Restore Watch History After Renames puts back what is left.',
    ],
    'src/Tasks/System/StatisticsWriterBackfillDuty.php' => [
        'Read which program wrote the statistics tags of %s, so the Bitrate column and Find Low Bitrate for Resolution use the bitrates of each file\'s own tracks wherever its tags are its own.',
    ],
    'src/Tasks/System/SyncTitleTagsSystemTask.php' => [
        'No Auto Tagging rule changed a title.',
        'Auto Tagging rule',
        'Auto Tagging rules',
    ],
    'src/Tasks/System/TrashEmptySystemTask.php' => [
        'Empty Trash names an unknown source.',
        'Empty Trash needs its selected rows as a JSON list of row keys.',
        'The folder measurement after Empty Trash could not be queued:',
    ],
    'src/Tasks/System/ViewExport/ViewCsvFileSweeper.php' => [
        'Deleted %s that Export Table View as CSV saved for runs that are gone.',
    ],
    'src/Tasks/TrackEdit/Compiler/TrackRecipeV2Compiler.php' => [
        'The title has no original language on record, so Original Language matches no track in this file.',
        'The title has no original language on record, so Tracks to Keep leaves every %s as it is.',
        'Tracks to Keep lists no language, so every %s is kept.',
        'No %s matches Tracks to Keep',
        'No %s but commentary matches Tracks to Keep',
    ],
    'src/Tasks/TrackEdit/Recipe/TrackRecipeCodec.php' => [
        'Unknown Edit Tracks option:',
        'Time Limit Per File cannot be negative.',
        'Edit Tracks options validated.',
    ],
    'src/Tasks/TrackEdit/Recipe/V2/TrackCustomRuleParser.php' => [
        'holds too many groups in groups. Make the rule again in the Tracks Preset Builder.',
        'holds a setting this version does not know. Set it again in the Tracks Preset Builder.',
    ],
    'src/Tasks/TrackEdit/Recipe/V2/TrackRecipeRefusal.php' => [
        'holds a value this version cannot read. Set it again in the Tracks Preset Builder.',
    ],
    'src/Tasks/TrackEdit/Recipe/V2/TrackRecipeV2Parser.php' => [
        'was made for another version of Tabularr. Import it again, or make it again in the Tracks Preset Builder.',
        'holds a setting this version does not know. Set it again in the Tracks Preset Builder.',
    ],
    'src/Tasks/TrackEdit/TrackEditApplier.php' => [
        'Edit Tracks cannot write the tracks of a file in the "',
    ],
    'src/Tasks/TrackEdit/TrackEditConversion.php' => [
        'Edit Tracks cannot edit the tracks of a video in the {container} format, because it cannot be converted to MKV',
    ],
    'src/Tasks/TrackEdit/TrackEditLaunchCompilation.php' => [
        'Tracks to Keep leaves 1 file as it is, because its title has no original language on record.',
        'Tracks to Keep leaves %s files as they are, because their titles have no original language on record.',
    ],
    'src/Tasks/TrackEdit/TrackEditLaunchPlanner.php' => [
        'Preset-only Edit Tracks launch has no file targets.',
        'Could not size the folder scope for this Edit Tracks launch:',
        'This Edit Tracks launch covers more than %d files',
    ],
    'src/Tasks/TrackEdit/TrackEditLeftStateRepository.php' => [
        'whether Edit Tracks left these tracks before',
        'Edit Tracks looked up the tracks it left.',
        'delete the tracks Edit Tracks left long ago',
        'remember the tracks Edit Tracks left',
        'The tracks Edit Tracks left are remembered.',
    ],
    'src/Tasks/TrackEdit/TrackPropertyRecorder.php' => [
        'The tracks were edited, but File History cannot write them back:',
    ],
    'src/Tasks/TrackRemoval/AudioTrackRemovalSelector.php' => [
        'fewer than Minimum Channels to Keep, which is',
        'more than Maximum Channels to Keep, which is',
    ],
    'src/Tasks/TrackSelection/SubtitleTrackSelectionFactory.php' => [
        'the plan Edit Subtitles made for this video',
    ],
    'src/Tasks/TrackSelection/TrackSelector.php' => [
        'Outside Track languages:',
        'Outside Track formats:',
    ],
    'src/Tasks/User/Audio/AddAc3TrackFromDtsOrTrueHd.php' => [
        'The new track becomes the file\'s Default audio track, so a player that picks the Default track plays it.',
    ],
    'src/Tasks/User/Audio/AddStereoAacTrack.php' => [
        'The new track becomes the file\'s Default audio track, so a player that picks the Default track plays it.',
    ],
    'src/Tasks/User/Audio/ExtractAudio.php' => [
        'Waits for a file\'s Detailed MediaInfo before it picks the tracks to extract by their codec or their role, such as commentary, because a fast read can get those wrong.',
    ],
    'src/Tasks/User/Audio/FixAudioDelay.php' => [
        'An audio track of the file, delayed or not, uses an encoder in Audio Encoders to Skip.',
        'Track {track} is {codec}, and Audio Encoders to Skip lists its encoder {encoder}',
        'Could not read the Detailed MediaInfo',
    ],
    'src/Tasks/User/Audio/MarkCommentaryTracks.php' => [
        'The title of the Default track names a commentary, and a Default track is seldom one, so a person marks it with Edit Tracks.',
        'A Default track\'s title names a commentary',
        'The title of the only audio track names a commentary, and a file\'s only audio track is seldom one, so a person marks it with Edit Tracks.',
    ],
    'src/Tasks/User/Audio/RemoveAudioTracks.php' => [
        'Every audio track is outside Audio Languages to Keep, and the task never leaves a file without audio.',
        'Every audio track is kept, because each one is outside Audio Languages to Keep and a file always keeps at least one audio track',
        'Waits for a file\'s Detailed MediaInfo before it removes a track by its codec or its role, such as commentary, because a fast read can get those wrong.',
        'Remove Audio Tracks cannot run on a schedule with',
        'Remove Audio Tracks cannot be started by a trigger with',
        'Maximum Channels to Keep cannot be less than Minimum Channels to Keep when both options are greater than 0.',
    ],
    'src/Tasks/User/Audio/RemoveNonEnglishAudio.php' => [
        'Every audio track is in Audio Languages to Keep.',
        'Every audio track is in Audio Languages to Keep or has no language tag, and Remove Undetermined Audio is off, so the untagged tracks stay.',
        'No audio tracks would remain. Add one of this file\'s languages to Audio Languages to Keep',
        'its language is not in Audio Languages to Keep',
    ],
    'src/Tasks/User/Check/CheckFilesAgainstChecksums.php' => [
        'Record File Checksums has not read the file, or any earlier version of it under another name, yet.',
    ],
    'src/Tasks/User/Check/CheckSubtitleLanguages.php' => [
        'The check leaves out the subtitle, because its language or format is not in Tagged Languages to Check or Subtitle Formats to Check',
        'The check leaves out every subtitle, because each one\'s language or format is not in Tagged Languages to Check or Subtitle Formats to Check',
        'language or format is not in Tagged Languages to Check or Subtitle Formats to Check',
        'Could not read the subtitle track Track',
    ],
    'src/Tasks/User/Check/CheckVideoTruncation.php' => [
        'Probe Distance from End',
    ],
    'src/Tasks/User/Check/RecordFileChecksums.php' => [
        'Reads every byte of each file and records its checksum with its size and modified time, so Check Files Against Checksums can later find a file whose bytes changed when nothing should have changed them.',
    ],
    'src/Tasks/User/Convert/CleanTrackTitles.php' => [
        'Could not write the track titles No track titles could be addressed for editing',
    ],
    'src/Tasks/User/Convert/ConvertDolbyVisionProfile7To81.php' => [
        'It has a full enhancement layer, and Files with a Full Enhancement Layer is Skip Them',
    ],
    'src/Tasks/User/Convert/ConvertToMkv.php' => [
        'Convert to MKV cannot run on a schedule with mkv in Required Extensions, because each run converts every MKV file to MKV again.',
    ],
    'src/Tasks/User/Convert/ConvertToMp4.php' => [
        'Convert to MP4 cannot run on a schedule with mp4 in Required Extensions, because each run converts every MP4 file to MP4 again.',
    ],
    'src/Tasks/User/Convert/EditTracks.php' => [
        'Waits for a file\'s Detailed MediaInfo before it edits the file, because a recipe can pick a track by its codec, channels, bit rate, or HDR format, and a fast read can get those wrong.',
        'The run carries an edit plan from Edit Tracks, and the plan does not name the file.',
        'Edit Tracks cannot write the tracks of a video in the {container} format. Turn on Convert Unsupported Videos to MKV to edit it',
        'Edit Tracks cannot edit the tracks of a video in the {container} format, because it cannot be converted to MKV',
        'Track edits skip the "{container}" container. Convert to MKV first',
        'The file is an MP4, the edit would leave a kind of track with no Default track, which an MP4 cannot hold, and Convert Unsupported Videos to MKV is off.',
        'An MP4 cannot hold this edit, because it needs a Default {kind} track. Turn on Convert Unsupported Videos to MKV to edit it',
        'No {track} other than a commentary track matches Tracks to Keep, and the preset skips such a file, because its If None Match setting is Skip the File',
    ],
    'src/Tasks/User/Convert/ExtractVideo.php' => [
        'A file with a leading dot is left out of the Media Table and of scans, and a blank folder needs Skip Hidden Paths on.',
    ],
    'src/Tasks/User/Convert/NameTracksFromMediaInfo.php' => [
        'Every Track replaces each title, which loses words MediaInfo cannot read, such as the names in a commentary title. Tracks with No Title leaves every title a track already has.',
        'Each track the templates title already has the title its template gives, or Tracks to Title is Tracks with No Title and each such track has a title.',
        'Waits for a file\'s Detailed MediaInfo before it titles the audio tracks with their format, because a fast read can give DTS for a DTS-HD Master Audio track and TrueHD for a TrueHD track with Atmos.',
    ],
    'src/Tasks/User/Convert/SetFileTitlesFromMediaTitles.php' => [
        'Episode or Movie Title writes the title Tabularr holds for the file. No Title clears the title, so a player shows the file name or its own title.',
        'Episode Title writes the episode title alone, such as Pilot. Series, Number, and Episode Title writes it as Breaking Bad - S01E01 - Pilot.',
    ],
    'src/Tasks/User/Find/FindTracksLongerThanVideo.php' => [
        'Audio compares only the audio tracks with the video, Subtitles compares only the subtitle tracks, and Audio and Subtitles compares both.',
        'Tracks to Compare is Audio, and the file has no audio track, so there is nothing to compare.',
        'Tracks to Compare is Subtitles, and the file has no subtitle track, so there is nothing to compare.',
        'Tracks to Compare is Audio and Subtitles, and every audio and subtitle track carries a duration and ends within Track Overrun Tolerance of the longest video track.',
        'Tracks to Compare is Audio, and every audio track carries a duration and ends within Track Overrun Tolerance of the longest video track.',
        'Tracks to Compare is Subtitles, and every subtitle track carries a duration and ends within Track Overrun Tolerance of the longest video track.',
    ],
    'src/Tasks/User/Find/FindUntrackedEpisodeFiles.php' => [
        'The file is outside Extensions to Compare',
    ],
    'src/Tasks/User/Fix/RebuildFrameCountMetadata.php' => [
        'Waits for a file\'s Detailed MediaInfo before it rebuilds the file, because a fast read can leave the frame count empty for a file that has one.',
    ],
    'src/Tasks/User/Fix/RepairDurationMismatch.php' => [
        'Video Duration :',
        'MKV Duration :',
        'Audio Duration :',
        'Sub Duration :',
    ],
    'src/Tasks/User/Manage/AbstractFilenameTagTask.php' => [
        'Sonarr or Radarr records no release group for the file, as for a file it does not track or a release whose group it could not tell, so Add Release Group Tags has no group to tag.',
    ],
    'src/Tasks/User/Manage/AcceptStagedOutput.php' => [
        'Staged output accepted in Staged Files is installed.',
        'The output was accepted or rejected in Staged Files, or by another run, before this run reached it.',
        'The staged output is gone Reject it and run the task again.',
        'A file that Accept moves is no longer there. Reject the output and run the task again.',
        'A file that Accept moves changed after the output was staged. Reject the output and run the task again.',
        'The Staged Files row does not say where the first part goes. Reject the output and run the task again.',
        'The trash could not take a file that Accept moves there. The Events page says why.',
        'A file could not be moved into place. The Events page says why.',
        'Part of the output could not be put back. Accept puts the rest in place, and Reject tries again to put it back.',
    ],
    'src/Tasks/User/Manage/AddReleaseGroupTags.php' => [
        'Add Release Group Tags requires Release Groups to Tag.',
    ],
    'src/Tasks/User/Manage/AddStreamingServiceTags.php' => [
        'Add Streaming Service Tags requires Streaming Services to Tag.',
    ],
    'src/Tasks/User/Manage/AskConnectionsToRescan.php' => [
        'Skip Files in Use is on, a file of the title is in use, and another run already waits for the title, so this run leaves it to that one.',
        'Skip Files in Use is on, a file of the title is in use, and another run sent the rescan because the title had been held for 12 hours while this run waited.',
    ],
    'src/Tasks/User/Manage/DeleteTitle.php' => [
        'Remove from Media Manager',
    ],
    'src/Tasks/User/Manage/ImportFiles.php' => [
        'The source is in a folder Import Files never reads',
    ],
    'src/Tasks/User/Manage/JoinVideoParts.php' => [
        'A join waits in Staged Files for review, whatever Finished Output says, when mkvmerge warned about it, when it left out an audio or subtitle track, or when its parts differ in an audio or subtitle language.',
        'Would wait in Staged Files.',
        'Join completed. The joined file waits in Staged Files for a look.',
        'Join completed. Finished Output is Always Wait, so the joined file waits in Staged Files.',
        'Could not put every part of the join back, so it waits in Staged Files, where Accept finishes it and Reject puts the parts back',
        ', waiting in Staged Files',
    ],
    'src/Tasks/User/Manage/MoveEpisodesIntoSeasonFolders.php' => [
        'The Season Folder Format on the File Naming page gives no folder name for the season',
    ],
    'src/Tasks/User/Manage/MoveToTrash.php' => [
        'Files are moved to the trash folder inside their library, or to the Trash Folder set on the',
        'The title stays in its media manager, which may download the files again unless Unmonitor in Media Manager is on.',
    ],
    'src/Tasks/User/Manage/RemoveEmptyTitleFolders.php' => [
        'Skip Files in Use is on and the folder changed in the last two minutes, so a program may be about to put a file in it.',
    ],
    'src/Tasks/User/Manage/RemoveReleaseLeftoverFiles.php' => [
        'The video\'s name does not start or end with the word sample, and it is not in a Sample folder.',
    ],
    'src/Tasks/User/Manage/RenameFiles.php' => [
        'An undo of a rename to an episode order finds Set Episode Order in Media Servers, a .plexmatch task, or another rename to an order at work on the series. Which one follows the reason.',
        'A rename by the Naming Formats meets a file that is not an episode or a movie, such as a music file or a file in a library of other videos, which no Naming Format names.',
    ],
    'src/Tasks/User/Manage/SplitMultiEpisodeFile.php' => [
        'Finished Output is Wait When Unsure, and %s, so the parts wait in Staged Files.',
        'Split completed. The parts wait in Staged Files for a look.',
        'Split completed. Finished Output is Always Wait, so the parts wait in Staged Files.',
        'Could not install every split part, so the split waits in Staged Files, where Accept puts the rest in place',
        ', waiting in Staged Files',
    ],
    'src/Tasks/User/Metadata/AbstractMetadataLockTask.php' => [
        'Set Episode Order in Media Servers, Rename Files to Episode Order, or a .plexmatch task changes the series while its episodes are to be locked, or its watch history is being put back. Which one follows the reason.',
    ],
    'src/Tasks/User/Metadata/AbstractPlexmatchTask.php' => [
        'Tabularr is not sure which episode each file holds that is not right by its file name. Compare, on the Order tab of the series, is where you say which it is.',
        'Set Episode Order in Media Servers, Rename Files to Episode Order, or the other .plexmatch task works on the series, or its watch history is being put back. Which one follows the reason.',
        'Choose the episode of each such file in Choose Episodes, which the Choose Episodes button on the series\' card under Episode Matching opens.',
        'Run Get Latest from TMDB, or choose Fetch Other Orders on the card of the series under Episode Matching.',
        'Open %s on the %s page of Settings and turn on %s under Plex Permissions, or turn Keep Watch History off.',
    ],
    'src/Tasks/User/Metadata/EmbedCoverArtInMusicFiles.php' => [
        'The output differs from the original only in its embedded cover, which comes from the source the options name, so Run Again with Other Options is the way to take another cover.',
        'Existing Covers is Skip, and the file already holds a front cover, or a picture of no stated kind, which players show as the cover.',
        'Folder Image First takes the image in the album folder, such as cover.jpg or folder.jpg, and otherwise the album cover from the artwork sources in the order of Metadata Priority on the',
    ],
    'src/Tasks/User/Metadata/ExportArtwork.php' => [
        'Write Artwork Files cannot run on a schedule with Existing Artwork Files set to Replace, because each run writes every image again and moves the last copy to the trash. Replace When Different can run on a schedule.',
        'Automatic takes each image from the first source that has it: media managers and media servers in the order of Metadata Priority on the',
    ],
    'src/Tasks/User/Metadata/LockMetadataInPlex.php' => [
        'Lock Titles and Lock Summaries are both off, so there is nothing to do.',
    ],
    'src/Tasks/User/Metadata/LockUndoLauncher.php' => [
        'has no locks to undo. Unlock Titles and Summaries in Media Servers takes away any it left.',
    ],
    'src/Tasks/User/Metadata/RemovePlexmatchFiles.php' => [
        'Remove .plexmatch Files',
        'Remove .plexmatch Files, before the change',
    ],
    'src/Tasks/User/Metadata/UnlockMetadataInPlex.php' => [
        'Only what this run locked is unlocked, whatever the other options say. The Undo Lock button fills it in, and 0 means an ordinary run.',
        'Unlock Titles and Unlock Summaries are both off, so there is nothing to do.',
    ],
    'src/Tasks/User/Metadata/WriteNfoFiles.php' => [
        'Values from this provider are left out of every file. The next source in Metadata Priority, on the',
        'Once the run is over, Plex refreshes each movie and series it wrote for in a library on an NFO agent, and Jellyfin and Emby read the changed folders. A server whose Scan Requests is Off is not asked.',
        'Fill Missing Tags, under Files Written by Others, adds the tags it lacks, and Replace writes another. Either sends it to the trash first',
    ],
    'src/Tasks/User/Metadata/WritePlexmatchFiles.php' => [
        'Write .plexmatch Files',
        'Write .plexmatch Files, before the change',
    ],
    'src/Tasks/User/Metadata/WriteReplayGainTags.php' => [
        'Existing ReplayGain Tags is Skip, and the file already has a track gain, and an album gain when Write Album Gain is on.',
    ],
    'src/Tasks/User/Rename/AbstractMediaManagerRename.php' => [
        'Rename Temporary Episode Titles only: the file name carries none of the Placeholder Episode Titles as a word of its own.',
    ],
    'src/Tasks/User/Rename/JoinAfterRename.php' => [
        'Join Video Parts is not available.',
    ],
    'src/Tasks/User/Rename/RenameFilesInMediaManager.php' => [
        'Sonarr moves each file to the episode chosen for it before the files are renamed, and files chosen as the parts of one episode get part endings. Reorder Files fills it in, and empty means an ordinary run.',
        'Reorder Files only: Sonarr did not move the files to the episodes chosen for them, so no file of the series is renamed. Its answer follows the reason.',
        'Shorten Long Paths for Windows gave the file its name, which is kept',
        'before Shorten Long Paths for Windows shortened it.',
    ],
    'src/Tasks/User/Rename/RenameFromMediaInfo.php' => [
        'Waits for a file\'s Detailed MediaInfo before it renames the file while Update Audio Tag is on, because a fast read can give DTS for a DTS-HD Master Audio track and TrueHD for a TrueHD track with Atmos.',
    ],
    'src/Tasks/User/Rename/RenameFromTemplate.php' => [
        'Each filename is rebuilt from a template: the Naming Formats on the File Naming settings page, a Template Preset, or a template you type.',
        'Each file is named with this Template rename preset. With no preset and no Filename Template, each file is named with the Naming Formats on the File Naming settings page.',
        'Each title folder is renamed too, as Rename Title Folders from Template renames it. The whole folder moves with every file in it.',
        'prepareDiscovery: using the Naming Formats.',
        'The Naming Formats name the files.',
        'That preset is a Rules preset, not a Template preset.',
        'manages this title, so Rename Title Folders to Match Media Manager renames its folder.',
    ],
    'src/Tasks/User/Rename/RenameTemporaryEpisodeNames.php' => [
        'A file whose file name holds one of these as a word after a space, such as Show - S01E05 - TBA - 1080p, is renamed. Capitals must match.',
    ],
    'src/Tasks/User/Rename/RenameTitleFoldersFromTemplate.php' => [
        'Each numbered season folder in a series folder is renamed with the Season Folder Format too. A Specials folder keeps its name.',
        'Folders whose folder names you kept on purpose in Find Renamed Title Folders are renamed too, and so are folders whose folder names Shorten Long Paths for Windows, Replace Special Characters, or Shorten Long Titles gave them.',
        '{manager} manages this title, so Rename Title Folders to Match Media Manager renames its folder',
        'The folder still has the name you kept on purpose in Find Renamed Title Folders, and Rename Kept Folder Names is off.',
        'Shorten Long Paths for Windows shortened the folder name, which is kept on purpose',
    ],
    'src/Tasks/User/Rename/RenameToEpisodeOrder.php' => [
        'Files a person chose for one episode are named as its parts, part1 and part2, rather than stopping the series. Reorder Files fills it in, and empty means an ordinary run.',
        'Set Episode Order in Media Servers, a .plexmatch task, or another rename to an order works on the series. Which one follows the reason.',
        'The .plexmatch files of %s series, such as %s, were not written by Tabularr and stay as they are; Run Info lists each one.',
        'Join Video Parts was not queued for a group of parts, because they were not named as parts.',
        'Join Video Parts is queued to join the parts.',
    ],
    'src/Tasks/User/Rename/ShortenClosingNote.php' => [
        '%s files %s, such as %s, because an earlier run cut their show\'s titles differently from the other episodes in their folders; Run Info lists each one.',
        '%s title folders %s through %s, such as %s, which %s %s of this run fit; Run Info lists each one.',
        'Run Info lists each one.',
        'Shorten the names of %s folders, such as %s; Run Info lists each one.',
        'A shorter name does not make enough room on its own for %s folders, such as %s, because their file names are too long even with the fewest characters kept; Run Info lists each one.',
    ],
    'src/Tasks/User/Rename/ShortenFilenames.php' => [
        '%s has %s, no more than the %d of Fewest Characters Kept in the Title, so it is never cut.',
        '%s has %s, and a cut after a whole word that keeps the %d of Fewest Characters Kept in the Title would keep every word, so it is never cut.',
        'With Shorten the Show\'s Title turned on, the name would fit, because the show\'s title would keep %d of its %s.',
        'With Shorten the Show\'s Title turned on, the show\'s title could lose words too, and the folder would then have to lose only %s.',
    ],
    'src/Tasks/User/Rename/StripSpecialCharacters.php' => [
        'Special Characters:',
    ],
    'src/Tasks/User/Rename/SyncTitleFolderName.php' => [
        'The folder still has the name you kept on purpose in Find Renamed Title Folders, and Rename Kept Folder Names is off.',
        'Shorten Long Paths for Windows shortened the folder name, which is kept on purpose',
    ],
    'src/Tasks/User/Rename/TitleFolderReport.php' => [
        'Shorten Long Paths for Windows shortened the folder name, which is kept on purpose',
    ],
    'src/Tasks/User/Rename/TitleFolderShortening.php' => [
        'its files need it to lose %s, and its title would then keep fewer characters than the %d of Fewest Characters Kept in the Folder\'s Title',
    ],
    'src/Tasks/User/Report/ListLibraryFiles.php' => [
        'Which files the list holds. Current and Removed marks each file Current or Removed.',
    ],
    'src/Tasks/User/Subtitles/AddBlankForcedSubtitleTracks.php' => [
        'Add Blank Forced Subtitle Tracks cannot run on a schedule with Skip Already Forced Files off, because each run adds another blank forced track to every file.',
        'Add Blank Forced Subtitle Tracks cannot be started by a trigger with Skip Already Forced Files off, because another app calls a trigger again for the same video, and each call adds another blank forced track to it.',
        'New Track Format must be Automatic, SRT, ASS, SSA, or VTT.',
    ],
    'src/Tasks/User/Subtitles/CleanEmbeddedSubtitles.php' => [
        'No track of the video passes the Tracks options, or a run from Edit Subtitles planned none. The details list why each track was left out.',
        'No subtitle track matches the Tracks options',
    ],
    'src/Tasks/User/Subtitles/CleanSubtitleFiles.php' => [
        'The language its file name carries is outside Subtitle Languages to Clean. A name with no language tag reads as Undetermined.',
    ],
    'src/Tasks/User/Subtitles/ConvertEmbeddedPictureSubtitlesToSrtFiles.php' => [
        'The PGS, VobSub, and DVB subtitle tracks inside a video are read as text and written as SRT files beside it, which wait in Staged Files for a person to check.',
        'Tesseract read the text from pictures and misreads some cues, so the SRT file waits for you to check it in Edit Subtitles.',
        'Every picture subtitle track of the video is tagged undetermined, so Tabularr does not know which model to read it with. Set Languages of Undetermined Subtitle Tracks reads the language.',
    ],
    'src/Tasks/User/Subtitles/ConvertSubtitles.php' => [
        'It converts each file by one fixed rule, and Edit Subtitles has no step that edits a conversion, so the output holds no choice a person could correct there.',
    ],
    'src/Tasks/User/Subtitles/CoverBurnedInSubtitles.php' => [
        'The box reaches this far past the text on every side, on the same scale as Font Size.',
        'The box sits this far above the bottom of the picture, on the same scale as Font Size.',
        'A box option has a value the cover cannot write. Font Name takes letters, digits, spaces, dots, dashes, and underscores, and Box Color and Text Color are each written as #RRGGBB.',
    ],
    'src/Tasks/User/Subtitles/EditSubtitleFiles.php' => [
        'Subtitle files are written with the cues edited in Edit Subtitles, and the originals are copied to the trash.',
        'The Edit Subtitles plan holds the file but no cue list for it, or its cues are the cues the file holds.',
        'as they were edited into the file that waits in Staged Files',
    ],
    'src/Tasks/User/Subtitles/EmbedSubtitles.php' => [
        'Detect from Text',
        'The language a subtitle file gets when its name carries none. Detect from Text uses the language its text reads as,',
        'Embed Subtitles cannot run on a schedule with Keep Embedded Subtitle Files on, unless Keep Existing Subtitle Tracks and Convert Video to MKV are on too, because each run embeds the kept files again.',
        'No subtitle file of a format in Subtitle Formats to Embed is beside the video under its name, or a run from Edit Subtitles planned none.',
        'No subtitle file beside the video has a language of Subtitle Languages to Embed in its name, with Missing Subtitle Language at Undetermined. The reason gives a name that would match.',
        'Run Convert to MKV on this video instead. Its MKV waits in Staged Files for you to check,',
        'Set Language requires exactly one Language to Set.',
    ],
    'src/Tasks/User/Subtitles/ExtractSubtitles.php' => [
        'Extract Subtitles cannot run on a schedule with Replace Existing Output Files on, because each run extracts every subtitle again and moves the last copy to the trash.',
    ],
    'src/Tasks/User/Subtitles/FixEmbeddedSubtitles.php' => [
        'No SRT track of the video passes the Tracks options, or a run from Edit Subtitles planned none. The details list why each track was left out.',
        'No subtitle track matches the Tracks options',
    ],
    'src/Tasks/User/Subtitles/FixSubtitleFiles.php' => [
        'Each subtitle is also cleaned as Clean Subtitle Files cleans it, before any fix runs, which repairs broken text and, with Advertisements on, removes ads. When this is off, no subtitle is cleaned.',
    ],
    'src/Tasks/User/Subtitles/RemoveAssTagsFromEmbeddedSrt.php' => [
        'Its rule for each tag is fixed, and Edit Subtitles has no step that shows the tags it removed, so the output holds no choice a person could correct there.',
        'No SRT track of the video passes the Tracks options, or a run from Edit Subtitles planned none. The details list why each track was left out.',
        'No subtitle track matches the Tracks options',
    ],
    'src/Tasks/User/Subtitles/RemoveAssTagsFromSrtFiles.php' => [
        'Its rule for each tag is fixed, and Edit Subtitles has no step that shows the tags it removed, so the output holds no choice a person could correct there.',
    ],
    'src/Tasks/User/Subtitles/RemoveNonEnglishSubtitles.php' => [
        'its language is not in Subtitle Languages to Keep',
    ],
    'src/Tasks/User/Subtitles/RemoveSubtitleTracks.php' => [
        'Remove Subtitle Tracks cannot run on a schedule with',
        'Remove Subtitle Tracks cannot be started by a trigger with',
    ],
    'src/Tasks/User/Subtitles/RenameSubtitles.php' => [
        'Subtitle files are renamed to the names and languages chosen in Edit Subtitles.',
        'The Edit Subtitles plan holds the file but gives it no new name.',
        'Another file holds the new name, and the choice for a taken name in Edit Subtitles is Skip.',
    ],
    'src/Tasks/User/Subtitles/SetLanguagesOfUndeterminedSubtitleFiles.php' => [
        'The text reads as one language, and another file in the folder already has the name the subtitle file would take. Edit Subtitles can keep both files or replace the other one.',
        'To choose its language, select the file and open Edit Subtitles.',
    ],
    'src/Tasks/User/Subtitles/SetLanguagesOfUndeterminedSubtitleTracks.php' => [
        'says how to install it, and Edit Tracks sets a language by hand.',
        'Each undetermined subtitle track is a picture subtitle of a format that holds no text Tesseract can read. Edit Tracks sets its language by hand.',
    ],
    'src/Tasks/User/Subtitles/SkipsVideosTheConversionLeft.php' => [
        'No track of the video passes the Tracks options, or a run from Edit Subtitles planned none. The details list why each track was left out.',
        'No subtitle track matches the Tracks options',
        'No track is in the format the task converts and in a language of Track Languages to Convert, or a run from Edit Subtitles planned none. The reason names them, such as English ASS.',
    ],
    'src/Tasks/User/Subtitles/SubtitleSyncTaskOption.php' => [
        'With Against the Audio, the audio track to listen to. Original Language listens to the track in the film\'s original language, and Track 1 is the first audio track of the video.',
        'With the Custom speed, every time is multiplied by this factor before the offset. 1.0427 makes the subtitle 4.27% longer.',
    ],
    'src/Tasks/User/Subtitles/SyncEmbeddedSubtitles.php' => [
        'The Subtitle Time Offset is 0 and the Subtitle Speed Change is No Change, so every cue would stay where it is.',
        'No SRT track of the video passes the Tracks options, or a run from Edit Subtitles planned none. The details list why each track was left out.',
        'No subtitle track matches the Tracks options',
        'The Sync Method is Against the Audio, and the audio found every selected track that holds cues already in sync. The details list each track.',
    ],
    'src/Tasks/User/Subtitles/SyncSubtitleFiles.php' => [
        'The Subtitle Time Offset is 0 and the Subtitle Speed Change is No Change, so every cue would stay where it is.',
        'The Sync Method is Against the Audio, and the lines already start with the speech.',
        'The Sync Method is Against the Audio, and Tabularr holds no video for the subtitle file to listen to, or could not read which video it belongs to.',
        'The Sync Method is Against the Audio, and the run was stopped, or a library scan started, while Tabularr read the audio of the video.',
    ],
    'src/Tasks/User/Subtitles/TrimSubtitlesToVideoDuration.php' => [
        'It trims the cues at the end of the video, a time it measures rather than guesses, and Edit Subtitles has no step that trims and edits no embedded track by hand, so no editor opens on it.',
        'No subtitle track matches the Tracks options',
    ],
    'src/Tasks/User/Subtitles/UploadSubtitles.php' => [
        'A file holds the name the Upload step chose, and its choice for a taken name is Skip. The upload is discarded.',
        'The name the Upload step chose is longer than {setting:library.long_names} allows, and the details name the limit. A name is refused rather than cut, since a cut name would no longer pair with its video.',
    ],
    'src/Tools/Provisioning/CurlToolDownloader.php' => [
        'Update the list of certificate authorities on this computer, then press Install again.',
    ],
    'src/Tools/Provisioning/GoingBack.php' => [
        'and run it. Setup says that a newer version changed the data and names the backup the older version can go back to, so choose Yes.',
        'choose Yes',
    ],
    'src/Tools/Provisioning/OcrModelInstaller.php' => [
        'for the models, so nothing was downloaded. Check that the account Tabularr runs as can write to its data folder, then press Install again.',
        ', so it was not installed. Check that the account Tabularr runs as can write to that folder, then press Install again.',
        'model was not downloaded, because the download server cannot be reached. Check that this computer reaches the internet, then press Install again.',
        'model was not downloaded, because the download stopped or the server answered with an error. Press Install again.',
        'The downloaded %s model is %s, and Tabularr expects %d, so it was not kept. The download may have stopped early, so press Install again.',
        'The downloaded %s model is not the file Tabularr expects, so it was not kept. Press Install again, and if the same happens, the model has changed where Tabularr downloads it.',
    ],
    'src/Tools/Provisioning/PackageToolReport.php' => [
        ', under Custom Executable Paths.',
    ],
    'src/Updates/UpdateAvailableHealthCheck.php' => [
        'the Updates section of the Status page in Settings',
    ],
    'src/Web/About/ProjectCredits.php' => [
        'Reads the codec, language, and format of every track, which fills the Media Table.',
        'Cuts a video at its black screens, written by Werner Robitza. The black-screen detection in Split Multi-Episode Files is a PHP port of it.',
        'Removes ads from subtitle files, written in Python by KBlixt. Clean Subtitle Files began as a PHP port of its scoring and its English regex profile.',
    ],
    'src/Web/Api/LaunchScope.php' => [
        'scan_gates is not an option of this launch. A scan runs the kind its task names, so launch the scan task that runs it, such as Scan & Update.',
    ],
    'src/Web/Api/V1/Controllers/JobsController.php' => [
        'The API does not stop %s, because it is not a task that Run Task or a trigger starts. Stop it on the Tasks page of Tabularr.',
        'The API does not start %s, which is not a task Run Task or a trigger starts. GET /tasks lists the tasks it starts.%s',
    ],
    'src/Web/Api/V1/Search/SearchRules.php' => [
        ', so the preset\'s conditions on its Details group match no file.',
    ],
    'src/Web/Config/Feature.php' => [
        'Lists only the subtitles in these languages, so that a subtitle in any other language never reaches the page. Add a language to check its subtitles too, and the page then shows a Language filter.',
        'Lists each subtitle track inside a video as well as the subtitle files, and the page then shows an Origin filter. It is off unless you turn it on, because most embedded subtitles are already synced.',
    ],
    'src/Web/Config/TitleTagViews.php' => [
        'Tags with their groups and looks, and the Auto Tagging rules that fill them. A set adds its rules turned off and sends nothing to an app.',
    ],
    'src/Web/Confirm/DeletedRun.php' => [
        'The runs, from the Tasks page and every report of past runs, and the file each Export Table View as CSV run saved',
        'Their result for each file, and with it Undo Rename',
        'The link to them from file history, Title History, schedules, and other runs',
        'Undo Lock of what they locked in Plex, which stays locked',
    ],
    'src/Web/Confirm/EmptiedTrash.php' => [
        'The copies tasks kept of what they replaced, and rejected outputs that could return to Staged Files',
    ],
    'src/Web/Confirm/ForgottenServer.php' => [
        'The record of the fields Tabularr locked there, which Undo Lock and Unlock read',
        'The record of the episode orders Tabularr set there, which Undo reads',
        'Where Get Recent Changes from Managers and Servers last read that server',
    ],
    'src/Web/Confirm/NewDatabase.php' => [
        'Choices made by hand, such as matches, kept folder names, dismissed notices, the subtitles you checked for sync, and the file names Shorten Long Paths for Windows keeps',
        'Settings that are not in config.json, such as task options and the look of the Media Table',
        'Task history, file history, the checksums of your files, the episode orders set in Plex, and the outputs in Staged Files',
    ],
    'src/Web/Confirm/RemovedLibraryData.php' => [
        'Its files from the Media Table',
    ],
    'src/Web/Confirm/RestoredBackup.php' => [
        'A backup of the current state is made first unless Backup Before Restore is off.',
    ],
    'src/Web/Confirm/RetiredFiles.php' => [
        'The files from the Media Table',
    ],
    'src/Web/Confirm/ScannedData.php' => [
        'Task history of the files, and with it Undo Rename and the undo of track edits',
        'The rows of those subtitles on the New Subtitles page',
    ],
    'src/Web/Controllers/ConnectionDataController.php' => [
        'Clear Connection Data is queued for %s.',
    ],
    'src/Web/Controllers/ConnectionsController.php' => [
        'This connection is still selected under Media Servers on one or more library paths. Uncheck it there first.',
    ],
    'src/Web/Controllers/DesktopOpenController.php' => [
        'relayed by a proxy outside Trusted Proxies.',
    ],
    'src/Web/Controllers/ExclusionPreviewController.php' => [
        'With this list, the rules under Indexing Scope take',
        'With the built-in list, the rules under Indexing Scope take',
        'Without the group, the rules under Indexing Scope take',
        'The Auto Tagging rules that name the group could not be read.',
        'on the Title Tags page in Settings.',
        'the Auto Tagging rule',
        'the Auto Tagging rules',
        'A rule set to Maintain takes its tag off a title whose files it no longer looks at, at the next Sync Title Tags run.',
        'The Auto Tagging rule that names',
        'The Auto Tagging rules that name',
    ],
    'src/Web/Controllers/FileDialogController.php' => [
        'Open Bulk Rename again because the folder changed while the dialog was loading.',
    ],
    'src/Web/Controllers/FileStreamController.php' => [
        'The transcode folder cannot be written: %s%s Playback that needs converting',
    ],
    'src/Web/Controllers/LibraryController.php' => [
        'Purge Scanned Data was not queued:',
        'Purge Scanned Data queued.',
        'Choose the path\'s Media Type: Movie, Series, Music, or Other.',
    ],
    'src/Web/Controllers/LibraryMaintenanceController.php' => [
        'Re-read MediaInfo is already running.',
        'Re-read MediaInfo is queued.',
        'Get Latest from Media Managers is already running.',
        'Get Latest from Media Managers is already queued, so nothing was added.',
        'Added these folders to Get Latest from Media Managers, which was already queued.',
        'Get Latest from Media Managers is queued.',
        'Ask Connections to Rescan is already queued, so nothing was added.',
        'Purge Scanned Data was not queued:',
        'Purge Scanned Data queued.',
        ', so Re-read Names is still owed.',
    ],
    'src/Web/Controllers/MediaTableController.php' => [
        '%s Refused %d IDs, more than the %s a path list carries.',
        'A folder outline was asked for outside Folder View.',
        'Only Folder View lists its folders.',
    ],
    'src/Web/Controllers/MetadataChoicesController.php' => [
        'The episode order of one series is changed on its card under Episode Matching on the Metadata Matches page.',
        'Metadata Choices was not opened:',
    ],
    'src/Web/Controllers/MetadataLockController.php' => [
        'Unlock Metadata was not queued title=',
        'Unlock Titles and Summaries in Media Servers is queued for this series or movie.',
        'Undo Lock failed id=',
    ],
    'src/Web/Controllers/NewSubtitlesController.php' => [
        'This subtitle is ignored, and New Subtitles lists it on Ignored.',
        'ignored, and New Subtitles lists',
        'Choose a subtitle to list on Waiting again.',
        'on Waiting again.',
        'Mark as Checked runs as a task for',
        ', because that is more than it marks at once. The list is drawn again when the task ends, and the Task Monitor shows how far it is.',
        'marked as checked, and New Subtitles lists',
        'on Checked.',
    ],
    'src/Web/Controllers/OnlinePresetController.php' => [
        'Send All to My Tabularr opened a page with no collection\'s ID.',
    ],
    'src/Web/Controllers/PathActionController.php' => [
        'Destination Path is required.',
        'New Name must be a bare folder name, with no slashes, and not "." or "..".',
        'New Name must be a bare file name, with no slashes, and not "." or "..".',
    ],
    'src/Web/Controllers/PlexProviderSettingsController.php' => [
        'Or add the provider in Plex yourself with the steps of Add It Manually.',
        'The Tabularr Metadata Provider is off.',
        'The Tabularr Metadata Provider:',
    ],
    'src/Web/Controllers/PlexmatchController.php' => [
        'Write .plexmatch Files is queued for this series.',
        'Remove .plexmatch Files is queued for this series.',
        'Rename Files to Episode Order is queued for this series.',
        'Rename Files in Media Manager is queued for',
        'Rename in Sonarr was not queued title=',
        'Reorder Files queued nothing title=',
    ],
    'src/Web/Controllers/PresetBrowserController.php' => [
        'Choose Included or Online.',
    ],
    'src/Web/Controllers/ProviderMatchController.php' => [
        'Metadata Matches has no such area.',
    ],
    'src/Web/Controllers/ReleaseInfoController.php' => [
        'Release Info dialogPost:',
        'Retry Update applies only to the files that failed.',
        'Release Info supports at most',
        'Release Info is only available for a title folder or a season folder within it.',
    ],
    'src/Web/Controllers/ScheduleController.php' => [
        'Automatic is available only for Scan & Update and Deep Scan & Update system schedules.',
        'Only Edit Tracks schedules may use multiple presets.',
    ],
    'src/Web/Controllers/SecurityController.php' => [
        'Not saved, because %s covers every address. To allow every network, set a password and set Network Access to Anywhere.',
        'Save again and confirm to allow Anywhere anyway, or serve Tabularr over HTTPS first.',
        'Saved. Network access is Local Network Only, because remote access needs a password.',
        'Reachable From applies to a Desktop install only.',
        'Not saved, because other devices reach Tabularr and would use it without signing in. Set Reachable From to This Computer Only first, or keep a password with Authentication Required at Enabled.',
        'Not saved, because other devices may connect only while each one signs in. Set a password and set Authentication Required to Enabled.',
        'Not saved, because Local Network Only would refuse this device. Keep Anywhere, or add its network to Allowed Networks.',
    ],
    'src/Web/Controllers/SelectionTrashController.php' => [
        'The Delete dialog was opened with nothing selected.',
        'The Delete dialog posted mode "%s" with %s.',
        'The Delete dialog refused the trash folder.',
        'The Delete dialog refused a post:',
        'The Delete dialog queued %s for the trash in %s mode.',
        'The Delete dialog queued %s with %s%s.',
        'Check Confirm Removal to remove the titles from',
        '/^Remove from\\s+/',
    ],
    'src/Web/Controllers/SetEpisodeOrderController.php' => [
        'Set Episode Order fetched no orders: the request named no series.',
        'The series of Set Episode Order were not checked: the connection is gone.',
        'Set Episode Order did not look for new orders: the series or the connection is gone.',
        'Look for New Orders was not started:',
        'Set Episode Order in Media Servers was not started:',
    ],
    'src/Web/Controllers/SettingsBackupController.php' => [
        'That support file is gone from the support folder. Choose %s in the Support section of the Logs page in Settings to write a new one.',
        'Export Library List could not be queued:',
        'Tabularr could not sign the download, because it cannot write its key into the runtime folder. The Events page has the reason.',
        'This download link has expired. Choose Download again on the Backups page of Settings.',
        'This download link has expired. Choose Download again in the Support section of the Logs page in Settings.',
        'Optimize Databases could not be queued:',
    ],
    'src/Web/Controllers/SettingsEventsController.php' => [
        'the start sets the damaged runtime.db aside and starts a new one, which begins with an empty Events page.',
        'The events could not be read, because Optimize Databases found damage in runtime.db, the file that holds them,',
        'If the next search fails too, run Optimize Databases on the',
    ],
    'src/Web/Controllers/SettingsSaveController.php' => [
        'The Timezone was saved, and not every schedule moved to it.',
        'Metadata Priority could not be saved.',
        'Rebuild Title Metadata is queued and applies it to every title.',
        'Rebuild Title Metadata could not be queued, so titles keep their values for now.',
        'Encoder Prepended Character must be one valid filename character.',
        'Encoder Queue Check is not a recognized option.',
        'Detailed MediaInfo is not a recognized option.',
        'Check New Subtitles Against the Audio is not a recognized option.',
        'Hard-Linked Files is not a recognized option.',
        'Finished Output is not a recognized option.',
        'Dismiss Action is not a recognized option.',
        'Custom Folder needs a Temp Folder. Choose a folder, or set Working File Location back to Beside the File.',
        'Settings updated: 1 value changed on the Subtitles page.',
        'Client Filesystem must be Windows or Linux / macOS.',
        'Exclude Path Patterns under %s holds "%s", which cannot be used: %s',
        'set to Automatic.',
    ],
    'src/Web/Controllers/SetupConnectionsController.php' => [
        'Choose Scan Requests from its choices.',
    ],
    'src/Web/Controllers/SubtitleApplyController.php' => [
        'The files that changed after Edit Subtitles read them were asked for without a run.',
        'The files Move to Trash left were asked for without a run.',
        'Could not read the files Move to Trash left in run',
        'The files Move to Trash left could not be read.',
    ],
    'src/Web/Controllers/SubtitleManagerController.php' => [
        'Edit Subtitles opened with no files and no folder.',
        'Edit Subtitles asked for a file row with no video ID.',
        'Edit Subtitles asked for a step 2 that does not exist:',
        'Edit Subtitles refused a step 2 request:',
        'Edit Subtitles could not route a',
        'Edit Subtitles refused an Upload step:',
        'Edit Subtitles could not remember',
    ],
    'src/Web/Controllers/TaskPresetPageController.php' => [
        'Nothing can use this preset, because Run Task, a schedule, and a trigger cannot start',
    ],
    'src/Web/Controllers/TasksController.php' => [
        'duplicatePreset refused an Edit Tracks preset presetId=',
        'An Edit Tracks preset is duplicated from its recipe builder.',
        'saved no CSV file, or its file was deleted. Run Export Table View as CSV again to save a new one.',
        'Run for Real failed id=',
        'Edit Options launch failed id=',
        'Undo Rename failed id=',
    ],
    'src/Web/Controllers/TitleActionController.php' => [
        'Edit Title dialog refused title=%d connection=%d.',
        'Edit Title dialog found no title %d.',
        'Read the Edit Title changes.',
        'Edit Title save failed error="%s"',
    ],
    'src/Web/Controllers/TitleHistoryController.php' => [
        'Scan & Update was not queued after a title change:',
        'Scan & Update could not be queued:',
        'Scan & Update reads the title again next.',
    ],
    'src/Web/Controllers/TitleTagController.php' => [
        'Rule saved. The next Sync Title Tags run applies it, and Run Now applies it at once.',
        'The rule %s arrived turned off, because a file starts no work by itself. Check it on the Auto Tagging page of %s, and turn it on there.',
        'The rules %s arrived turned off, because a file starts no work by itself. Check each one on the Auto Tagging page of %s, and turn it on there.',
    ],
    'src/Web/Controllers/TitleTagEditorController.php' => [
        'Choose Shown or Hidden for Media Panel.',
    ],
    'src/Web/Controllers/TitleTagPageController.php' => [
        'Choose Shown or Hidden for Media Panel.',
        'Choose Import or Skip.',
    ],
    'src/Web/Controllers/TitleTagSyncController.php' => [
        'Choose Off, Review, or Automatic.',
    ],
    'src/Web/Controllers/TrackEditorController.php' => [
        'This output opens in Edit Subtitles, not Edit Tracks.',
        'The file changed after Edit Tracks opened. Close it and open it again.',
        'The tracks of this file have not been read. Scan it, then open Edit Tracks again.',
        'Two tracks of this file share one position, so it cannot be edited. Scan it, then open Edit Tracks again.',
        'The tracks of this file changed after Edit Tracks opened. Close it and open it again.',
    ],
    'src/Web/Controllers/TrackPresetController.php' => [
        'This is not an Edit Tracks preset.',
        'Edit Tracks preset not found.',
    ],
    'src/Web/Controllers/TriggerHookController.php' => [
        'Another app still calls a trigger of an earlier installation. Remove that webhook in the calling app\'s Connect settings.',
    ],
    'src/Web/Controllers/WorkFolderController.php' => [
        'remove: Purge Scanned Data was not queued:',
        'Purge Scanned Data queued.',
    ],
    'src/Web/Help/HelpSubject.php' => [
        'What the Tabularr Metadata Provider needs',
        'Why Rename Files to Episode Order keeps watch history',
        'Why Write .plexmatch Files keeps watch history',
        'Why Remove .plexmatch Files keeps watch history',
    ],
    'src/Web/PlexProvider/PlexProviderStatus.php' => [
        'still asks the old address. Add the new one with Add to Plex.',
        'has the old address and keeps asking it. Add the new one with Add to Plex.',
        'Plex has not asked yet. Add the address with Add to Plex, or add it in Plex yourself with the steps of Add It Manually.',
        'fetched from TVDB before its connection had your API key. Get Latest from TVDB fetches them with it.',
    ],
    'src/Web/Presenters/CompareTitleRow.php' => [
        'Search Match below changes only Tabularr\'s match.',
    ],
    'src/Web/Presenters/ConnectionDataText.php' => [
        'Tags, tag sync settings, and what a restore from Trash monitors again stay too.',
        'Your files stay, the subtitles it downloaded included, and the New Subtitles page keeps its rows without the provider and the score of each subtitle.',
        'A task deletes it in the background. The freed space returns to the disk after Optimize, in',
    ],
    'src/Web/Presenters/Diff/SubtitleCompareDiff.php' => [
        'Only in the Before file',
        'Only in the After file',
    ],
    'src/Web/Presenters/EpisodeMatchingPlace.php' => [
        'on the Metadata Matches page, with this series found by',
    ],
    'src/Web/Presenters/EpisodeOrderFailureText.php' => [
        ', so a scan no longer asks for it. Scan & Update and Fetch Other Orders do.',
    ],
    'src/Web/Presenters/EpisodeOrderGroup.php' => [
        'Each series listed here has no match on TMDB or on TVDB, so Tabularr holds none of its episodes. Choose its match under Title Matching, or add the series to TMDB or TVDB if neither has it.',
    ],
    'src/Web/Presenters/EpisodeOrderReaches.php' => [
        'In Absolute, Emby moves the watched marks of later seasons to other files and hides some files as duplicates.',
        'Tabularr sets a TMDB episode group in Jellyfin only when it is the series\' one DVD or one Absolute group.',
        'does not list this order under Display order for this series.',
        '.plexmatch Files',
        'This series has no TVDB ID.',
    ],
    'src/Web/Presenters/EpisodeOrderReviewRow.php' => [
        'The Choose Episodes button on the series\' card under Episode Matching opens those files.',
        'on the Metadata Matches page, with this series found by',
        'on the Metadata Matches page, with this series',
        'offers each order under Display order',
    ],
    'src/Web/Presenters/EpisodeRenameStopWords.php' => [
        'in the Metadata Matches dialog, which the Edit menu of the series\' right-click menu in the Media Table opens.',
    ],
    'src/Web/Presenters/EpisodeServerShows.php' => [
        'when Finish Media Server Reads runs',
    ],
    'src/Web/Presenters/LibraryAccessLink.php' => [
        'Library Access is read only, so',
    ],
    'src/Web/Presenters/MatchesMenu.php' => [
        'view of the Metadata Matches page',
    ],
    'src/Web/Presenters/MatchesNote.php' => [
        'Turn it on in the Title Matching section of the Metadata page of Settings',
        'Turn on TMDB on the Connections page of Settings',
        'Turn on TMDB or TVDB on the Connections page of Settings',
        'Turn on TMDB and TVDB on the Connections page of Settings',
    ],
    'src/Web/Presenters/MatchesOverviewModel.php' => [
        'series waits for its match under Title Matching.',
        'series wait for their match under Title Matching.',
    ],
    'src/Web/Presenters/MediaDetailTitlePanel.php' => [
        'serves this series from another source than TVDB, so it holds no TVDB ID, and Tabularr finds the series on TMDB',
    ],
    'src/Web/Presenters/NewSubtitleAlert.php' => [
        'in Edit Subtitles.',
        'Open Edit Subtitles on Basic Sync with the speed',
        'Open Edit Subtitles on Basic Sync with',
    ],
    'src/Web/Presenters/NewSubtitleAlerts.php' => [
        'Tabularr does not check new subtitles against the audio, because Check New Subtitles Against the Audio is Off.',
        'Tabularr checks a subtitle against the audio when you ask, because Check New Subtitles Against the Audio is When Asked.',
    ],
    'src/Web/Presenters/NewSubtitleDownload.php' => [
        'follows on the Connections page, so',
    ],
    'src/Web/Presenters/NewSubtitlePageRow.php' => [
        'No subtitle manager offers Delete and Blacklist for a subtitle inside the video.',
        'No subtitle manager offers Delete and Blacklist for this subtitle yet, because Tabularr has not read the subtitle manager\'s history of it.',
        'No subtitle manager offers Delete and Blacklist for this subtitle, because no subtitle manager downloaded it.',
        'A subtitle inside the video is removed with Edit Tracks, because it has no file of its own to move to the trash.',
        '. The Events page says why.',
    ],
    'src/Web/Presenters/NewSubtitlesView.php' => [
        'Every subtitle New Subtitles lists',
    ],
    'src/Web/Presenters/QuitDetail.php' => [
        'from the Start menu or the tray.',
    ],
    'src/Web/Presenters/RenameUndoButton.php' => [
        'Undo lasts as long as the list of the run\'s files, which Task Result Retention cleared.',
    ],
    'src/Web/Presenters/ScheduleRunNotes.php' => [
        'Missed on %s, while Tabularr was not running. It waits for its next regular run, because Run Missed Schedules After Startup is off.',
        'Skipped on %s, because Deep Scan & Update runs on %s and reads everything it would.',
    ],
    'src/Web/Presenters/ServerShowsRightSentence.php' => [
        'Write .plexmatch Files writes a .plexmatch file that tells Plex the episode of each of',
        'Rename Files to Episode Order renames',
    ],
    'src/Web/Presenters/ServerShowsWrongRow.php' => [
        'Some of these files have out-of-date file names, which give other episode titles or numbers than the ones Sonarr has for them. Rename in Sonarr gives each file the file name Sonarr gives its episode.',
    ],
    'src/Web/Presenters/StagedFilesPresenter.php' => [
        'Open the original in Edit Tracks with the presets and edits of this run, and run Edit Tracks again from there',
        'Open the original in Edit Subtitles with the options of this run, and run',
    ],
    'src/Web/Presenters/TagConfirm.php' => [
        '. The next sync leaves those connection tags out until you restore them under Skipped.',
        '→ Skipped.',
        'The next Sync Title Tags run applies it, and Run Now applies it at once.',
        'The next Sync Title Tags run applies them, and Run Now applies one at once.',
    ],
    'src/Web/Presenters/TaskFileCard.php' => [
        'The task made a new version of this file, which waits in Staged Files to be accepted or rejected.',
        'The task left this file as it was, because the output of an earlier run still waits in Staged Files.',
        'The new version the task made was rejected in Staged Files, so the file stays as it was.',
    ],
    'src/Web/Presenters/TitleHistoryPresenter.php' => [
        '” by Shorten Long Paths for Windows, which keeps it.',
        'Hidden from Metadata Matches for',
        'Shown again on Metadata Matches for',
        'Original title used.',
        'Original title choice cleared.',
    ],
    'src/Web/Presenters/TitleTagChangeText.php' => [
        'section of Edit Title Tags',
        'by the Auto Tagging rule “',
        'by an Auto Tagging rule that was deleted since',
    ],
    'src/Web/Presenters/TitleTagGroups.php' => [
        'Added by an Auto Tagging rule.',
    ],
    'src/Web/Presenters/TrashCopyRoleVocabulary.php' => [
        'A staged output you rejected in Staged Files.',
    ],
    'src/Web/Presenters/VersionTagSettingsPresenter.php' => [
        'under Custom Formats.',
    ],
    'src/Web/Query/FolderStructureKeeper.php' => [
        'The folders of the Folder view could not be kept.',
    ],
    'src/Web/Query/KeptFlatOrders.php' => [
        'Kept Flat view order made ready after the first block in %.2fms (files=%s).',
        'This Flat view reads what the journal of changed files does not cover, so its order is not kept.',
        'Kept Flat view order read past the changed files in %.2fms.',
        'Kept Flat view order built in %.2fms (read=%.2fms files=%s).',
    ],
    'src/Web/Query/KeptFolderViews.php' => [
        'Kept Folder view made ready as the run starts in %.2fms (files=%s).',
        'This Folder view reads what the journal of changed files does not cover, so its count is not kept across writes.',
        'Kept Folder view brought up to date in %.2fms (moved=%s files=%s dirs=%s).',
        'Kept Folder view built in %.2fms (read=%.2fms files=%s dirs=%s).',
        'A table the journal of changed files does not cover changed, so the kept Folder view is counted the usual way until a run end builds it again.',
    ],
    'src/Web/Query/MediaTableTitleTagRuleMatcher.php' => [
        'Work folder titles loaded.',
    ],
    'src/Web/Query/TitleSetMaterializer.php' => [
        'WHEN mt.title GLOB \'[Aa] [0-9A-Za-z]*\' THEN substr(mt.title, 3)',
        'WHEN mt.title GLOB \'[Aa][Nn] [0-9A-Za-z]*\' THEN substr(mt.title, 4)',
    ],
    'src/Web/Repositories/DefaultFolderViewCount.php' => [
        'The default Folder view holds %s files in %s folders, read in %.2f ms as the run ends.',
    ],
    'src/Web/Repositories/EpisodeOrderReviewRepository.php' => [
        'Media Server: No Match split.',
        'Media Server: No Match split read.',
        'the newest runs of Set Episode Order in Media Servers',
        'Runs of Set Episode Order in Media Servers read.',
    ],
    'src/Web/Repositories/MediaDetailRepository.php' => [
        'No provider row to read the Details of.',
        'Provider Details loaded for row',
    ],
    'src/Web/Repositories/MediaRowEnrichmentRepository.php' => [
        'Only When matches fetched.',
    ],
    'src/Web/Repositories/MediaTableRepository.php' => [
        'Table generated from the kept Flat view order in %.2fms (fetched_rows=%d total_rows=%s page=%d sort=%s dir=%s).',
    ],
    'src/Web/Repositories/NewSubtitleDetailsRepository.php' => [
        'Read the hashes and videos of New Subtitles rows',
        'Read the videos of New Subtitles rows',
        'Read the lengths of the subtitle tracks of New Subtitles rows',
        'Find the New Subtitles rows of the files to delete',
    ],
    'src/Web/Runtime/RequestTimingPolicy.php' => [
        'The Media Table took longer than expected to respond.',
        'A Settings page took longer than expected to respond.',
    ],
    'src/Web/Security/AuthenticationDisabledHealthCheck.php' => [
        'Set a password on the Security page of Settings, or dismiss this reminder for seven days.',
    ],
    'src/Web/Security/CsrfExemptRouteRegistry.php' => [
        'Starts an Update Library Statistics task.',
        'Asks the disk about a folder the caller names, anywhere while Tasks Outside Libraries is Allowed.',
    ],
    'src/Web/Security/CsrfGuard.php' => [
        'Set the proxy to pass the Host header through, or set Tabularr Address under',
    ],
    'src/Web/Security/HostNameGuard.php' => [
        'If you open Tabularr by this name, add it to the Allowed Host Names setting on the',
        'Added %s to Allowed Host Names, because a signed-in browser opened Tabularr by this name.',
        'and add the name to the Allowed Host Names setting on the',
    ],
    'src/Web/Security/LoopbackRelayHealthCheck.php' => [
        'X-Forwarded-For in its place and list it in Trusted Proxies.',
    ],
    'src/Web/Security/NetworkAccessGuard.php' => [
        'To allow other networks, set a password and set Network Access to Anywhere in',
    ],
    'src/Web/Security/RelayedVisitorsHealthCheck.php' => [
        'gives every visitor the same address, so Tabularr cannot tell them apart and Local Network Only refuses none of them.',
        'Local Network Only refuses no visitor here',
        'Docker Desktop gives every visitor the same address, so Local Network Only refuses none of them, and anyone who reaches the port gets the sign-in page.',
    ],
    'src/Web/Security/RemoteAccessNeedsPasswordHealthCheck.php' => [
        'Devices outside the local network are refused until a password is set, although Network Access is Anywhere.',
        'Set a password, or set Network Access to Local Network Only.',
    ],
    'src/Web/Security/SignInWithoutAccount.php' => [
        ', choose how visitors sign in under Authentication, set a username and a password, and save.',
    ],
    'src/Web/Security/UntrustedProxyHealthCheck.php' => [
        'A proxy is not in Trusted Proxies',
        'If a reverse proxy runs at %1$s, add it to Trusted Proxies.',
    ],
    'src/Web/Services/DatabaseRecoveryGate.php' => [
        'Choose Restore Backup to try again.',
    ],
    'src/Web/Services/EpisodeOrderReview.php' => [
        'Media Server: No Match counted.',
        'Media Server: No Match page read.',
        'Hidden. It stays under Hidden until you unhide it.',
        'the library\'s default, Alternate, which is TVDB Aired',
    ],
    'src/Web/Services/Files/NfoCompareReader.php' => [
        'Only a dry run of Write NFO Files can be compared',
    ],
    'src/Web/Services/ImportPlanBuilder.php' => [
        'write permission on %s. Choose Copy Here, or give that account write permission.',
        '%s is already inside your library folder %s. Use Move or Copy to put it somewhere',
        'else, or run Scan & Update if the library does not list it yet.',
    ],
    'src/Web/Services/LibraryPathMetadata.php' => [
        'Metadata Priority again.',
        'Rename Files, Rename Title Folders to Match Media Manager, and templates use them from their next run.',
        'The next Get Recent Changes from Metadata Providers asks it.',
    ],
    'src/Web/Services/MatchesOverview.php' => [
        'Metadata Matches counted.',
    ],
    'src/Web/Services/MediaManagerTriggerWebhook.php' => [
        'Tabularr does not know the address it is reached at. Set Tabularr Address on',
        'The webhook "%1$s" is still in %2$s, because %3$s Remove it in %2$s under %4$s.',
        'Set Tabularr Address on %s to an address that %s can reach.',
    ],
    'src/Web/Services/MediaTableContextResolver.php' => [
        'preset in the Columns menu, or choose the columns you want and save them as "%s" again.',
        'Work folder scope applied.',
    ],
    'src/Web/Services/MediaTableService.php' => [
        'Media Table payload prepared.',
        ', so the filter\'s conditions on its Details group match no file.',
        ', so the styles on its Details group mark nothing.',
        'Media Table shell payload prepared.',
    ],
    'src/Web/Services/MediaTitleFolderChoiceService.php' => [
        'The rows are not from a Find Renamed Title Folders',
    ],
    'src/Web/Services/MetadataChoiceEditor.php' => [
        'The providers could not be asked again. The next Get Recent Changes from Metadata Providers asks them.',
        'The next Get Recent Changes from Metadata Providers asks it.',
        'Metadata Choices takes at most',
    ],
    'src/Web/Services/MetadataChoiceFields.php' => [
        'the order of Metadata Priority',
        ', from Metadata Priority',
    ],
    'src/Web/Services/MetadataChoicePreview.php' => [
        'Rename Files, Rename Title Folders to Match Media Manager, and templates use',
    ],
    'src/Web/Services/MigrationGate.php' => [
        'The database was not updated, because its backup could not be made; Tabularr is not serving requests.',
        'Try Again is for a browser that may read why the update stopped.',
        'A person chose Try Again on the page of the stopped update, so the update starts its tries again.',
    ],
    'src/Web/Services/NewSubtitleRequests.php' => [
        'None of these subtitles is a file in Bazarr\'s history that waits on the New Subtitles page without a request on its way.',
        'Ask the Subtitle Manager could not be started.',
        'The subtitle is no longer on the New Subtitles page, so there is nothing to compare.',
    ],
    'src/Web/Services/NewSubtitleRows.php' => [
        'New Subtitles reads it again once',
    ],
    'src/Web/Services/NewSubtitleStrip.php' => [
        'This subtitle is marked as checked on the New Subtitles page.',
        'This subtitle is ignored on the New Subtitles page.',
    ],
    'src/Web/Services/NewSubtitlesMarkTask.php' => [
        'Mark New Subtitles as Checked could not be started.',
    ],
    'src/Web/Services/NewSubtitlesStore.php' => [
        'The status counts of New Subtitles are not counts.',
        'The selection counts of New Subtitles are not counts.',
    ],
    'src/Web/Services/OnlinePresetBrowser.php' => [
        'This link is to a tag set. Import it on the Title Tags page, under Tag Sets.',
        'Online Presets is off, so no version is known.',
    ],
    'src/Web/Services/ProviderDetailsChange.php' => [
        'Delete Provider Details is queued to delete the details %s kept.',
        'The details %s kept stay until Delete Provider Details runs, because it could not be queued. The log says why.',
    ],
    'src/Web/Services/ProviderMatchReview.php' => [
        'Metadata Matches read.',
        'The address names the Title:',
        'The address names a view that Metadata Matches does not have, so',
        'Title: No Match counted.',
        'Hidden in Metadata Matches. No candidate was close enough to accept.',
        'Hidden in Metadata Matches.',
        'Hidden. It stays under Hidden until you unhide it.',
        'Unhidden. It is listed under Title: No Match or Title: Missing',
        'Title hidden from Metadata Matches.',
        'Title unhidden in Metadata Matches.',
        'Search Missing queued.',
        'Metadata Matches rows built.',
        'Metadata Matches details read.',
        'Waits in Metadata Matches. No candidate was close enough to accept.',
    ],
    'src/Web/Services/RenameInSonarr.php' => [
        'Rename in Sonarr previewed.',
        'Rename in Sonarr queued.',
    ],
    'src/Web/Services/ReorderFiles.php' => [
        'Reorder Files read.',
        'Rename Files in Media Manager is queued for',
        'Rename Files to Episode Order is queued for this series, and it renames',
        'Once it has named them, it queues Join Video Parts, which joins the parts into one file',
        'Join Video Parts was not queued, so the parts stay two files, and Plex shows them as one episode.',
        'Then run Join Video Parts on the first part.',
        ', which then waits on the Staged Files page until you accept it.',
        'Join Video Parts is queued after it and joins the parts into one file',
    ],
    'src/Web/Services/RestoreOfferGate.php' => [
        'Check the box that says you understand what is lost, and choose Restore Backup again.',
        'Choose Restore Backup to try again.',
    ],
    'src/Web/Services/SetEpisodeOrderPreview.php' => [
        'Set Episode Order in Media Servers read %s in %d ms%s: the series %d ms, its episodes %d ms, the order %d ms for %d seasons, the rest of the plan %d ms.',
    ],
    'src/Web/Services/StarterRuleCopyFollow.php' => [
        'The Auto Tagging rule "%s" was an unchanged copy of the starter rule "%s", so it now has the starter\'s present conditions, file extensions, and description%s.',
    ],
    'src/Web/Services/StarterRuleCopyUpgrade.php' => [
        'The Auto Tagging rule "%s" in the imported file was an unchanged copy of an earlier form of the starter rule "%s", so it arrives with the starter\'s present conditions, file extensions, and description.',
    ],
    'src/Web/Services/StyleWhenMatcher.php' => [
        'Only When match for style %s in %.2fms (files=%d, matched=%s).',
    ],
    'src/Web/Services/SubtitleManager/SubtitleAction.php' => [
        'Embed into the Video',
    ],
    'src/Web/Services/SubtitleManager/SubtitleActionRules.php' => [
        'Basic Sync reads SRT, WebVTT, ASS, and SSA files and SRT tracks only.',
        'Sync to Audio reads SRT, WebVTT, ASS, and SSA files and SRT tracks only.',
    ],
    'src/Web/Services/SubtitleManager/SubtitleChangedFiles.php' => [
        'Read the files that changed after Edit Subtitles read them.',
    ],
    'src/Web/Services/SubtitleManager/SubtitleCleanPreviewer.php' => [
        'Edit Subtitles could not preview Clean on',
    ],
    'src/Web/Services/SubtitleManager/SubtitleConvertPanelPresenter.php' => [
        'The task cleans the converted track too, as Clean Subtitle Files does.',
    ],
    'src/Web/Services/SubtitleManager/SubtitleConvertPreviewer.php' => [
        'Edit Subtitles could not preview Convert on',
        'Edit Subtitles could not preview the clean after Convert on',
    ],
    'src/Web/Services/SubtitleManager/SubtitleCoverStep.php' => [
        'Edit Subtitles could not preview Cover on',
    ],
    'src/Web/Services/SubtitleManager/SubtitleEditStep.php' => [
        'Edit Subtitles could not read the cues of',
    ],
    'src/Web/Services/SubtitleManager/SubtitleFileActionStep.php' => [
        'Embed into the Video',
    ],
    'src/Web/Services/SubtitleManager/SubtitleFixStep.php' => [
        'Edit Subtitles could not preview Fix on',
    ],
    'src/Web/Services/SubtitleManager/SubtitleStepOptions.php' => [
        'Edit Subtitles lists no presets:',
    ],
    'src/Web/Services/SubtitleManager/SubtitleStepTextReader.php' => [
        'Edit Subtitles cannot read',
        'Edit Subtitles cannot read the extracted track',
    ],
    'src/Web/Services/SubtitleManager/SubtitleSyncPreviewer.php' => [
        'Edit Subtitles could not read the cues of',
        'for Basic Sync:',
    ],
    'src/Web/Services/SubtitleManager/SubtitleTrashWaits.php' => [
        'Read the files Move to Trash left.',
        'Move to Trash left %s where it is, %s It can move to the trash %s, so apply Move to Trash to it again then.',
        'Move to Trash left %s where they are, %s They can move to the trash at these times, so apply Move to Trash to them again then: %s%s.',
    ],
    'src/Web/Services/SubtitleManager/SubtitleTreePresenter.php' => [
        'Tesseract read this file from pictures. Correct it in the Edit step, then accept it on the Staged Files page.',
    ],
    'src/Web/Services/SubtitleManager/SubtitleTreeService.php' => [
        'Edit Subtitles opens on a title folder or a folder inside one.',
    ],
    'src/Web/Services/SubtitleManager/SubtitleViewState.php' => [
        'Edit Subtitles remembers no field named',
    ],
    'src/Web/Services/SubtitleManagerTriggerWebhook.php' => [
        '%s now calls this trigger. Use Test Connection in %s to check that it reaches Tabularr.',
    ],
    'src/Web/Services/TaskTargetNotices.php' => [
        'Watch history of %s is saved and not put back, because %s is off under %s Permissions in',
    ],
    'src/Web/Services/TrackEditor/TrackEditPreviewService.php' => [
        'The tracks of this file have not been read. Scan it, then open Edit Tracks again.',
    ],
    'src/Web/Services/TrackEditor/TrackEditorPresenter.php' => [
        'The tracks of this file have not been read. Scan it, then open Edit Tracks again.',
        'Edit Tracks changes MKV, MP4, and M4V files only.',
    ],
    'src/Web/Services/TrackEditor/TrackIssueEvaluationService.php' => [
        'The track could not be read. Check Subtitle Content tries again.',
    ],
    'src/Web/Services/TrackEditor/TrackIssueRefreshService.php' => [
        'This file changed after Edit Tracks opened. Close it and open it again.',
        'The tracks of this file have not been read. Scan it, then open Edit Tracks again.',
        'The tracks of this file changed after Edit Tracks opened. Close it and open it again.',
    ],
    'src/Web/Services/TrackEditor/TrackPresetLabels.php' => [
        'Also Remove Tracks with No Language',
    ],
    'src/Web/Services/TrackEditor/TrackPresetResultPresenter.php' => [
        'Also Remove Tracks with No Language',
        'a hand edit in Edit Tracks',
        'With Skip the File, this file would be left as it is and listed as skipped.',
    ],
    'src/Web/Services/TrackEditor/TrackPresetResultService.php' => [
        'Edit Tracks changes MKV, MP4, and M4V files only.',
    ],
    'src/Web/Services/TrackEditor/TrackPresetWarnings.php' => [
        'Original title is the title the last run wrote, so each run of this template adds to it.',
        'A title such as Signs is the only mark of most forced subtitles, and Track Names takes it away. Set Forced Flag to From Title to keep them forced.',
    ],
    'src/Web/Services/TrackEditor/TrackTemplateCopyFollow.php' => [
        'The Edit Tracks preset "%s" was an unchanged copy of the template "%s", so it now has the template\'s present order and description%s.',
    ],
    'src/Web/Services/UploadPlanBuilder.php' => [
        'One of the files is already in this folder. Choose Replace Existing Files or Keep Both Files to upload it.',
        '%s of the files are already in this folder. Choose Replace Existing Files or Keep Both Files to upload them.',
    ],
    'src/Web/Services/WebUrlValidator.php' => [
        'The Web URL is not one a browser can open. Use the whole address, e.g. https://sonarr.example.com:8989.',
        'The Web URL needs http:// or https://, because without it a browser reads the URL as a folder',
        'The Web URL has to start with http:// or https://, not',
        'The Web URL has no server name in it. Use the whole address, e.g. https://sonarr.example.com:8989.',
    ],
    'src/Web/Setup/AppReachCheck.php' => [
        'Tabularr Address is empty.',
    ],
    'src/Web/Setup/MatchingSettings.php' => [
        'The First Source setting of a library path or a title. Where none is chosen, the order in the Metadata Priority section of',
        'The Language setting of a library path or a title. Where none is chosen, the Provider Language setting in the Metadata Providers section of',
        'The Certification Country setting of a library path or a title. Where none is chosen, the setting of the same name in the Metadata Providers section of',
        'The Use Original Title setting of a library path or a title. Where none is chosen, the setting of the same name in the Metadata Providers section of',
    ],
    'src/Web/Setup/SetupChecklist.php' => [
        'Not saved in Setup.',
        ', Get Recent Changes from Managers and Servers',
        ', Get Recent Changes from Managers and Servers off',
        'No subtitle is listed, and the top bar shows no link to New Subtitles',
        'Tabularr asks presets.tabularr.com for nothing, except for a preset link that you paste into Import',
    ],
    'src/Web/Setup/SetupConnections.php' => [
        'Choose a Provider Language from the list.',
        'Choose Series Matching and Movie Matching from their choices.',
    ],
    'src/Web/Setup/SetupSafetyStep.php' => [
        'With Library Access on Read Only, Tabularr still uses it to play files and to check them.',
        'With Library Access on Read Only, Tabularr still uses it to read the subtitles and the track details of MKV files.',
        'Scan Requests needs no change.',
    ],
    'src/Web/Setup/SetupSchedules.php' => [
        'Library Scan takes',
        'Library Scan needs a time such as 02:00.',
        'Schedule "%s" was changed in Setup.',
    ],
    'src/Web/Setup/SetupSecurityStep.php' => [
        'Devices on your local network reach Tabularr, and so does any network in Allowed Networks. Every other request is refused.',
        'This Computer Only is a choice in the Mac app, and on Windows where Setup installed Tabularr in your Windows account. Here Tabularr runs',
        'Sign-in is on, and a device on your local network skips it, because Authentication Required is Disabled for Local Addresses.',
    ],
    'src/Web/Setup/SetupTriggers.php' => [
        'Set Tabularr Address before Setup adds a trigger, because each app calls Tabularr there.',
        'Tabularr Address cleared.',
        'is removed or turned off, so Setup wrote no webhook for it.',
        '%1$s holds a webhook named "%2$s" that calls %3$s, and Setup did not add it. Rename or remove it in %1$s, then save this step again.',
        'The webhook of %1$s calls %2$s, which is not a trigger of Tabularr. Check %1$s again and answer Replace to have it call Tabularr instead.',
        '%1$s tried %2$s and %3$s, so Setup sent %1$s no token and wrote no webhook. Set Tabularr Address to an address that %1$s can reach.',
        'Tabularr Address could not be saved.',
        'Settings updated: Tabularr Address changed in Setup.',
    ],
    'src/Web/Setup/SetupWebhookJobs.php' => [
        'for the record of the webhooks Setup writes.',
        'Could not open the record of the webhooks Setup writes,',
        'Could not lock the record of the webhooks Setup writes,',
        'Could not write the record of the webhooks Setup writes,',
        'Recorded the webhooks Setup writes.',
    ],
    'src/Web/Setup/SetupWebhookPortHealthCheck.php' => [
        'Tabularr\'s port is now %d, and the %s that Setup\'s Automation step added to %s may still call port %s, where Tabularr no longer answers.',
        'Update Webhooks asks %s and moves only the webhook Setup added to port %d.',
        'Move the %s Setup added to port %d?',
        'Tabularr asks %s for the webhook named %s that Setup added, and moves it to port %d when it calls port %s.',
    ],
    'src/Web/Setup/SetupWebhookPortMove.php' => [
        'No webhook that Setup added still called port %s, so none was changed.',
        'No webhook that Setup added still called the port Tabularr served before, so none was moved to port %d.',
    ],
];
