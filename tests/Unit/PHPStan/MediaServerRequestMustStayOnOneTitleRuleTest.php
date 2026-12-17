<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\MediaServerRequestMustStayOnOneTitleRule;

/**
 * Each form of a request that could ask Plex for more than a library scan of one folder or a
 * metadata refresh of one item is refused, and those two stay allowed, as are each form that could
 * ask Sonarr, Radarr, Lidarr, Jellyfin, or Emby for a metadata refresh of a whole library or one that
 * replaces an item's metadata, while a rescan of one title and a refresh of one Jellyfin item that
 * replaces nothing stay allowed.
 *
 * @extends RuleTestCase<MediaServerRequestMustStayOnOneTitleRule>
 */
final class MediaServerRequestMustStayOnOneTitleRuleTest extends RuleTestCase
{
    private const string FORCE_STRING = 'A media server request must not carry "force=", because Plex turns force=1 into a metadata refresh of every item in the section.';
    private const string FORCE_KEY = 'A media server request must not carry a "force" key, because Plex turns force=1 into a metadata refresh of every item in the section.';

    private const string REFRESH_COMMAND = 'A request must not send Sonarr, Radarr, or Lidarr a refresh command, which asks their metadata hosts again; with no title named it refreshes every series, movie, or artist. Tabularr sends a rescan, which reads only the disk.';
    private const string REPLACE_ALL = 'A media server request must not replace an item\'s metadata or images. Tabularr asks Jellyfin or Emby to fill in what is missing, for one item.';

    /** @var list<string> */
    private array $prefixes = ['Tests\\PHPStan\\data\\MediaServerRequests\\'];

    protected function getRule(): Rule
    {
        return new MediaServerRequestMustStayOnOneTitleRule($this->prefixes);
    }

    public function testEveryFormIsRefusedAndOneItemAndALibraryScanAreNot(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/media-server-request-must-stay-on-one-title.php'], [
            [self::FORCE_STRING, 12],
            [self::FORCE_KEY, 18],
            [self::FORCE_KEY, 23],
            ['A media server request must not ask Plex to analyze media, which reads the files again. Tabularr sends a library scan, or a metadata refresh of one item.', 28],
            ['A media server request must not name every Plex section at once. Tabularr sends a library scan of one folder or of one section.', 33],
            [self::FORCE_STRING, 38],
            [self::REFRESH_COMMAND, 44],
            [self::REFRESH_COMMAND, 50],
            [self::REPLACE_ALL, 55],
            [self::REPLACE_ALL, 55],
            ['A media server request must not ask Jellyfin or Emby to refresh every library. Tabularr tells them of the paths that changed.', 60],
            ['A media server request must not start a scheduled task of Jellyfin or Emby, whose library task reads every library. Tabularr tells them of the paths that changed.', 65],
        ]);
    }

    /** A namespace the rule does not read, such as a task option named force, is left alone. */
    public function testANamespaceOutsideTheMediaServersIsNotRead(): void
    {
        $this->prefixes = ['App\\Connections\\Plex\\'];
        $this->analyse([__DIR__ . '/../../PHPStan/data/media-server-request-must-stay-on-one-title.php'], []);
    }
}
