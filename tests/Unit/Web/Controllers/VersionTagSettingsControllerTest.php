<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Services\FilenameLayoutPuller;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\VersionTagCustomFormatPusher;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\MediaManagerVersionTagFormatPushers;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagPreview;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\Web\Config\Icon;
use App\Web\Controllers\VersionTagSettingsController;
use App\Web\Http\Request;
use App\Web\Presenters\VersionTagSettingsPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\StubConnectionRegistry;

/** Pins unsaved previews, layout replies, and custom-format feedback. */
final class VersionTagSettingsControllerTest extends TestCase
{
    public function testPreviewPassesUnsavedFieldsToTheStyleFactory(): void
    {
        $fields = [
            'tasks.version_tag.prefix' => 'AB', 'tasks.version_tag.wrap' => 'parens',
            'tasks.version_tag.placement' => 'end', 'library.sonarr_episode_filename_layout' => '{Series}',
            'library.radarr_movie_filename_layout' => '{Movie}',
        ];
        $style = new VersionTagStyle(true, 'AB', VersionTagWrap::Parens, VersionTagPlacement::End, '{Series}', '{Movie}');
        $factory = $this->createMock(VersionTagStyleFactory::class);
        $factory->expects(self::once())->method('fromPreviewFields')->with($fields)->willReturn($style);
        $presenter = $this->createMock(VersionTagSettingsPresenter::class);
        $preview = new VersionTagPreview(new VersionTagEditor());
        $presenter->expects(self::once())->method('renderPreviewLines')->with($preview->lines($style), $style)->willReturn('<dl>Preview</dl>');
        $response = $this->controller(factory: $factory, presenter: $presenter)->preview(new Request('POST', '/preview', body: $fields));
        self::assertSame([200, '<dl>Preview</dl>'], [$response->getStatusCode(), $response->getBody()]);
    }

