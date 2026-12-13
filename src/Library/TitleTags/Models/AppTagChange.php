<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\InvalidUtf8;

/**
 * What the Edit Title Tags modal asks of one app connection on one title.
 *
 * `add` and `remove` hold `RemoteTagIdentity::$key` values from the app's catalog: a numeric
 * tag id for Sonarr, Radarr, and Lidarr, and a label or tag name for Plex, Jellyfin, and Emby.
 * `create` holds names the person typed that are no tag here, which Save creates in the app
 * before adding them, and makes a tag here of, linked to the new app tag. `send` holds the ids of
 * tags here the person picked in the app's section, which Save adds to the title in the app,
 * linking the tag to the app first when no link does.
 */
final readonly class AppTagChange
{
    /**
     * @param list<string> $add
     * @param list<string> $remove
     * @param list<string> $create
     * @param list<int> $send
     */
    public function __construct(
        public int $connectionId,
        public array $add = [],
        public array $remove = [],
        public array $create = [],
        public array $send = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->add === [] && $this->remove === [] && $this->create === [] && $this->send === [];
    }

    /**
     * Reads the Save form's `app_tag_changes` list, one object per connection, and drops the
     * entries that change nothing.
     *
     * A connection named twice, or a tag both added and removed, is refused, because either
     * leaves the person's choice ambiguous.
     *
     * @return Result<list<self>>
     */
    public static function listFromPayload(mixed $payload): Result
    {
        if (!is_array($payload) || !array_is_list($payload)) {
            return Result::invalidArgumentFailure('Connection tag changes must be a list.');
        }

        $changes = [];
        $seen = [];
        foreach ($payload as $entry) {
            if (!is_array($entry)) {
                return Result::invalidArgumentFailure('Each connection tag change must be an object.');
            }
            $connectionId = Cast::toInt($entry['connection_id'] ?? 0);
            if ($connectionId < 1) {
                return Result::invalidArgumentFailure('Each connection tag change names a connection.');
            }
            if (isset($seen[$connectionId])) {
                return Result::invalidArgumentFailure('Each connection appears once in the connection tag changes.');
            }
            $seen[$connectionId] = true;

            $change = new self(
                $connectionId,
                self::names($entry['add'] ?? []),
                self::names($entry['remove'] ?? []),
                self::names($entry['create'] ?? []),
                Cast::toUniquePositiveIntListFromScalarOrArray($entry['send'] ?? []),
            );
            if (array_intersect($change->add, $change->remove) !== []) {
                return Result::invalidArgumentFailure('A tag cannot be added and removed in one save.');
            }
            foreach ($change->create as $name) {
                if (InvalidUtf8::isIn($name)) {
                    return Result::invalidArgumentFailure('A new tag name must be valid UTF-8 text.');
                }
                if (mb_strlen($name) > SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH) {
                    return Result::invalidArgumentFailure(sprintf(
                        'A new tag name must be %d characters or fewer.',
                        SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH,
                    ));
                }
                if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
                    return Result::invalidArgumentFailure('A new tag name cannot contain control characters.');
                }
            }
            if (!$change->isEmpty()) {
                $changes[] = $change;
            }
        }

        return Result::successWithArray($changes);
    }

    /** @return list<string> */
    private static function names(mixed $values): array
    {
        return Cast::toStringList($values, trim: true, dropEmpty: true, unique: true, wrapNonArray: true);
    }
}
