<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\BackgroundRestoreLauncher;
use App\Backup\Recovery\NewerDataRestore;
use App\Config\ConfigSchema;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SentenceEnd;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\RecoveryCodeCommand;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AppHostNames;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\HostNameGuard;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\NetworkAccessGuard;
use App\Web\Templating\ViewRenderer;

/**
 * The page a browser gets when `tabularr.db` or `config.json` was written by a newer version of
 * Tabularr, which offers to restore the backup the update made before it changed the database.
 *
 * {@see \App\Web\WebKernel} sends a page request and the confirmation here: while the start is
 * held at a newer database, and before the app's own container exists when the settings file is
 * newer. The page names the backup {@see NewerDataRestore} offers,
 * when it was made and by which update, and what is lost. It restores only when a person confirms,
 * with a POST to {@see ACTION_PATH}.
 *
 * Sign-in cannot be checked against a database this version cannot open, so the person proves
 * they own this install in one of the two ways the first-run claim accepts: a browser on this
 * computer, as {@see LoopbackRelay} decides, or the recovery code that
 * {@see DatabaseRecoveryCodes} writes only to a file in the data folder. The form token in the
 * page stands in for the session's CSRF token, as on the recovery page. docs/SECURITY.md "The
 * restore offer" says why that is enough.
 */
