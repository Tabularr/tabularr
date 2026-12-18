<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\Loading\ConfigDocumentLoader;
use PHPUnit\Framework\TestCase;

/**
 * Pins the "nothing is prefilled" half of a fresh install.
 *
 * `src/Config/.config.json.template` is copied near-verbatim into a new
 * `config.json` ({@see ConfigDocumentLoader::bootstrapFromTemplate()}), so anything
 * it lists is something a brand-new installation already owns. Shipping five
 * disabled placeholder connections (`sonarr_main`, `radarr_main`, `tdarr_main`,
 * `lidarr_main`, `plex_music`, four of them carrying `api_key: "replace-me"`): a
 * first-run user opened Settings to Connections to five cards for services they had
 * never mentioned, and the page's own "No connections configured yet." empty state
 * was unreachable. They also reached the `connections` table on the first settings
 * save. Nothing ever depended on them. No default-connection-id constant exists,
 * and the add-connection flow derives its id from the name the user types.
 *
 * Connections and libraries are the user's to declare. The registry, normalizer,
 * repository and settings page all treat an empty map as a first-class state, so
 * the template says nothing rather than guessing.
 *
 * @see \Tests\Unit\Config\SettingDefaultsStoreTest for the `global_config` half.
 * The keys a fresh install *must* carry.
 */
final class ConfigTemplateFreshInstallTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $document;

    protected function setUp(): void
    {
        $result = (new ConfigDocumentLoader())->load(__DIR__ . '/../../../src/Config/.config.json.template');
        self::assertTrue($result->isSuccess(), 'config template must load: ' . $result->getMessage());

        $this->document = $result->getValue();
    }

    public function testTheTemplateStartsWithoutAByteOrderMark(): void
    {
        $raw = file_get_contents(__DIR__ . '/../../../src/Config/.config.json.template');
        self::assertIsString($raw);
        self::assertStringStartsNotWith("\xEF\xBB\xBF", $raw);
    }

    /**
     * A fresh install starts with no library and no connection, and the template names neither,
     * because the database is their one store and config.json keeps the machine's wiring alone.
     */
    public function testTheTemplateHoldsNoLibrariesOrConnections(): void
    {
        self::assertArrayNotHasKey('connections', $this->document);
        self::assertArrayNotHasKey('libraries', $this->document);
    }

    public function testTheTemplateShipsNoPlaceholderCredential(): void
    {
        $encoded = json_encode($this->document);
        self::assertIsString($encoded);
        // The prompt string the removed placeholders carried. `hasUsableApiKey()`
        // still recognizes it for configs seeded from an older template and for
        // imported settings bundles. But nothing new may ship it.
        self::assertStringNotContainsString('replace-me', $encoded);
    }
}
