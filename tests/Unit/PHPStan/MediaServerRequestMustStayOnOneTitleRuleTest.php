<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\MediaServerRequestMustStayOnOneTitleRule;

/**
 * Each form of a request that could ask Plex for more than a library scan of one folder or a
 * metadata refresh of one item is refused, and those two stay allowed.
 *
 * @extends RuleTestCase<MediaServerRequestMustStayOnOneTitleRule>
 */
final class MediaServerRequestMustStayOnOneTitleRuleTest extends RuleTestCase
{
    private const string FORCE_STRING = 'A media server request must not carry "force=", because Plex turns force=1 into a metadata refresh of every item in the section.';
    private const string FORCE_KEY = 'A media server request must not carry a "force" key, because Plex turns force=1 into a metadata refresh of every item in the section.';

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
        ]);
    }

    /** A namespace the rule does not read, such as a task option named force, is left alone. */
    public function testANamespaceOutsideTheMediaServersIsNotRead(): void
    {
        $this->prefixes = ['App\\Connections\\Plex\\'];
        $this->analyse([__DIR__ . '/../../PHPStan/data/media-server-request-must-stay-on-one-title.php'], []);
    }
}
