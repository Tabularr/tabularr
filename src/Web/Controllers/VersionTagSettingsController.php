<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\MediaManagerVersionTagFormatPushers;
use App\MediaProcessing\Metadata\VersionTagPreview;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\StatusCallout;
use App\Web\Presenters\VersionTagSettingsPresenter;

/**
 * Action endpoints for the version-tag settings: live preview, layout pull,
 * and custom-format push. Scalar saves stay on {@see SettingsController}.
 */
final class VersionTagSettingsController
{
    public function __construct(
        private readonly ResultHandler                 $resultHandler,
        private readonly VersionTagPreview             $versionTagPreview,
        private readonly VersionTagStyleFactory        $versionTagStyleFactory,
        private readonly VersionTagSettingsPresenter   $versionTagSettingsPresenter,
        private readonly MediaManagerFilenameLayoutSources   $layoutSources,
        private readonly MediaManagerVersionTagFormatPushers $formatPushers,
    ) {}

    /**
     * POST /settings/task-config/version-tag-preview
     *
     * `samples=short` answers the short preview under Placement, and anything else answers
     * the full one in Filename Layouts. Both read every field, saved or not.
     */
    public function preview(Request $request): Response
    {
        $fields = [];
        foreach ([
            'tasks.version_tag.prefix',
            'tasks.version_tag.wrap',
            'tasks.version_tag.placement',
            'library.sonarr_episode_filename_layout',
            'library.radarr_movie_filename_layout',
        ] as $key) {
            $fields[$key] = Cast::toString($request->getInputParam($key, ''));
        }

        $style = $this->versionTagStyleFactory->fromPreviewFields($fields);
        $limit = Cast::toString($request->getInputParam('samples', '')) === 'short'
            ? VersionTagPreview::SHORT_COUNT
            : null;
        $html = $this->versionTagSettingsPresenter->renderPreviewLines(
            $this->versionTagPreview->lines($style, $limit),
            $style,
        );

        return Response::html($html);
    }

    /**
     * POST /settings/task-config/pull-filename-layout
     *
     * It returns JSON with every naming format of the media manager and does not persist. The
     * client fills each format, checks its Automatic, and Save writes them.
     */
    public function pullLayout(Request $request): Response
    {
        $type = strtolower(Cast::toString($request->getInputParam('type', '')));
        $source = $this->layoutSources->forType($type);
        $fetched = ($source === null
            ? Result::invalidArgumentFailure('Type must be sonarr or radarr.')->withCategory(LogCategory::forClass(self::class))
            : $source->fetch($type))->log($this->resultHandler, __METHOD__);
        if ($fetched->isFailure()) {
            return $this->pullJson(false, ReaderMessage::of($fetched), 'danger');
        }

        $payload = $fetched->getValue();
        $message = 'Pulled from ' . $payload['connectionName'] . '.';
        $tone = 'success';
        if ($payload['warning'] !== '') {
            $message .= ' ' . $payload['warning'];
            $tone = 'warning';
        }

        return $this->pullJson(true, $message, $tone, 200, [
            'layout'         => $payload['layout'],
            'connectionName' => $payload['connectionName'],
            'warning'        => $payload['warning'],
            'formats'        => $payload['formats'],
        ]);
    }

    /**
     * POST /settings/task-config/create-version-tag-formats
     */
    public function pushCustomFormats(Request $request): Response
    {
        $prefix = Cast::toString($request->getInputParam('tasks.version_tag.prefix', ''));
        $countRaw = Cast::toString($request->getInputParam('tasks.version_tag.servarr_format_count', ''));
        $count = $countRaw === '' ? null : Cast::toInt($countRaw);
        $pushed = $this->pushToEveryManager($prefix === '' ? null : $prefix, $count);
        if ($pushed->isFailure()) {
            return Response::html(StatusCallout::html('danger', ReaderMessage::of($pushed)));
        }

        $failed = 0;
        $created = 0;
        $repaired = 0;
        $lines = [];
        foreach ($pushed->getValue() as $report) {
            $failed += $report['failed'];
            $created += $report['created'];
            $repaired += $report['repaired'];
            if ($report['message'] !== '') {
                $lines[] = $report['message'];
            }
        }

        $tone = 'success';
        if ($failed > 0) {
            $tone = 'danger';
        } elseif ($created === 0 && $repaired === 0) {
            $tone = 'warning';
        }
        $message = implode(' ', $lines);
        if ($message === '') {
            $message = 'Nothing to do.';
        }

        return Response::html(StatusCallout::html($tone, $message));
    }

    /**
     * The reports of every pusher that reached a connection, or the first failure when none did.
     *
     * @return Result<list<array{connectionName: string, type: string, created: int, alreadyPresent: int, repaired: int, failed: int, createdNames: list<string>, alreadyPresentNames: list<string>, repairedNames: list<string>, failedNames: list<string>, message: string}>>
     */
    private function pushToEveryManager(?string $prefix, ?int $count): Result
    {
        $reports = [];
        $firstFailure = null;
        foreach ($this->formatPushers->services() as $pusher) {
            $pushed = $pusher->push($prefix, $count)->log($this->resultHandler, __METHOD__);
            if ($pushed->isSuccess()) {
                array_push($reports, ...$pushed->getValue());
                continue;
            }
            $firstFailure ??= $pushed;
        }

        if ($reports === [] && $firstFailure !== null) {
            return $firstFailure;
        }
        if ($reports === []) {
            return Result::commandFailure('No usable Sonarr or Radarr connection.')->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithArray($reports);
    }

    /**
     * @param 'success'|'warning'|'danger'|'info' $tone
     * @param array<string, mixed> $extra
     */
    private function pullJson(bool $ok, string $message, string $tone, int $status = 200, array $extra = []): Response
    {
        return Response::json(array_merge([
            'ok'          => $ok,
            'message'     => $message,
            'calloutHtml' => StatusCallout::html($tone, $message),
        ], $extra), $status);
    }
}
