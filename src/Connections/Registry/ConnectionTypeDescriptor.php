<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Model\MediaKind;

/**
 * What the app knows about one connection type before any connection of it exists.
 *
 * A module declares one per type, and {@see ConnectionTypes} holds them. The descriptor is a
 * value with no service in it, so it is safe to read from static code, views and SQL helpers.
 */
final readonly class ConnectionTypeDescriptor
{
    /**
     * @param string $type The `connections.type` value, lowercase ASCII letters and digits.
     * @param string $label The product's name in its own brand casing.
     * @param int $defaultPort The port the vendor's product listens on out of the box.
     * @param string|null $logo The key of its logo in `web/assets/img/logos`, such as `plex`, or null for the generic mark.
     * @param MediaKind|null $libraryKind The kind of media a media manager's library holds, or null for another role.
     * @param string $scanUnit The plural noun a library scan counts this type's phase in, as in "3 of 18 libraries".
     * @param ConnectionScanWeights $scanWeights This type's share of a library scan's progress bar.
     * @param string|null $tableAlias A media server's SQL alias stem in the media table, or null to use its type. MediaServerColumnGroupsTest checks that its aliases collide with no other join.
     * @param ApiKeyUse $apiKeyUse Whether the service needs an API key, takes an optional one, or has none. Required by default.
     * @param string|null $headerTag The media table's short header tag, or null to use the label.
     * @param string|null $metadataDescription A media server's or metadata provider's line under its metadata priority row, or null for the fields every media server fills.
     * @param string $remoteIdLabel The detail panel's label for a media server's item handle, defaulting to Item ID.
     * @param list<string> $internalGuidSchemes The GUID schemes a media server uses for internal handles with no value to a reader.
     * @param string $tagNoun The singular noun the connection's app uses for a tag.
     * @param bool $incrementalWalk Whether a media server's walk resumes from an incremental baseline. Its Get Latest action then re-reads every item, and the browser confirms it first.
     * @param string|null $updateDescription The description of a media server's or metadata provider's Get Latest task, or null for the sentence every media server shares.
     * @param list<MediaServerSyncOption> $syncOptions The options of a media server's Sync task beyond its time limit, in the order the task lists them.
     * @param ConnectionScopeCosts $scopeCosts A media server's measured costs of fetching one item by id and of walking one file.
     * @param string|null $updateTaskKey The task key of a media server's or metadata provider's Get Latest task, minted once like any task key.
     * @param string|null $syncTaskKey The task key of a media server's Sync task, minted once like any task key.
     * @param string|null $updateTaskIcon The Font Awesome glyph of the Get Latest task, which no other task shares, as docs/STYLE_GUIDELINES.md "Task icons" asks.
     * @param string|null $syncTaskIcon The Font Awesome glyph of a media server's Sync task, which no other task shares either.
     * @param bool $autoTagRulesOnWrite Whether the tag editor applies auto tagging rules before returning.
     * @param list<ServiceVersionRefresh> $versionRefreshes The refreshes a connection owes once its service reaches a version.
     * @param string|null $fixedBaseUrl The API base URL of a service on the internet, which takes the place of the address, port and path mapping, or null for a service on the user's network.
     * @param string|null $attributionLogo The key of the logo in `web/assets/img/logos` that a metadata provider's terms require in its credit, or null for its name in text.
     * @param array<string, string> $titlePages A metadata provider's page for a title, keyed by title kind (`movie`, `series`), with `{id}` for the provider's id.
     * @param array<string, array<string, string>> $editPages A metadata provider's pages for editing a title, keyed as `$titlePages` and then by the kind of data each holds, named `main`, `names`, `facts`, `episode_groups`, `ids`, `ratings`, or `seasons`, with `{id}` or `{slug}`. The `main` page is the edit page itself, which opens for a kind of data that has no page of its own.
     * @param string|null $attributionUrl The page a metadata provider's terms require a direct link to wherever its data shows, or null.
     * @param string|null $attributionName The name a metadata provider's terms ask its credit to give, when it differs from the label every other text uses, or null for the label.
     * @param bool $writesCast Whether a media server's sync writes a title's cast into `media_title_people`.
     * @param bool $takesBasePath Whether the service can sit under a URL path, which the dialog's Base URL Path field sets.
     * @param ApiKeyLocation|null $apiKeyLocation Where the service shows its API key, which the dialog names and links to, or null.
     * @param list<ConnectionChange> $changes What the app can change in the service where its connection permits it.
     * @param bool $textNeedsOwnKey Whether a metadata provider's text is handed to another program only when the connection's own key fetched it.
     * @param list<string> $nfoGuidPrefixes What the GUID of a media server's item begins with whose values may come from an NFO file, or none where its GUIDs say nothing of it. Literals without a quote.
     * @param list<string> $fieldsNotGiven The canonical title fields a metadata source never gives, which their orders leave out.
     * @param array<string, list<string>> $providerFieldsNotGiven The fields of a metadata provider's builder groups, by grain such as `title`, that its provider never answers, which its groups leave out.
     * @param bool $collectionsAreLists Whether a media server's collections are often lists a person or a tool made.
     * @param bool $keepsEditsByNumber Whether a media server keeps a person's posters and locks with the episode number, so a renumbered episode loses them.
     * @param bool $readsAlbumNfo Whether a media server reads an album's `album.nfo` in a library that reads NFO files.
     * @param list<string>|null $changedFileCategories The file categories, as `FileTypeService` names them, whose new or changed files make a title a scan asks the service about again, or null for every category.
     * @param string|null $shortName The name a scan lane of this type goes by in the scan's task window and the memory panel, or null to use the label.
     * @param list<string> $detailFieldsNotGiven The columns of a metadata provider's Details group the provider never fills, which its group leaves out, named as `MetadataProviderDetailFields` names them.
     * @param array<string, string> $titleQuestionAnswers Where the app answers each {@see TitleQuestion}, keyed by the question's value, as whole sentences that name the app, or none for an app that looks no titles up. A type that answers one answers all of them.
     * @param bool $keepsDetails Whether a metadata provider's connection offers {@see DetailsKept::SETTING}, which decides whether it keeps the rows of its Details group.
     * @param array<string, list<string>> $ownGroupFields The fields a media server's builder groups add after the fields every server's groups share, by grain such as `title`, such as the Not Sent by Tabularr columns of the server Tabularr's metadata provider serves.
     * @param list<MediaKind> $followsKinds The library kinds of the media managers a subtitle manager follows, one connection of each, such as Sonarr's series and Radarr's movies for Bazarr. The dialog offers a choice of media manager connection for each, and none for every other role.
     * @param bool $stillsHandedOn Whether a metadata provider's episode stills may be handed to another program at their public address, as the Tabularr Metadata Provider hands TMDB's to Plex.
     * @param array<string, string> $searchPages A metadata provider's search page, keyed as `$titlePages`, with `{query}` for the name searched for.
     * @param array<string, string> $addPages A metadata provider's page for adding a title, keyed as `$titlePages`, which may pass through its sign-in page first.
     * @param string|null $seasonsPage A metadata provider's page where a person changes how a series is split in seasons, with `{id}` for the provider's id, or null.
     * @param string|null $detailsSource Where a media manager's own details come from, as the key a title's stored metadata sources name it by, such as `thetvdb` for Sonarr, which the detail band's Metadata line names beside the manager, or null for every other type.
     * @param string|null $slugSeasonsPage A metadata provider's series page opened on its seasons, with `{slug}` for the word the provider names the series by in its addresses, which a series whose slug is kept opens in place of `$seasonsPage`, or null when the provider has none.
     * @param array<string, list<string>> $folderIdTags The ID tags a media server matches a title folder by, keyed by the `MediaKind` value of the library, each as the text before its number in lowercase, such as `{tmdb-` or `[tmdbid=`, or none for another role. A server can read a tag in a movie's folder that it passes over in a series' folder, as Emby does with a TMDB ID. `FolderIdParser::tagPrefixes()` reads a name's tags the same way.
     * @param string $plainCleanTitlesSince The version from which a media manager writes the clean titles in its file names with plain letters, such as `Cafe` for `Café`, or empty when every version does.
     * @param array<string, array<string, list<string>>> $earlierFolderIdTags The ID tags an older version of the media server matches a title folder by, shaped as `$folderIdTags` and keyed by the version that replaced them, the oldest first, such as `12.0` for what Jellyfin read before 12.0, or none when every version reads the same.
     * @param bool $setsFolderTimes Whether a media server's connection offers {@see ConnectionFolderTimes::LABEL}, so Tabularr sets the modified time of a folder it moved or renamed, because the server reads the subtitle files of a folder again only when that time is newer than the one it stored.
     * @param array<string, list<string>> $takesIds The schemes of the other sites' IDs a metadata provider's record holds, keyed as `$titlePages`, such as `imdb`, which are the IDs its edit page has a field for. Metadata Matches compares no other ID with a record of that kind.
     * @param string $rematchControl The name of a media server's own control that matches a series or a movie to its record again, which Metadata Matches names where no episode order has the file at its own episode number. Defaults to Identify, as Jellyfin and Emby name it.
     * @param string $credentialName What the service calls the credential Tabularr sends it, which a sentence about a refused credential names, such as token for Plex. Defaults to API key.
     */
    public function __construct(
        public string $type,
        public ConnectionRole $role,
        public string $label,
        public int $defaultPort,
        public ?string $logo,
        public ?ScanRequests $scanRequestsDefault,
        public ?MediaKind $libraryKind = null,
        public string $scanUnit = 'titles',
        public ConnectionScanWeights $scanWeights = new ConnectionScanWeights(),
        public ?string $tableAlias = null,
        public ApiKeyUse $apiKeyUse = ApiKeyUse::Required,
        public ?string $headerTag = null,
        public ?string $metadataDescription = null,
        public string $remoteIdLabel = 'Item ID',
        public array $internalGuidSchemes = [],
        public string $tagNoun = 'tag',
        public bool $incrementalWalk = false,
        public ?string $updateDescription = null,
        public array $syncOptions = [],
        public ConnectionScopeCosts $scopeCosts = new ConnectionScopeCosts(),
        public ?string $updateTaskKey = null,
        public ?string $syncTaskKey = null,
        public ?string $updateTaskIcon = null,
        public ?string $syncTaskIcon = null,
        public bool $autoTagRulesOnWrite = true,
        public array $versionRefreshes = [],
        public ?string $fixedBaseUrl = null,
        public ?string $attributionLogo = null,
        public array $titlePages = [],
        public ?string $attributionUrl = null,
        public ?string $attributionName = null,
        public bool $writesCast = false,
        public array $editPages = [],
        public bool $takesBasePath = true,
        public ?ApiKeyLocation $apiKeyLocation = null,
        public array $changes = [],
        public bool $textNeedsOwnKey = false,
        public bool $keepsEditsByNumber = false,
        public array $nfoGuidPrefixes = [],
        public array $fieldsNotGiven = [],
        public array $providerFieldsNotGiven = [],
        public bool $collectionsAreLists = false,
        public bool $readsAlbumNfo = false,
        public ?array $changedFileCategories = null,
        public ?string $shortName = null,
        public array $titleQuestionAnswers = [],
        public array $detailFieldsNotGiven = [],
        public bool $keepsDetails = false,
        public bool $stillsHandedOn = false,
        public array $searchPages = [],
        public array $addPages = [],
        public ?string $seasonsPage = null,
        public ?string $slugSeasonsPage = null,
        public array $followsKinds = [],
        public array $ownGroupFields = [],
        public ?string $detailsSource = null,
        public array $folderIdTags = [],
        public array $earlierFolderIdTags = [],
        public string $plainCleanTitlesSince = '',
        public array $takesIds = [],
        public bool $setsFolderTimes = false,
        public string $rematchControl = 'Identify',
        public string $credentialName = 'API key',
    ) {}

    /**
     * The ID tags this media server matches a title folder of `$kind` by at `$version`, or none when
     * it matches no folder of that kind by an ID. An empty version is one nobody has seen yet and
     * counts as the newest.
     *
     * @return list<string>
     */
    public function folderIdTagsFor(MediaKind $kind, string $version = ''): array
    {
        foreach ($version === '' ? [] : $this->earlierFolderIdTags as $replacedIn => $tags) {
            if (version_compare($version, $replacedIn, '<')) {
                return $tags[$kind->value] ?? [];
            }
        }

        return $this->folderIdTags[$kind->value] ?? [];
    }

    /** The name a scan lane of this type goes by: its short name, or its label when it has none. */
    public function laneName(): string
    {
        return $this->shortName ?? $this->label;
    }

    /** Connections with a scan request default expose the choice in their dialog. */
    public function supportsScanRequests(): bool
    {
        return $this->scanRequestsDefault !== null;
    }
}