    /**
     * The short sample under Placement asks with `samples=short` and gets the first sample
     * alone, read from the same unsaved fields as the full preview.
     */
    public function testShortSampleAnswersTheFirstSampleAlone(): void
    {
        $fields = [
            'tasks.version_tag.prefix' => 'AB', 'tasks.version_tag.wrap' => 'parens',
            'tasks.version_tag.placement' => 'end', 'library.sonarr_episode_filename_layout' => '{Series}',
            'library.radarr_movie_filename_layout' => '{Movie}',
        ];
        $style = new VersionTagStyle(true, 'AB', VersionTagWrap::Parens, VersionTagPlacement::End, '{Series}', '{Movie}');
        $factory = $this->createMock(VersionTagStyleFactory::class);
        $factory->expects(self::once())->method('fromPreviewFields')->with($fields)->willReturn($style);
        $presenter = $this->createMock(VersionTagSettingsPresenter::class);
        $preview = new VersionTagPreview(new VersionTagEditor());
        $first = $preview->lines($style, VersionTagPreview::SHORT_COUNT);
        self::assertCount(1, $first);
        self::assertSame('Sonarr episode', $first[0]['label']);
        $presenter->expects(self::once())->method('renderPreviewLines')->with($first, $style)->willReturn('<dl>Sample</dl>');
        $response = $this->controller(factory: $factory, presenter: $presenter)
            ->preview(new Request('POST', '/preview', body: $fields + ['samples' => 'short']));
        self::assertSame([200, '<dl>Sample</dl>'], [$response->getStatusCode(), $response->getBody()]);
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function layouts(): iterable
    {
        yield 'success' => [true, '', 'success'];
        yield 'warning' => [true, 'Layouts differ.', 'warning'];
        yield 'failure' => [false, 'Connection refused.', 'danger'];
    }

    #[DataProvider('layouts')]
    public function testLayoutPullReturnsFeedbackWithoutSaving(bool $ok, string $warning, string $tone): void
    {
        $puller = $this->createMock(FilenameLayoutPuller::class);
        $puller->expects(self::once())->method('fetch')->with('sonarr')->willReturn($ok
            ? Result::successWithArray(['layout' => '{Series}', 'connectionName' => 'TV', 'warning' => $warning, 'formats' => ['standardEpisodeFormat' => '{Series}']])
            : Result::commandFailure($warning));
        $puller->expects(self::never())->method('pullIfAutomatic');
        $message = $ok ? 'Pulled from TV.' . ($warning === '' ? '' : ' ' . $warning) : $warning;
        $icon = match ($tone) {
            'success' => Icon::StatusSuccess,
            'warning' => Icon::StatusWarning,
            default => Icon::StatusError,
        };
        $expected = [
            'ok' => $ok,
            'message' => $message,
            'calloutHtml' => '<div class="callout callout--' . $tone . ' callout--sm">'
                . $icon->html() . '<span>' . $message . '</span></div>',
        ];
        if ($ok) {
            $expected += ['layout' => '{Series}', 'connectionName' => 'TV', 'warning' => $warning, 'formats' => ['standardEpisodeFormat' => '{Series}']];
        }
        $response = $this->controller(puller: $puller)->pullLayout(new Request('POST', '/pull', body: ['type' => 'SONARR']));
        self::assertSame([200, $expected], [$response->getStatusCode(), json_decode($response->getBody(), true)]);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function pushes(): iterable
    {
        $success = '<div class="callout callout--success callout--sm">' . Icon::StatusSuccess->html() . '<span>';
        $warning = '<div class="callout callout--warning callout--sm">' . Icon::StatusWarning->html() . '<span>';
        $danger = '<div class="callout callout--danger callout--sm">' . Icon::StatusError->html() . '<span>';
        $end = '</span></div>';
        yield 'created' => ['created', 'AB', '2', $success . 'Sonarr: created ABv1–ABv2.' . $end];
        yield 'already present' => ['present', 'AB', '2', $warning . 'Sonarr: already present ABv1–ABv2.' . $end];
        yield 'repair' => ['repair', 'AB', '2', $success . 'Sonarr: turned on Include Custom Format when Renaming for ABv1–ABv2.' . $end];
        yield 'failed' => ['failed', 'AB', '2', $danger . 'Offline' . $end];
        yield 'defaults' => ['created', '', '', $success . 'Sonarr: created CDv1.' . $end];
        yield 'no connections' => ['none', 'AB', '2', $danger . 'No usable Sonarr or Radarr connection.' . $end];
        yield 'two connections' => ['multiple', 'AB', '2', $success . 'Sonarr: created ABv1–ABv2. Radarr: created ABv1–ABv2.' . $end];
    }

    #[DataProvider('pushes')]
    public function testCustomFormatFeedbackReflectsThePush(string $mode, string $prefix, string $count, string $expected): void
    {
        $response = $this->controller(mode: $mode)->pushCustomFormats(new Request('POST', '/push', body: [
            'tasks.version_tag.prefix' => $prefix, 'tasks.version_tag.servarr_format_count' => $count,
        ]));
        self::assertSame([200, $expected], [$response->getStatusCode(), $response->getBody()]);
    }

    /** Builds version-tag handlers over deterministic clients. */
    private function controller(
        ?VersionTagStyleFactory $factory = null,
        ?VersionTagSettingsPresenter $presenter = null,
        ?FilenameLayoutPuller $puller = null,
        string $mode = 'none',
    ): VersionTagSettingsController {
        $handler = new ResultHandler(self::createStub(LoggerInterface::class));
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(1);
        if ($factory === null) {
            $factory = self::createStub(VersionTagStyleFactory::class);
            $factory->method('fromConfig')->willReturn(new VersionTagStyle(true, 'CD', VersionTagWrap::Brackets, VersionTagPlacement::End, '', ''));
        }
        if ($presenter === null) {
            $presenter = self::createStub(VersionTagSettingsPresenter::class);
        }
        $registry = $mode === 'none' ? StubConnectionRegistry::empty() : StubConnectionRegistry::withTypes(...($mode === 'multiple' ? ['sonarr', 'radarr'] : ['sonarr']));
        $client = self::createStub(ServarrCustomFormatClient::class);
        $client->method('list')->willReturn($mode === 'failed' ? Result::commandFailure('Offline') : Result::successWithArray(
            in_array($mode, ['present', 'repair'], true) ? [
                ['id' => 1, 'name' => 'ABv1', 'includeCustomFormatWhenRenaming' => $mode === 'present'],
                ['id' => 2, 'name' => 'ABv2', 'includeCustomFormatWhenRenaming' => $mode === 'present'],
            ] : [],
        ));
        $client->method('create')->willReturn(Result::successWithArray(['id' => 1]));
        $client->method('update')->willReturn(Result::successWithArray(['id' => 1]));
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('getConnectionIdByConfigKey')->willReturn(Result::successWithInt(0));
        return new VersionTagSettingsController(
            $handler,
            new VersionTagPreview(new VersionTagEditor()),
            $factory,
            $presenter,
            new MediaManagerFilenameLayoutSources(MediaManagerPorts::keyedLike(FilenameLayoutPuller::class, $puller ?? self::createStub(FilenameLayoutPuller::class))),
            new MediaManagerVersionTagFormatPushers(MediaManagerPorts::keyed(new VersionTagCustomFormatPusher(
                $registry->providers(),
                new ServarrConnectionContextFactory($registry),
                $client,
                $repository,
                $factory,
                $config,
                $handler,
            ))),
        );
    }
}
