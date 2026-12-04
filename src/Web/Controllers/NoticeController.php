<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Health\SystemHealthService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\ResultHandler;
use App\Library\OwedRefreshes\OwedRefreshReader;
use App\Web\Help\HelpTip;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\FirstScanNotice;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\MediaInfoWaitingCallout;
use App\Web\Presenters\OwedRefreshCallout;
use App\Web\Presenters\StatusTone;
use App\Web\Templating\ViewRenderer;

/**
 * The notices a user dismisses outside Settings → Status: help tips and owed refreshes.
 *
 * It also renders the owed refreshes callout and shows dismissed help tips again.
 * A health dismissal keeps its own route on {@see SettingsStatusController}, because it is
 * checked against the live issue. See docs/HEALTH.md "Notices".
 */
final class NoticeController
{
    public function __construct(
        private readonly OwedRefreshCallout  $owedRefreshCallout,
        private readonly OwedRefreshReader   $owedRefreshReader,
        private readonly NoticeRepository    $notices,
        private readonly SystemHealthService $systemHealth,
        private readonly ViewRenderer        $viewRenderer,
        private readonly ResultHandler       $resultHandler,
        private readonly LoggerInterface     $logger,
        private readonly FirstScanNotice     $firstScanNotice,
        private readonly MediaInfoWaitingCallout $mediaInfoWaiting,
    ) {}

    /**
     * GET /libraries/first-scan-notice renders the notice naming the libraries whose first scan
     * has not started and those whose first scan did not finish, which the Media page and
     * Settings → Libraries load after they paint.
     */
    public function firstScanNotice(Request $request): Response
    {
        $notStarted = $this->firstScanNotice->libraries();

        return Response::html($this->viewRenderer->render('partials/first-scan-notice.php', [
            'first_scan_libraries'  => $notStarted,
            'first_scan_unfinished' => $this->firstScanNotice->unfinishedLibraries($notStarted),
        ]));
    }

    /** GET /settings/libraries/owed-refreshes renders the callout again. */
    public function owedRefreshes(Request $request): Response
    {
        return Response::html($this->renderOwedRefreshes());
    }

    /**
     * GET /settings/libraries/mediainfo-waiting renders the callout that says library scans
     * leave MediaInfo out and how many files wait for it, which Settings → Libraries loads after
     * it paints while Read MediaInfo in Library Scans is off. With the setting on it answers an
     * empty hidden node, so a page left open drops the callout at its next reload.
     */
    public function mediaInfoWaiting(Request $request): Response
    {
        $state = $this->mediaInfoWaiting->state();
        if ($state === null) {
            return Response::html('<div id="mediainfo-waiting" hidden></div>');
        }

        return Response::html($this->viewRenderer->render('partials/settings/libraries/mediainfo-waiting.php', [
            'mediainfo_waiting' => $state,
        ]));
    }

    /**
     * POST /notices/dismiss dismisses one help tip or one owed refresh.
     *
     * A help tip is stored at its current version and answers empty, which removes its
     * callout. An owed refresh answers with the callout again, plus the topbar health badge
     * out of band. A refresh that is not open, such as one a double click already dismissed,
     * is a no-op that renders again. Any other key, a `health.` one or a help tip no
     * {@see HelpTip} case names, is refused.
     */
    public function dismiss(Request $request): Response
    {
        $storedKey = trim($request->getStringInput('key'));
        $helpPrefix = NoticeKind::Help->prefix();
        if (str_starts_with($storedKey, $helpPrefix)) {
            $tip = HelpTip::tryFrom(substr($storedKey, strlen($helpPrefix)));
            if ($tip === null) {
                return $this->refuse($storedKey);
            }
            $this->notices->dismiss(NoticeKind::Help, $tip->value, $tip->version())->log($this->resultHandler, __METHOD__);

            return Response::html('');
        }

        $prefix = NoticeKind::Refresh->prefix();
        if (!str_starts_with($storedKey, $prefix)) {
            return $this->refuse($storedKey);
        }

        $key = substr($storedKey, strlen($prefix));
        $owedResult = $this->owedRefreshReader->owedLibraryIds()->log($this->resultHandler, __METHOD__);
        if ($owedResult->isSuccess() && array_key_exists($key, $owedResult->getValue())) {
            $this->notices->dismiss(NoticeKind::Refresh, $key)->log($this->resultHandler, __METHOD__);
        }

        return Response::html(
            $this->renderOwedRefreshes() . $this->viewRenderer->render('partials/topbar-health.php', [
                'healthIssues' => $this->systemHealth->issues(),
                'oob'          => true,
            ]),
        );
    }

    /**
     * POST /notices/reset-help shows every tip the user hid again, from the Hidden Tips row in
     * the Appearance section of Settings → General, and answers with the row's status line.
     */
    public function resetHelp(Request $request): Response
    {
        $resetResult = $this->notices->reset(NoticeKind::Help)->log($this->resultHandler, __METHOD__);
        if ($resetResult->isFailure()) {
            return Response::html(InlineStatus::html('The hidden tips could not be shown again. Check the log for details.', StatusTone::Error, small: true, tag: 'span'));
        }

        return Response::html(InlineStatus::html('Every hidden tip shows again.', StatusTone::Success, small: true, fade: true, tag: 'span'));
    }

    private function refuse(string $storedKey): Response
    {
        $this->logger->notice('dismiss refused a key it does not dismiss: "' . $storedKey . '"', LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => 'This notice cannot be dismissed here.'], 400);
    }

    private function renderOwedRefreshes(): string
    {
        return $this->viewRenderer->render('partials/settings/libraries/owed-refreshes.php', [
            'owed_refresh_groups' => $this->owedRefreshCallout->groups(),
        ]);
    }
}
