<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Auth\RecoveryAccount;
use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\BackgroundRestoreLauncher;
use App\Backup\Recovery\DatabaseRecovery;
use App\Config\SettingsRegistry;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\DatabaseUnavailable;
use App\Core\Logging\BootError;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SentenceEnd;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AppHostNames;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\HostNameGuard;
use App\Web\Security\NetworkAccessGuard;
use App\Web\Security\PasswordHasher;
use App\Web\Security\PublicRouteRegistry;
use App\Web\Templating\ViewRenderer;

/**
 * Answers every request while {@see \App\Kernel\Bootstrap} holds the start at an unavailable database.
 *
 * A browser gets the recovery page, which says what was found and, when moving the file aside
 * loses nothing readable, offers a backup restore and a new database. `/api/health` answers
 * `database_unavailable` with a 503, so a monitor and the desktop window see it. Every other
 * client gets the same facts as JSON, and so does a path that passed the network rule only
 * because it carries its own token, such as a webhook, because the page names server paths.
 *
 * A choice is a POST to {@see ACTION_PATH}. Sign-in and the session's CSRF token both need the
 * database, so {@see DatabaseRecoveryCodes} stands in for them: a form token in the page, and
 * a recovery code read from a file on the server when sign-in is turned on. The network access
 * rule applies before anything else, as it does to the app.
 *
 * The sign-in account lives in the database, so Start New Database with sign-in turned on asks
 * for a new one and saves it in {@see RecoveryAccount} for the new database to take.
 *
 * The database's path, the backup folder, the log, the recovery code's file, SQLite's own words,
 * and why a choice failed name folders on the computer Tabularr runs on, so the page and the JSON
 * answers carry them only to a visitor who may read them, as
 * {@see \App\Web\Security\MigrationGateVisitor} decides for the update gate. Anyone else still
 * gets the choices, which the form token and the recovery code guard, and the backups' names,
 * which a restore needs.
 */
