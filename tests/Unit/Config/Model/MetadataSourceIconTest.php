<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\MetadataSource;
use App\Config\ServiceIconCatalog;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Web\Presenters\Logo;
use PHPUnit\Framework\TestCase;

/**
 * The logo of a metadata source is named in two languages: PHP renders it in the
 * Settings > Connections priority list ({@see MetadataSource::logo()}), and JavaScript
 * renders it in the shared combobox menus (the generated service icon catalog). A logo is
 * exactly the kind of detail that drifts.
 *
 * Neither side fails loudly on its own. A key with no files draws an empty span, which is an
 * invisible gap in a 28px slot; a JS
 * entry that PHP has no counterpart for simply means one surface shows a logo and the other
 * a placeholder. So MetadataSource is the authority and both the filesystem and the JS map are
 * checked against it.
 *
 * A media server whose type names no logo is the one source with none, because a new type's
 * logo is optional. Its row shows the letter tile.
 */
final class MetadataSourceIconTest extends TestCase
{
    private const string JS_ICON_MAP = 'web/assets/js/app/service-icon-catalog.js';

    /**
     * Every case resolves to a logo with its files, or to none because its media server type
     * names no logo, which the priority list draws as the letter tile.
     */
    public function testEverySourceHasALogoOrIsAMediaServerWithoutOne(): void
    {
        foreach (MetadataSource::cases() as $source) {
            $logo = $source->logo();
            if ($logo === '') {
                self::assertTrue(
                    $source->value === MetadataSource::NFO || $this->isMediaServerWithoutLogo($source),
                    $source->value . ' names no logo and is not a media server whose type declares none.',
                );
                continue;
            }
            self::assertTrue(
                Logo::exists($logo),
                sprintf('%s->logo() is %s, which is no logo. The priority list would draw an empty slot.', $source->value, $logo),
            );
        }
    }

    /** PHP and JS must name the same logo for the same source. */
    public function testPhpAndJavaScriptAgreeOnEverySourcesLogo(): void
    {
        $jsIcons = $this->javaScriptIconMap();

        foreach (MetadataSource::cases() as $source) {
            if ($source->logo() === '') {
                self::assertArrayNotHasKey($source->value, $jsIcons, $source->value . ' has a JavaScript icon and none in PHP.');
                continue;
            }
            self::assertArrayHasKey(
                $source->value,
                $jsIcons,
                sprintf('%s has no entry in %s.', $source->value, self::JS_ICON_MAP),
            );
            self::assertSame(
                $source->logo(),
                $jsIcons[$source->value],
                sprintf('%s renders one logo in PHP and a different one in JavaScript.', $source->value),
            );
        }
    }

    public function testGeneratedJavaScriptMatchesCatalog(): void
    {
        require_once $this->repositoryRoot() . '/tools/generate-service-icon-catalog-js.php';
        self::assertSame(
            service_icon_catalog_js_source(),
            file_get_contents($this->repositoryRoot() . '/' . self::JS_ICON_MAP),
        );

        foreach (ServiceIconCatalog::all() as $key => $icon) {
            self::assertSame($icon['logo'], ServiceIconCatalog::logo($key));
        }
    }

    /**
     * Reads `logo:` out of the JS map rather than importing it. This suite has no JS runtime,
     * and the point is to catch an edit to that file, which a parse of its literal does.
     *
     * @return array<string, string> service key. Logo key
     */
    private function javaScriptIconMap(): array
    {
        $path = $this->repositoryRoot() . '/' . self::JS_ICON_MAP;
        $source = file_get_contents($path);
        self::assertIsString($source, self::JS_ICON_MAP . ' is unreadable.');

        preg_match_all(
            '/(\w+):\s*Object\.freeze\(\{\s*logo:\s*"([^"]+)"/',
            $source,
            $matches,
            PREG_SET_ORDER,
        );
        self::assertNotSame([], $matches, 'No icon entries parsed out of ' . self::JS_ICON_MAP . '.');

        $icons = [];
        foreach ($matches as $match) {
            $icons[$match[1]] = $match[2];
        }

        return $icons;
    }

    private function isMediaServerWithoutLogo(MetadataSource $source): bool
    {
        $descriptor = ConnectionTypes::find($source->value);

        return $descriptor !== null && $descriptor->role === ConnectionRole::MediaServer && $descriptor->logo === null;
    }

    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
