# Lidarr webhook fixtures

These synthetic payloads reproduce the path-bearing fields from Lidarr tag `v3.1.5.5066`.
Names, ids and paths are invented. The fixtures are projections of the source contract,
not recordings of a personal library.

The source files live under
[`src/NzbDrone.Core/Notifications/Webhook/`](https://github.com/Lidarr/Lidarr/tree/v3.1.5.5066/src/NzbDrone.Core/Notifications/Webhook).

| Source file | Contract |
|---|---|
| `Webhook.cs` | Sends the release-import and rename payloads. |
| `WebhookBase.cs` | Download carries `trackFiles` and `isUpgrade`. Rename carries `renamedTrackFiles`. |
| `WebhookImportPayload.cs` | Declares `TrackFiles`, `DeletedFiles` and `IsUpgrade`. |
| `WebhookRenamePayload.cs` | Declares `RenamedTrackFiles`. |
| `WebhookTrackFile.cs` | Copies `TrackFile.Path` into `Path`. |
| `WebhookRenamedTrackFile.cs` | Inherits the current path and adds `PreviousPath`. |
| `WebhookProxy.cs` | Serializes the payload with `ToJson()`. |

`src/NzbDrone.Common/Serializer/Newtonsoft.Json/Json.cs` uses camel-case property and enum names.
`src/NzbDrone.Core/Organizer/FileNameBuilder.cs` combines the artist's absolute library path
with the track filename. `src/NzbDrone.Core/MediaFiles/TrackFileMovingService.cs` stores that
full destination path on `TrackFile.Path` after moving or copying the file.

| Fixture | Event | Accepted paths |
|---|---|---|
| `import.json` | Download, `isUpgrade: false` | `trackFiles[].path` |
| `upgrade.json` | Download, `isUpgrade: true` | `trackFiles[].path`, excluding `deletedFiles` |
| `rename.json` | Rename | `renamedTrackFiles[].path`, excluding `previousPath` |

The same source builds ImportFailure with track files. The reader ignores that event because
it cannot hand over a completed import. It reads only Download and Rename for Lidarr.

`frontend/src/Settings/Notifications/Notifications/NotificationEventItems.js` and
`src/NzbDrone.Core/Localization/Core/en.json` name the setup events On Release Import,
On Upgrade and On Rename.