final readonly class DatabaseRecoveryGate
{
    /** Where the page posts a choice. */
    public const string ACTION_PATH = '/database-recovery';

    /** What a visitor who may not read the details is told when a choice failed. */
    private const string HIDDEN_FAILURE = 'The choice did not finish. The reason can name folders on the computer Tabularr runs on, '
        . 'so this page shows it only in a browser that was signed in to Tabularr before the database stopped opening, or in a browser on that computer. '
        . 'It is also in the log of Tabularr there.';

    public function __construct(
        private DatabaseRecovery      $recovery,
        private DatabaseRecoveryCodes $codes,
        private ViewRenderer          $viewRenderer,
        private NetworkAccessGuard    $networkAccessGuard,
        private AuthPolicyFactory     $authPolicyFactory,
        private RecoveryAccount       $recoveryAccount,
        private PasswordHasher        $passwordHasher,
        private LoggerInterface       $logger,
        private ResultHandler         $resultHandler,
        private PublicRouteRegistry   $publicRouteRegistry,
        private AppHostNames          $hostNames,
        private BackgroundRestore     $background,
        private BackgroundRestoreLauncher $launcher,
        private BackgroundRestorePage $progressPage,
    ) {}

    /**
     * `$mayReadDetails` says whether this visitor may read the paths and SQLite's words. It is
     * asked at most once, and only for an answer that has them, and without it nobody reads them.
     *
     * @param ?\Closure(): bool $mayReadDetails
     */
    public function response(Request $request, DatabaseUnavailable $unavailable, string $cspNonce, ?\Closure $mayReadDetails = null): Response
    {
        $refusal = $this->networkAccessGuard->refusalFor($request);
        if ($refusal !== null) {
            return $refusal;
        }

        // A page under a name that resolves to the app would read this page and its form token,
        // so only the app's own names are served, as HostNameGuard serves them. A path that
        // carries its own token gets the plain answer below under any name. Nothing is learned
        // or recorded, because the session and the settings need the database.
        $path = $request->getPath();
        if (!$this->publicRouteRegistry->carriesItsOwnCredential($request)
            && !$this->hostNames->accepts((string) $request->getHeader('Host', ''), $this->authPolicyFactory->peerIsTrustedProxy())) {
            return HostNameGuard::refusalResponse($request, AppHostNames::hostOf((string) $request->getHeader('Host', '')), $this->logger);
        }

        if ($path === '/api/health') {
            return HealthResponse::build('database_unavailable', true, null);
        }

        if ($path === BackgroundRestorePage::PROGRESS_PATH && $request->isMethod('GET')) {
            return BackgroundRestorePage::state($this->background->running());
        }

        if ($path === self::ACTION_PATH && $request->isMethod('POST')) {
            return $this->choose($request, $unavailable, $cspNonce, $mayReadDetails !== null && $mayReadDetails());
        }

        // A remote client may reach this path without the network rule's say, so it learns
        // nothing about the server.
        if ($this->publicRouteRegistry->carriesItsOwnCredential($request)) {
            $this->logger->notice('Refused ' . LogText::path($path) . ' while the database is unavailable.', LogCategory::forClass(self::class));

            return Response::json([
                'ok'    => false,
                'error' => 'Tabularr cannot open its database.',
                'code'  => 'database_unavailable',
            ], 503)->withHeader('Cache-Control', 'no-store');
        }

        $readsDetails = $mayReadDetails !== null && $mayReadDetails();
        if ($request->wantsJson() || $request->isHtmx() || str_starts_with($path, '/api/') || str_starts_with($path, '/ui/')) {
            // Notice, because Bootstrap already reported the cause once at error.
            $this->logger->notice('Refused ' . LogText::path($path) . ' while the database is unavailable.', LogCategory::forClass(self::class));

            return Response::json([
                'ok'    => false,
                'error' => $unavailable->message($readsDetails),
                'code'  => 'database_unavailable',
                'state' => $unavailable->inspection->state->value,
            ], 503)->withHeader('Cache-Control', 'no-store');
        }

        return $this->page($unavailable, $cspNonce, $readsDetails, '');
    }

    /** Runs the posted choice, and answers with a redirect into the app or the page with the reason. */
    private function choose(Request $request, DatabaseUnavailable $unavailable, string $cspNonce, bool $readsDetails): Response
    {
        if (!$this->codes->acceptsFormToken($request->getStringInput('form_token'))) {
            return $this->page($unavailable, $cspNonce, $readsDetails, 'The page was out of date. Choose again.', 403);
        }
        $signIn = $this->signInEnabled();
        if ($signIn) {
            $verdict = $this->codes->verifyCode($request->getStringInput('recovery_code'));
            if ($verdict !== RecoveryCodeVerdict::Accepted) {
                return $this->refuseWrongCode($unavailable, $cspNonce, $readsDetails, $verdict === RecoveryCodeVerdict::Replaced);
            }
        }
        if (!$unavailable->offersChoices) {
            return $this->page($unavailable, $cspNonce, $readsDetails, 'This database cannot be replaced from here, because the file may be fine.', 409);
        }

        $action = $request->getStringInput('action');
        // What is wrong with the new account names no folder, so every visitor reads it.
        $account = $action === 'new' && $signIn ? $this->accountFromForm($request) : null;
        if ($account !== null && $account->isFailure()) {
            return $this->page($unavailable, $cspNonce, $readsDetails, ReaderMessage::of($account), 422);
        }
        if ($action === 'restore') {
            return $this->restoreInBackground($request->getStringInput('backup'));
        }
        $result = match ($action) {
            'new'     => $account !== null ? $this->startNewWithAccount($account->getValue()['username'], $account->getValue()['hash']) : $this->recovery->startNew(),
            default   => null,
        };
        if ($result === null) {
            return $this->page($unavailable, $cspNonce, $readsDetails, 'Choose a backup to restore or start a new database.', 400);
        }

        $result->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            // Why a choice failed can name the backup folder or the database's.
            return $this->page($unavailable, $cspNonce, $readsDetails, $readsDetails ? ReaderMessage::of($result) : self::HIDDEN_FAILURE, 422, !$readsDetails);
        }

        $this->codes->clear();

        // The next request boots again, finds the database usable and serves the app, or the
        // migration page while an older backup is brought up to date.
        return Response::redirect('/', 303)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Starts the restore of the chosen backup in a process of its own, so the page shows its
     * progress at once and closing the page does not stop it, and answers with a redirect to the
     * page. A restore that runs already, started from this browser or another, starts no second
     * one. The process clears the recovery code and the recovery account once the backup is in
     * place, because the restored backup brings its own account.
     */
    private function restoreInBackground(string $backup): Response
    {
        $file = $this->recovery->findBackup($backup);
        if ($this->background->claim(BackgroundRestoreKind::Recovery, $backup, $file !== null ? $file->bytes : 0)) {
            $started = $this->launcher->start(BackgroundRestoreKind::Recovery, $backup)->log($this->resultHandler, __METHOD__);
            if ($started->isFailure()) {
                $this->background->fail('The restore could not be started. ' . ReaderMessage::of($started), true);
            }
        }

        return Response::redirect('/', 303)->withHeader('Cache-Control', 'no-store');
    }

    /** Refuses a wrong code, and says whether the code in the file is now a new one. */
    private function refuseWrongCode(DatabaseUnavailable $unavailable, string $cspNonce, bool $readsDetails, bool $replaced): Response
    {
        if ($replaced) {
            $this->logger->warning(
                sprintf('A database recovery choice was refused, and the recovery code was replaced after %d wrong codes.', SettingsRegistry::DATABASE_RECOVERY_CODE_ATTEMPTS),
                LogCategory::forClass(self::class),
            );

            return $this->page($unavailable, $cspNonce, $readsDetails, sprintf(
                'The recovery code does not match. After %d wrong codes the code was replaced, so read the new one from the file named below.',
                SettingsRegistry::DATABASE_RECOVERY_CODE_ATTEMPTS,
            ), 403);
        }

        $this->logger->warning('A database recovery choice was refused, because the recovery code did not match.', LogCategory::forClass(self::class));

        return $this->page($unavailable, $cspNonce, $readsDetails, 'The recovery code does not match the one in the file named below.', 403);
    }

    /**
     * The username and the password hash of the sign-in account the form names, or why the form
     * cannot make one.
     *
     * @return Result<array{username: string, hash: string}>
     */
    private function accountFromForm(Request $request): Result
    {
        $username = trim($request->getStringInput('username'));
        $password = $request->getStringInput('password');
        if ($username === '') {
            return Result::invalidArgumentFailure('Enter a username for the new sign-in account.', LogLevel::Debug);
        }
        if ($password !== $request->getStringInput('password_confirmation')) {
            return Result::invalidArgumentFailure('The passwords do not match.', LogLevel::Debug);
        }
        $valid = $this->passwordHasher->validate($password);
        if ($valid->isFailure()) {
            return $valid;
        }

        return Result::successWithArray(['username' => $username, 'hash' => $this->passwordHasher->hash($password)]);
    }

    /**
     * Saves the sign-in account, then starts the new database.
     *
     * The account is saved first, so no request can find the new database without it waiting.
     *
     * @return Result<string>
     */
    private function startNewWithAccount(string $username, #[\SensitiveParameter] string $passwordHash): Result
    {
        if (!$this->recoveryAccount->store($username, $passwordHash)) {
            return Result::fileSystemFailure(
                'The new sign-in account could not be saved in the runtime folder, so nothing was changed.',
            );
        }

        $started = $this->recovery->startNew();
        if ($started->isFailure()) {
            $this->recoveryAccount->clear();
        }

        return $started;
    }

    /** `$errorHidden` says that `$error` stands in for a reason this visitor may not read. */
    private function page(DatabaseUnavailable $unavailable, string $cspNonce, bool $readsDetails, string $error, int $status = 503, bool $errorHidden = false): Response
    {
        $running = $this->background->running();
        if ($running !== null) {
            return $this->progressPage->response($running, $cspNonce);
        }
        $failed = $this->background->read();
        if ($error === '' && $failed !== null && $failed->failed() && $failed->kind === BackgroundRestoreKind::Recovery) {
            // Why a restore failed can name the backup folder or the database's.
            $errorHidden = !$readsDetails && $failed->errorNamesFolders;
            $error = $errorHidden ? self::HIDDEN_FAILURE : SentenceEnd::of($failed->error) . NameMark::fromStars(' To try again, choose a backup and then *Restore Backup*.');
            $status = 422;
        }
        $dates = new DateFormatter(DateFormatter::FORMAT_ISO, date_default_timezone_get());
        $bytes = new ByteFormatter();
        $backups = [];
        if ($unavailable->offersChoices) {
            foreach ($this->recovery->backupFiles() as $file) {
                $backups[] = [
                    'name' => $file->name,
                    'size' => $bytes->format($file->bytes),
                    'date' => $dates->logLine($file->modifiedAt),
                ];
            }
        }

        $signIn = $unavailable->offersChoices && $this->signInEnabled();
        $content = $this->viewRenderer->render('pages/database-unavailable.php', [
            'state'           => $unavailable->inspection->state->value,
            'missing'         => $unavailable->inspection->state === DatabaseFileState::Missing,
            'readsDetails'    => $readsDetails,
            'databasePath'    => $readsDetails ? $unavailable->inspection->path : '',
            'detail'          => $readsDetails ? $unavailable->inspection->detail : '',
            'offersChoices'   => $unavailable->offersChoices,
            'backups'         => $backups,
            'backupDirectory' => $readsDetails ? $this->recovery->backupDirectory() : '',
            'formToken'       => $unavailable->offersChoices ? $this->codes->formToken() : '',
            'codeRequired'    => $signIn,
            'codePath'        => $signIn ? $this->codePathAfterIssuing($readsDetails) : '',
            'actionPath'      => self::ACTION_PATH,
            'error'           => $error,
            'errorHidden'     => $errorHidden,
            'logPath'         => $readsDetails ? BootError::mainLogPath('index') : '',
            'cspNonce'        => $cspNonce,
        ]);

        $html = $this->viewRenderer->render('layout-gate.php', [
            'pageTitle'      => $unavailable->inspection->state->describe(),
            'contentHtml'    => $content,
            'refreshSeconds' => 0,
            'cspNonce'       => $cspNonce,
        ]);

        return Response::html($html, $status)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Creates the recovery code file when it is missing, and returns where it is, or only its
     * name for a visitor who may not read the folders of this computer.
     */
    private function codePathAfterIssuing(bool $readsDetails): string
    {
        $this->codes->code();

        return $readsDetails ? $this->codes->codePath() : DatabaseRecoveryCodes::CODE_FILE_NAME;
    }

    private function signInEnabled(): bool
    {
        return $this->authPolicyFactory->current()->isEnabled();
    }
}