final readonly class RestoreOfferGate
{
    /** Where the page posts the confirmed restore. */
    public const string ACTION_PATH = '/restore-offer';

    public function __construct(
        private NewerDataRestore      $restore,
        private DatabaseRecoveryCodes $codes,
        private ViewRenderer          $viewRenderer,
        private AuthPolicyFactory     $authPolicyFactory,
        private LoopbackRelay         $loopbackRelay,
        private NetworkAccessGuard    $networkAccessGuard,
        private AppHostNames          $hostNames,
        private LoggerInterface       $logger,
        private ResultHandler         $resultHandler,
        private BackgroundRestore     $background,
        private BackgroundRestoreLauncher $launcher,
        private BackgroundRestorePage $progressPage,
    ) {}

    /** Whether this gate answers `$request`: a page, or the confirmed restore. */
    public static function answers(Request $request): bool
    {
        $path = $request->getPath();
        if ($path === self::ACTION_PATH) {
            return $request->isMethod('POST');
        }
        if ($path === BackgroundRestorePage::PROGRESS_PATH) {
            return $request->isMethod('GET');
        }

        return $request->isMethod('GET') && !$request->wantsJson() && !$request->isHtmx()
            && !str_starts_with($path, '/api/') && !str_starts_with($path, '/ui/') && $path !== '/migration-status';
    }

    /**
     * The network rule and the host-name check come first, as on the recovery page. A page under
     * a name that resolves to Tabularr would read the form token, so only Tabularr's own names
     * are served. Nothing here builds a service that opens the database, which
     * {@see HostNameGuard} does through the events it records, so the newer file stays free to
     * move aside on Windows too.
     */
    public function response(Request $request, string $cspNonce): Response
    {
        $refusal = $this->networkAccessGuard->refusalFor($request);
        if ($refusal !== null) {
            return $refusal;
        }
        $host = (string) $request->getHeader('Host', '');
        if (!$this->hostNames->accepts($host, $this->authPolicyFactory->peerIsTrustedProxy())) {
            return HostNameGuard::refusalResponse($request, AppHostNames::hostOf($host), $this->logger);
        }

        if ($request->getPath() === BackgroundRestorePage::PROGRESS_PATH) {
            return BackgroundRestorePage::state($this->background->running());
        }
        $onThisComputer = $this->onThisComputer($request);
        if ($request->getPath() === self::ACTION_PATH && $request->isMethod('POST')) {
            return $this->confirm($request, $cspNonce, $onThisComputer);
        }

        return $this->page($cspNonce, $onThisComputer, '');
    }

    /**
     * Starts the restore of the offered backup in the background once the form proves who sent
     * it, and answers with a redirect to the page, which then shows the restore's progress, or
     * the page with the reason it did not start.
     */
    private function confirm(Request $request, string $cspNonce, bool $onThisComputer): Response
    {
        if (!$this->codes->acceptsFormToken($request->getStringInput('form_token'))) {
            return $this->page($cspNonce, $onThisComputer, 'The page was out of date. Read it again and confirm again.', 403);
        }
        if (!$onThisComputer) {
            $verdict = $this->codes->verifyCode($request->getStringInput('recovery_code'));
            if ($verdict !== RecoveryCodeVerdict::Accepted) {
                $this->logger->warning('A restore from the restore offer was refused, because the recovery code did not match.', LogCategory::forClass(self::class));

                return $this->page($cspNonce, $onThisComputer, $verdict === RecoveryCodeVerdict::Replaced
                    ? sprintf('The recovery code does not match. After %d wrong codes the code was replaced, so read the new one from the file.', SettingsRegistry::DATABASE_RECOVERY_CODE_ATTEMPTS)
                    : 'The recovery code does not match the one in the file.', 403);
            }
        }
        if ($request->getStringInput('understood') !== '1') {
            return $this->page($cspNonce, $onThisComputer, NameMark::fromStars('Check the box that says you understand what is lost, and choose *Restore Backup* again.'), 422);
        }

        // The restore runs in a process of its own, so the page shows its progress at once and
        // closing the page does not stop it. A restore that runs already, started from this
        // browser or another, starts no second one, and the page shows its progress.
        $backup = $request->getStringInput('backup');
        $offer = $this->restore->offer();
        if ($this->background->claim(BackgroundRestoreKind::Offer, $backup, $offer !== null ? $offer->bytes : 0)) {
            $started = $this->launcher->start(BackgroundRestoreKind::Offer, $backup)->log($this->resultHandler, __METHOD__);
            if ($started->isFailure()) {
                $this->background->fail('The restore could not be started. ' . ReaderMessage::of($started), true);
            }
        }

        // The page shows the progress, or the reason the restore failed.
        return Response::redirect('/', 303)->withHeader('Cache-Control', 'no-store');
    }

    private function page(string $cspNonce, bool $onThisComputer, string $error, int $status = 503): Response
    {
        $running = $this->background->running();
        if ($running !== null) {
            return $this->progressPage->response($running, $cspNonce);
        }
        $failed = $this->background->read();
        if ($error === '' && $failed !== null && $failed->failed() && $failed->kind === BackgroundRestoreKind::Offer) {
            // Why a restore failed can name folders, which only a browser on this computer reads.
            $error = $onThisComputer || !$failed->errorNamesFolders
                ? SentenceEnd::of($failed->error) . NameMark::fromStars(' Choose *Restore Backup* to try again.')
                : 'The restore did not finish. The reason can name folders on the computer Tabularr runs on, so this page shows it only in a browser on that computer. It is also in the log of Tabularr there.';
            $status = 422;
        }
        $newer = $this->restore->newerData();
        $offer = $newer->any() ? $this->restore->offer() : null;
        $dates = new DateFormatter(DateFormatter::FORMAT_ISO, date_default_timezone_get());
        $content = $this->viewRenderer->render('pages/restore-offer.php', [
            'newer'           => $newer,
            'databaseReads'   => SchemaMigrator::SCHEMA_VERSION,
            'configReads'     => ConfigSchema::VERSION,
            'version'         => AppVersion::display(),
            'backupName'      => $offer?->name->fileName ?? '',
            'backupMadeAt'    => $offer !== null ? $dates->logLine($offer->name->madeAt) : '',
            'backupUpdatedBy' => $offer?->name->updatedBy ?? '',
            'backupSize'      => $offer !== null ? (new ByteFormatter())->format($offer->bytes) : '',
            // The folder the offered backup is in, which is the folder beside the database for a
            // copy an update left waiting there, and the backup folder when there is none to offer.
            'backupDirectory' => $onThisComputer ? ($offer !== null ? dirname($offer->path) : $this->restore->backupDirectory()) : '',
            'formToken'       => $offer !== null ? $this->codes->formToken() : '',
            'codeRequired'    => $offer !== null && !$onThisComputer,
            'codeCommand'     => $offer !== null && !$onThisComputer ? $this->codeCommandAfterIssuing() : null,
            'actionPath'      => self::ACTION_PATH,
            'error'           => $error,
            'cspNonce'        => $cspNonce,
        ]);

        $html = $this->viewRenderer->render('layout-gate.php', [
            'pageTitle'      => $newer->any() ? 'Data from a newer version' : 'Restore finished',
            'contentHtml'    => $content,
            'refreshSeconds' => 0,
            'cspNonce'       => $cspNonce,
            // The backup's file name and folder are long, and fit on one line in the wide box.
            'wideShell'      => true,
        ]);

        return Response::html($html, $status)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Creates the recovery code when it is missing, and gives the command that reads it on this
     * install, which names the code file's real path, the only folder of this computer that the
     * page shows a visitor who is not on this computer.
     */
    private function codeCommandAfterIssuing(): RecoveryCodeCommand
    {
        $this->codes->code();

        return RecoveryCodeCommand::forHost(HostPackageManager::forThisHost(), $this->codes->codePath(), (string) gethostname());
    }

    private function onThisComputer(Request $request): bool
    {
        $policy = $this->authPolicyFactory->current();

        return $this->loopbackRelay->isOnThisComputer($request, $this->authPolicyFactory->clientAddress($policy));
    }
}
