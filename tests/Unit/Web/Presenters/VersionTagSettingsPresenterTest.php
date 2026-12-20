<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagPreview;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\VersionTagSettingsPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/** Pins version-tag previews, warnings, and escaped callout markup. */
final class VersionTagSettingsPresenterTest extends TestCase
{
    public function testPreviewEscapesLabelsAndHighlightsOnlyTheAddedTag(): void
    {
        self::assertSame(
            '<dl class="version-tag-preview"><dt>&lt;Episode&gt;</dt><dd><code>Show &amp; &lt;Title&gt; '
            . '<span class="version-tag-preview-stamp">[ABv1]</span>.mkv</code></dd></dl>',
            $this->presenter()->renderPreviewLines([
                ['label' => '<Episode>', 'before' => 'Show.mkv', 'after' => 'Show & <Title> [ABv1].mkv'],
            ], $this->style()),
        );
    }

    /** @return iterable<string, array{array<string, string>, list<string>, list<string>, string}> */
    public static function warnings(): iterable
    {
        $enabled = ['tasks.version_tag.enabled' => ' YES ', 'tasks.version_tag.prefix' => ' AB ', 'tasks.version_tag.servarr_format_count' => '2'];
        $warning = NameMark::fromStars('Sonarr and Radarr remove ABv1 at their next rename unless matching custom formats exist. Create ABv1 to ABv2 under *Custom Formats*.');
        yield 'missing formats on Sonarr' => [$enabled, [], ['sonarr'], $warning];
        yield 'missing formats on Radarr' => [$enabled, [], ['radarr'], $warning];
        yield 'disabled' => [array_replace($enabled, ['tasks.version_tag.enabled' => '0']), [], ['sonarr'], ''];
        yield 'Lidarr alone' => [$enabled, [], ['lidarr'], ''];
        yield 'no connection' => [$enabled, [], [], ''];
        yield 'case insensitive second tag' => [$enabled, ['abV2'], ['sonarr'], ''];
        yield 'outside requested range' => [$enabled, ['ABv3'], ['sonarr'], $warning];
    }

    /**
     * @param array<string, string> $values
     * @param list<string> $names
     * @param list<string> $types
     */
    #[DataProvider('warnings')]
    public function testWarningsReflectEnabledTagsAndUsableConnections(array $values, array $names, array $types, string $warning): void
    {
        $presenter = $this->presenter($names, $types);
        $data = $presenter->viewData($values);
        $callout = $warning === '' ? '' : '<div class="callout callout--warning callout--sm">'
            . Icon::StatusWarning->html() . '<span>' . OptionName::marked($warning) . '</span></div>';
        self::assertSame([
            'previewHtml' => $presenter->renderPreviewLines((new VersionTagPreview(new VersionTagEditor()))->lines($this->style()), $this->style()),
            'sampleHtml' => $presenter->renderPreviewLines((new VersionTagPreview(new VersionTagEditor()))->lines($this->style(), 1), $this->style()),
            'warning' => $warning,
            'warningHtml' => $callout,
            'hasServarrConnection' => in_array('sonarr', $types, true) || in_array('radarr', $types, true),
        ], $data);
        self::assertSame('<div id="version-tag-warning" class="version-tag-warning" hx-swap-oob="true">'
            . $callout . '</div>', $presenter->warningOobHtml($values));
    }

    public function testFailedFormatLookupStillWarns(): void
    {
        $presenter = $this->presenter([], ['sonarr'], true);
        $expected = '<div class="callout callout--warning callout--sm">' . Icon::StatusWarning->html()
            . '<span>Sonarr and Radarr remove ABv1 at their next rename unless matching custom formats exist. '
            . 'Create ABv1 to ABv1 under <span class="option-name">Custom Formats</span>.</span></div>';
        $values = ['tasks.version_tag.enabled' => 'on', 'tasks.version_tag.prefix' => 'AB', 'tasks.version_tag.servarr_format_count' => '0'];
        self::assertSame(
            [$expected, $expected],
            [$presenter->warningCalloutHtml($values), $presenter->viewData($values)['warningHtml']],
        );
    }

    private function style(): VersionTagStyle
    {
        return new VersionTagStyle(true, 'AB', VersionTagWrap::Brackets, VersionTagPlacement::End, '', '');
    }

    /**
     * @param list<string> $names
     * @param list<string> $types
     */
    private function presenter(array $names = [], array $types = [], bool $failure = false): VersionTagSettingsPresenter
    {
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('listCustomFormatNames')->willReturn($failure ? Result::databaseFailure('Offline') : Result::successWithArray($names));
        $factory = self::createStub(VersionTagStyleFactory::class);
        $factory->method('fromPreviewFields')->willReturn($this->style());
        return new VersionTagSettingsPresenter(
            new VersionTagPreview(new VersionTagEditor()),
            $factory,
            $repository,
            StubConnectionRegistry::withTypes(...$types)->providers(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    public function testTheLastRequestedFormatSuppressesTheWarning(): void
    {
        $values = ['tasks.version_tag.enabled' => '1', 'tasks.version_tag.prefix' => 'AB', 'tasks.version_tag.servarr_format_count' => '2'];
        self::assertSame('', $this->presenter(['ABv2'], ['sonarr'])->warningCalloutHtml($values));
    }
}
