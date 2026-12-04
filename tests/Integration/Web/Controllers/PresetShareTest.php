<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Utils\Cast;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Web\Controllers\PresetFlowController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use Tests\Support\Presets\SamplePresets;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Share… runs the website's checks on an exported preset in the app, and gives the form's choices. It asks
 * nothing of the website: the person's browser carries the preset there after a `#`.
 */
final class PresetShareTest extends ControllerDatabaseTest
{
    public function testAPresetThisVersionReadsWholePassesAndSaysWhatItHolds(): void
    {
        $response = $this->checked('filter', SamplePresets::filter('Only Remuxes', ['remux']));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertTrue($this->responseValue($response, 'data.passes'));
        self::assertSame('Passes the website’s checks: 1 rule, on fields this version has.', $this->responseValue($response, 'data.said'));
        self::assertContains('Video', (array) $this->responseValue($response, 'data.categories'));
        self::assertSame(['CC0-1.0', ''], [$this->responseValue($response, 'data.license'), $this->responseValue($response, 'data.description')]);
    }

    public function testTheFormStartsWithTheWordsAndLicenseThePresetCameWith(): void
    {
        $file = (array) json_decode(SamplePresets::style(), true);
        $file += ['description' => 'Quiet ratings.', 'category' => 'Metadata', 'source' => ['id' => 'a1b2c3d4', 'author' => 'marlowe-example', 'license' => 'CC BY 4.0', 'number' => 2, 'changed' => true]];
        $response = $this->checked('style', (string) json_encode($file));

        self::assertSame(['CC-BY-4.0', 'Quiet ratings.', 'Metadata'], [$this->responseValue($response, 'data.license'), $this->responseValue($response, 'data.description'), $this->responseValue($response, 'data.category')]);
    }

    /** A preset of the person's own has no source, so the form starts with the description they gave it. */
    public function testTheFormStartsWithTheDescriptionOfAPresetOfTheirOwn(): void
    {
        $file = (array) json_decode(SamplePresets::style(), true);
        $file += ['description' => 'Marks the quiet ratings.'];

        self::assertSame('Marks the quiet ratings.', $this->responseValue($this->checked('style', (string) json_encode($file)), 'data.description'));
    }

    /** The website's form has a box for the search words, which Export kept beside the description. */
    public function testTheFormStartsWithTheSearchWordsThePresetCameWith(): void
    {
        $file = (array) json_decode(SamplePresets::style(), true);
        $file += ['words' => 'quiet, ratings', 'source' => ['id' => 'a1b2c3d4', 'author' => 'marlowe-example', 'license' => 'CC0 1.0', 'number' => 1]];

        self::assertSame('quiet, ratings', $this->responseValue($this->checked('style', (string) json_encode($file)), 'data.words'));
        self::assertSame('', $this->responseValue($this->checked('style', SamplePresets::style()), 'data.words'));
    }

    public function testAPresetThatWouldLoseAPartIsNotShared(): void
    {
        $response = $this->checked('column', SamplePresets::file('column', 'Wide', [['key' => 'file.filename', 'enabled' => true], ['key' => 'title.from_later', 'enabled' => true]]));

        self::assertFalse($this->responseValue($response, 'data.passes'));
        self::assertStringContainsString('title.from_later', Cast::toString($this->responseValue($response, 'data.said')));
    }

    /** A tag set is shared from Export Tag Set, with the website's tag set categories. */
    public function testATagSetPassesTheWebsitesChecksForItsKind(): void
    {
        $starter = $this->service(IncludedTagSets::class)->find('starter-rules')->getValue();
        self::assertNotNull($starter);
        $response = $this->checked('tag_set', TagSetFile::json($starter['set']));

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertTrue($this->responseValue($response, 'data.passes'));
        self::assertMatchesRegularExpression('/^Passes the website’s checks: \d+ tags and \d+ rules, which arrive turned off wherever it is imported\.$/', Cast::toString($this->responseValue($response, 'data.said')));
        self::assertContains('Packs', (array) $this->responseValue($response, 'data.categories'));
        self::assertSame(422, $this->checked('tag_set', SamplePresets::filter())->getStatusCode());
    }

    public function testAFileThisVersionCannotReadIsRefused(): void
    {
        foreach (['not json', SamplePresets::style()] as $file) {
            $response = $this->checked('filter', $file);
            self::assertSame(422, $response->getStatusCode(), $file);
        }
    }

    private function checked(string $type, string $file): Response
    {
        return $this->service(PresetFlowController::class)->checkSharedPreset(new Request('POST', '/ui/media/presets/share', [], [], ['type' => $type, 'file' => $file], ['Accept' => 'application/json']));
    }
}
