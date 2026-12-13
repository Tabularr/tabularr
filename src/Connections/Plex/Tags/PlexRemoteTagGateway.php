<?php

declare(strict_types=1);

namespace App\Connections\Plex\Tags;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItem;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use Override;

/**
 * Plex label writes and reads.
 *
 * A `RemoteTagIdentity` key here is the label name, which is what
 * `mediaserver_titles.labels_json` stores; `catalogId` is the numeric label key
 * `mediaserver_labels` holds. Plex keeps labels server-wide and cannot rename one, so a
 * label's name and its key never part. The catalog is one request for the whole server.
 * Membership is not read here, because Plex answers it one label and one section per request.
 */
final class PlexRemoteTagGateway implements RemoteTagGateway
{
    public function __construct(
        private readonly PlexApiClient $plexApiClient,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function membershipComesFromLibrarySync(): bool
    {
        return true;
    }

    /** @return Result<RemoteTagIdentity> */
    #[Override]
    public function ensureRemoteTag(RemoteTagConnection $target, string $remoteKey, string $remoteLabel): Result
    {
        // Plex creates a label the moment an item carries it, so there is nothing to
        // create ahead of the write.
        $name = trim($remoteKey) !== '' ? trim($remoteKey) : trim($remoteLabel);
        if ($name === '') {
            return Result::invalidArgumentFailure('This mapping names no remote label.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            new RemoteTagIdentity($name, $name),
            'Plex label resolved.',
            LogLevel::Debug,
        );
    }

    /**
     * @param list<RemoteTagItem> $items
     * @return Result<RemoteTagApplyOutcome>
     */
    #[Override]
    public function apply(
        RemoteTagConnection $target,
        RemoteTagIdentity $tag,
        array $items,
        RemoteTagOperation $operation,
    ): Result {
        $baseUrl = $target->baseUrl;
        $token = $target->credential;
        if ($baseUrl === '' || $token === '') {
            return Result::commandFailure(
                'No usable address or token for ' . LogText::name($target->name) . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Grouped by section and type because both travel in the request, and a batch
        // edit whose type or section does not match its ids answers 200 having done
        // nothing.
        $groups = [];
        $unaddressable = 0;
        foreach ($items as $item) {
            $type = self::sectionType($item->libraryType);
            $section = trim((string) $item->libraryId);
            $ratingKey = trim($item->remoteId);
            if ($type === null || $section === '' || $ratingKey === '') {
                $unaddressable++;
                continue;
            }
            $groups[$section . '|' . $type]['section'] = $section;
            $groups[$section . '|' . $type]['type'] = $type;
            $groups[$section . '|' . $type]['keys'][$ratingKey] = $item->mediaTitleId;
        }

        $accepted = [];
        $errors = [];
        foreach ($groups as $group) {
            /** @var array<string, int> $keys */
            $keys = $group['keys'];
            foreach (array_chunk($keys, SettingsRegistry::TITLE_TAG_PUSH_CHUNK_SIZE, true) as $chunk) {
                $edit = $this->plexApiClient->editSectionLabel(
                    $baseUrl,
                    $token,
                    Cast::toString($group['section']),
                    Cast::toInt($group['type']),
                    array_map('strval', array_keys($chunk)),
                    $tag->key,
                    $operation === RemoteTagOperation::Remove,
                );
                if ($edit->isSuccess()) {
                    foreach ($chunk as $mediaTitleId) {
                        $accepted[] = $mediaTitleId;
                    }
                    continue;
                }
                $errors[] = $edit->getMessage();
            }
        }

        if ($unaddressable > 0) {
            $errors[] = $unaddressable . ' title(s) carry no Plex section, type, or rating key.';
        }
        if ($errors === []) {
            return Result::successWithObject(
                RemoteTagApplyOutcome::allAccepted($accepted),
                sprintf(
                    '%s the label on %s item(s).',
                    $operation === RemoteTagOperation::Add ? 'Added' : 'Removed',
                    CountFormatter::format(count($accepted)),
                ),
                LogLevel::Debug,
            );
        }

        $error = implode(' ', $errors);

        return Result::successWithObject(
            new RemoteTagApplyOutcome($accepted, $error),
            $error,
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The server's label catalog in one request, with no membership.
     *
     * Membership comes from `mediaserver_titles.labels_json`, which the Plex sync writes from
     * each title's full metadata, because Plex answers it one label and one section per
     * request.
     *
     * @return Result<RemoteTagSnapshot>
     */
    #[Override]
    public function readSnapshot(RemoteTagConnection $target): Result
    {
        $baseUrl = $target->baseUrl;
        $token = $target->credential;
        if ($baseUrl === '' || $token === '') {
            return Result::commandFailure(
                'No usable address or token for ' . LogText::name($target->name) . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $labels = $this->plexApiClient->getLabelCatalog($baseUrl, $token);
        if ($labels->isFailure()) {
            return $labels;
        }

        $catalog = [];
        foreach ($labels->getValue() as $label) {
            $catalog[] = new RemoteTagIdentity($label['title'], $label['title'], $label['key']);
        }

        return Result::successWithObject(
            new RemoteTagSnapshot($catalog, [], false),
            sprintf('%s Plex label(s) read from %s.', CountFormatter::format(count($catalog)), LogText::name($target->name)),
            LogLevel::Debug,
        );
    }

    /**
     * The Plex `type` integer a batch edit sends for a title row's `library_type`, or null
     * when the row names no kind.
     *
     * A music title here is an album, so its label goes on the album, type 9, and never on its
     * artist. A batch edit sent with the wrong type answers 200 and changes nothing, so an
     * unrecognized `library_type` is a refusal rather than a guess.
     */
    private static function sectionType(?string $libraryType): ?int
    {
        return match (MediaKind::fromTitleKind(strtolower((string) $libraryType))) {
            MediaKind::Movie  => 1,
            MediaKind::Series => 2,
            MediaKind::Music  => 9,
            null => null,
        };
    }
}
