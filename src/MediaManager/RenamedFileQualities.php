<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\MediaTypeClassifier;
use App\MediaInfo\ServarrQuality;
use App\MediaManager\Models\MediaManagerReleaseChange;
use App\MediaManager\Models\MediaManagerReleaseTarget;
use App\MediaManager\Models\RenamedFileQuality;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Gives a file Rename from MediaInfo renames the quality its new name carries in the Sonarr or
 * Radarr that holds it, so their own Rename never puts the old quality back in the name.
 *
 * It sets a quality only where the connection allows it through
 * {@see ConnectionChange::FileQualities}, which is off until a person turns it on, and only when
 * the media manager holds another quality for the file. The file is matched to the media manager's
 * record by its path before it is renamed, through {@see MediaManagerReleases}, and the quality is
 * set on that record after it is, through the same release editor Release Info uses.
 */
class RenamedFileQualities
{
    public function __construct(
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly MediaManagerReleases $releases,
        private readonly ConnectionRepository $connections,
        private readonly ConnectionRegistry $registry,
        private readonly MediaTypeClassifier $kinds,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The kind whose media manager's quality names a file's name follows, {@see ServarrQuality}'s
     * key: the kind of the media manager that holds the file, else its library's kind, or null when
     * no media manager that takes a file's quality serves that kind.
     */
    public function kindFor(?int $mediaFileId, string $path): ?MediaKind
    {
        $record = $mediaFileId === null ? null : $this->satellites->findFileByMediaFileId($mediaFileId);
        if ($record !== null && self::takesQualities($record->service)) {
            return ConnectionTypes::find($record->service)?->libraryKind;
        }
        $kind = $this->kinds->getMediaKind($path);

        return self::managerOf($kind) === null ? null : $kind;
    }

    /** The name of the media manager whose quality names a file of `$kind` follows, such as Sonarr. */
    public static function managerName(MediaKind $kind): string
    {
        $type = self::managerOf($kind);

        return $type === null ? $kind->value : ConnectionTypeCatalog::label($type);
    }

    /** The media manager type of `$kind` that takes a file's quality, or null. */
    private static function managerOf(?MediaKind $kind): ?string
    {
        foreach (ConnectionTypes::typesOf(ConnectionRole::MediaManager) as $type) {
            if ($kind !== null && ConnectionTypes::find($type)?->libraryKind === $kind && self::takesQualities($type)) {
                return $type;
            }
        }

        return null;
    }

    private static function takesQualities(string $type): bool
    {
        return in_array(ConnectionChange::FileQualities, ConnectionTypeCatalog::changesOf($type), true);
    }

    /**
     * The quality a file's name keeps while the connection of the Sonarr or Radarr that holds the
     * file does not allow changing file qualities, or null when the file's name may follow
     * MediaInfo: no such media manager holds the file, or its connection allows the change. The
     * quality in the new file name then stays as it is, because the media manager reads the
     * quality from the name when it reads the renamed file again, so a name with another quality
     * would change it although the permission is off. `from` is the quality the media manager
     * holds, `to` is the quality the file name keeps, `$named`, or the held one when the name
     * carries no quality name, and `refusal` is the sentence that says the quality stays in the
     * file name and why. When the media manager holds another quality than the name carries, the
     * name does not keep the held quality, so the sentence names the quality the media manager
     * holds and says it can change to the name's.
     *
     * A file whose only change would be its quality keeps its whole name, so the media manager does
     * not read it again, and `nameKept` says only that: the name keeps its quality, the media
     * manager keeps its own, and where the permission is turned on.
     */
    public function kept(?int $mediaFileId, string $named = ''): ?RenamedFileQuality
    {
        $record = $mediaFileId === null ? null : $this->satellites->findFileByMediaFileId($mediaFileId);
        if ($mediaFileId === null || $record === null || !self::takesQualities($record->service)) {
            return null;
        }
        $identity = $this->connections->resolveById($record->connectionId)->log($this->resultHandler, __METHOD__);
        $connection = $identity->isSuccess() && $identity->getValue() !== null
            ? $this->registry->getConnection($identity->getValue()['config_key'])
            : null;
        if ($connection === null || $connection->allows(ConnectionChange::FileQualities)) {
            return null;
        }
        $held = trim((string) $record->qualityName);
        $service = ConnectionTypeCatalog::label($record->service);
        $quality = $named !== '' ? $named : $held;
        $differs = $held !== '' && $named !== '' && strcasecmp($held, $named) !== 0;
        $why = sprintf(
            '%s in the file name%s, because %s, and %s reads the quality from the file name when it reads the renamed file again.%s %s',
            $quality !== '' ? 'The quality stays ' . $quality : 'The quality stays as it is',
            $differs || $held === '' ? '' : ', as ' . $connection->name . ' holds it',
            ConnectionChange::FileQualities->offIn($connection),
            $connection->name,
            $differs ? sprintf(' %s holds %s, not the %s in the name, so its quality can change to %s when it reads the renamed file.', $connection->name, $held, $named, $named) : '',
            ConnectionChange::FileQualities->turnOnIn($connection),
        );

        $nameKept = sprintf(
            'The file keeps its name%s, and %s keeps %s, because %s. %s',
            $named !== '' ? ', with ' . $named . ' in it' : '',
            $connection->name,
            $held !== '' ? $held : 'its quality',
            ConnectionChange::FileQualities->offIn($connection),
            ConnectionChange::FileQualities->turnOnIn($connection),
        );

        return new RenamedFileQuality($mediaFileId, $service, $held, $quality, $why, null, $connection->name, $nameKept);
    }

    /**
     * What giving the file at `$path`, before it is renamed, the quality `$quality` would do in its
     * media manager, or null when no Sonarr or Radarr holds the file or it holds that quality
     * already. A connection whose permission is off is not asked, and the answer says so.
     */
    public function plan(?int $mediaFileId, string $path, string $quality): ?RenamedFileQuality
    {
        $record = $mediaFileId === null ? null : $this->satellites->findFileByMediaFileId($mediaFileId);
        if ($mediaFileId === null || $record === null || !self::takesQualities($record->service)) {
            return null;
        }
        $service = ConnectionTypeCatalog::label($record->service);
        $held = trim((string) $record->qualityName);
        if (strcasecmp($held, $quality) === 0) {
            return null;
        }
        $identity = $this->connections->resolveById($record->connectionId)->log($this->resultHandler, __METHOD__);
        $connection = $identity->isSuccess() && $identity->getValue() !== null
            ? $this->registry->getConnection($identity->getValue()['config_key'])
            : null;
        if ($connection === null) {
            return new RenamedFileQuality($mediaFileId, $service, $held, $quality, 'The ' . $service . ' connection that holds the file is gone.', null);
        }
        if (!$connection->allows(ConnectionChange::FileQualities)) {
            return new RenamedFileQuality($mediaFileId, $service, $held, $quality, ConnectionChange::FileQualities->isOffIn($connection), null);
        }

        $selection = $this->releases->inspect([$mediaFileId => $path]);
        $target = $selection->targets[$mediaFileId] ?? null;
        if ($target === null) {
            return new RenamedFileQuality($mediaFileId, $service, $held, $quality, $selection->unavailable[$mediaFileId] ?? MediaManagerReleases::NO_MATCH, null);
        }
        $remote = trim((string) $target->facts()->qualityName);
        if (strcasecmp($remote, $quality) === 0) {
            return null;
        }
        $from = $remote !== '' ? $remote : $held;
        // The change is built here as well as when it is set, so a dry run says the quality stays
        // when the media manager has no quality of that name rather than promise a change.
        $prepared = $this->prepared($target, $quality);
        if ($prepared->isFailure()) {
            return new RenamedFileQuality($mediaFileId, $service, $from, $quality, ReaderMessage::of($prepared), null);
        }

        return new RenamedFileQuality($mediaFileId, $service, $from, $quality, null, $selection);
    }

    /**
     * Sets the planned quality on the media manager's record.
     *
     * @return Result<bool>
     */
    public function set(RenamedFileQuality $plan): Result
    {
        $target = $plan->selection?->targets[$plan->mediaFileId] ?? null;
        if (!$plan->settable() || $plan->selection === null || $target === null) {
            return Result::invalidArgumentFailure((string) ($plan->refusal ?? 'The file was not matched to its ' . $plan->service . ' record.'), LogLevel::Warning);
        }
        $prepared = $this->prepared($target, $plan->to);
        if ($prepared->isFailure()) {
            return Result::commandFailure(ReaderMessage::of($prepared))->withCause($prepared);
        }
        $report = $this->releases->update($plan->selection, [$plan->mediaFileId => $prepared->getValue()]);
        if (!in_array($plan->mediaFileId, $report['updated'], true)) {
            return Result::commandFailure($report['failed'][$plan->mediaFileId] ?? 'The quality was not set in ' . $plan->service . '.');
        }

        return Result::successWithBool(true, 'The quality was set to ' . $plan->to . ' in ' . $plan->service . '.');
    }

    /**
     * The change that gives `$target` the quality `$quality`, built by its media manager's editor
     * without asking the media manager anything.
     *
     * @return Result<MediaManagerReleaseChange>
     */
    private function prepared(MediaManagerReleaseTarget $target, string $quality): Result
    {
        return $this->releases->prepare($target, $target->facts()->withChanged(['quality_name' => $quality]), ['quality_name'])
            ->log($this->resultHandler, __METHOD__);
    }
}
