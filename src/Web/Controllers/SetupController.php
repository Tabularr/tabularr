<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionNeed;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\DetailedMediaInfoMode;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Config\FeatureSetting;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Services\FeatureSwitches;
use App\Web\Services\ThemeDiscovery;
use App\Web\Services\TopbarPagesNotifier;
use App\Web\Setup\ConnectionStartingPermissions;
use App\Web\Setup\SetupChecklist;
use App\Web\Setup\SetupConnections;
use App\Web\Setup\SetupFeaturesStep;
use App\Web\Setup\SetupLine;
use App\Web\Setup\SetupMark;
use App\Web\Setup\SetupReturn;
use App\Web\Setup\SetupSafetyStep;
use App\Web\Setup\SetupSavedSteps;
use App\Web\Setup\SetupSchedules;
use App\Web\Setup\SetupSecurityStep;
use App\Web\Setup\SetupStep;
use App\Web\Setup\SetupTriggers;
use App\Web\Setup\SetupWebhookJob;
use App\Web\Setup\SetupWebhookJobKind;
use App\Web\Setup\SetupWebhookJobRunner;
use App\Web\Setup\SetupWebhookJobs;
use App\Web\Setup\SetupWebhookRun;
use App\Web\Templating\ViewRenderer;

/**
 * The guided setup at `/setup`, in the app's frame without the settings sidebar.
 *
 * `/setup` opens Summary and `/setup/{step}` one place of the setup, with the step rail on the
 * left. A first run carries `?run=first` on every link, so its steps commit as they go, and a
 * setup opened again saves a step only through its Save. The setup keeps no state of its own,
 * and each place reads the settings it shows.
 */
class SetupController
{
    /** The themes Welcome offers, in its order, each with the line its card carries. */
    private const array THEMES = [
        'light' => 'Light backgrounds everywhere.',
        'dark'  => 'Dark backgrounds everywhere.',
        'auto'  => "Follows this device's light or dark setting.",
    ];

    /** The header of a save of the Automation step that started webhook jobs, naming how many, so the step stays to show them. */
    public const string WEBHOOK_JOBS_HEADER = 'X-Tabularr-Webhook-Jobs';

    /** What a save answers while a job of the last save still asks an app. */
    public const string STILL_SAVING = "Tabularr is still setting up the webhooks of the last save, so this save changed nothing. Each app's result shows on this step when it ends, and the step can be saved again then.";

    public function __construct(
        private readonly SetupChecklist  $checklist,
        private readonly Config          $config,
        private readonly ThemeDiscovery  $themeDiscovery,
        private readonly ViewRenderer    $viewRenderer,
        private readonly CsrfService     $csrfService,
        private readonly MercureSettings $mercureSettings,
        private readonly SetupConnections $setupConnections,
        private readonly ConnectionSignInRegistry $signIns,
        private readonly ConnectionPasswordSignInRegistry $passwordSignIns,
        private readonly SetupSecurityStep $securityStep,
        private readonly SetupSafetyStep $safetyStep,
        private readonly SetupSchedules  $setupSchedules,
        private readonly SetupTriggers   $setupTriggers,
        private readonly PlainHttpVisitor $plainHttpVisitor,
        private readonly ResultHandler    $resultHandler,
        private readonly SetupSavedSteps  $savedSteps,
        private readonly SetupFeaturesStep $featuresStep,
        private readonly TopbarPagesNotifier $topbarPages,
        private readonly FeatureSwitches $featureSwitches,
        private readonly SetupWebhookJobs $webhookJobs,
        private readonly SetupWebhookJobRunner $webhookJobRunner,
        private readonly ConnectionStartingPermissions $startingPermissions,
        private readonly ProviderAvailability $providerAvailability,
    ) {}

    /** GET /setup and GET /setup/{step}. An unknown step goes to Summary. */
    public function show(Request $request): Response
    {
        $firstRun = $request->getStringQuery(SetupStep::FIRST_RUN_QUERY) === SetupStep::FIRST_RUN_VALUE;
        // The page that opened Setup, which every link inside it carries on, so Exit Setup returns there.
        $returnTo = SetupReturn::accepted($request->getStringQuery(SetupStep::RETURN_QUERY));
        $step = SetupStep::tryFrom(Cast::toString($request->getRouteParam('step', SetupStep::Summary->value)));
        if ($step === null) {
            return Response::redirect(SetupStep::Summary->url($firstRun, $returnTo), 302);
        }

        // Summary and the rail both mark a step set only once the person saved it in Setup.
        $saved = $this->savedSteps->all();
        $read = $this->checklist->lines();
        $lines = SetupChecklist::asSaved($read, $saved);
        $states = SetupChecklist::stepStates($lines, $saved);
        $content = $this->viewRenderer->render('pages/setup/page.php', [
            'step'     => $step,
            'firstRun' => $firstRun,
            'lines'    => $lines,
            // First Scan offers Start Scan only while a library has not had its first scan.
            'firstScanDone' => array_filter($read, static fn(SetupLine $line): bool => $line->step === SetupStep::FirstScan && $line->mark === SetupMark::Done) !== [],
            // While a first scan runs or waits, Start Scan is off, so a second one is never started.
            'firstScanRunning' => array_filter($read, static fn(SetupLine $line): bool => $line->step === SetupStep::FirstScan && $line->value === SetupChecklist::FIRST_SCAN_RUNNING) !== [],
            'states'   => $states,
            // A save moves on past the steps that are set up, and Save is on while its own step is not.
            'onward'   => $step->onward($states),
            'stepSet'  => $states[$step->value]['done'] ?? false,
            'themes'   => $this->themeChoices(),
            'returnTo' => $returnTo,
            'exitUrl'  => SetupReturn::exitUrl($returnTo),
            // What Setup says where it would speak of the person's apps while no media manager or
            // media server is connected, or '' when one is: the Connections, Libraries, and First
            // Scan steps then name the metadata providers and lead with what works without an app.
            'appsNeeded' => $this->providerAvailability->unmetSentence(ConnectionNeed::managerOrServer()),
            'metadataProviders' => ListWords::joined(array_map(static fn(string $type): string => ConnectionTypes::find($type)->label ?? $type, ConnectionRole::MetadataProvider->types())),
            ...($step === SetupStep::Connections ? $this->connectionsStep($firstRun) : []),
            'security'   => $step === SetupStep::Security ? $this->securityStep->view() : null,
            'safety'     => $step === SetupStep::Safety ? $this->safetyStep->view($firstRun) : null,
            'automation' => $step === SetupStep::Automation ? $this->automationView($request, $firstRun) : null,
            'features'   => $step === SetupStep::Features ? $this->featuresStep->view() : null,
            // First Scan offers the choice of when a file's Detailed MediaInfo is read, checked as the settings hold it.
            'detailedMediaInfo' => DetailedMediaInfoMode::fromStored($this->config->settingString(DetailedMediaInfoMode::SETTING)),
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => AppDestination::Setup->label(),
            'activeNav'   => 'setup',
            'contentHtml' => $content,
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            // The Automation step draws each app's webhook result again when its job ends.
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem(), MercureTopics::setupWebhooks()]),
        ]));
    }

    /**
     * GET /setup/live draws one part of a Setup page again, the step rail or the Summary's own
     * content, which the page asks for when a scan starts or ends. Each is read as the page reads
     * it, so a first scan that ended no longer reads as running.
     */
    public function live(Request $request): Response
    {
        $part = $request->getStringQuery('part');
        if ($part !== SetupStep::LIVE_RAIL && $part !== SetupStep::LIVE_SUMMARY) {
            return Response::html('', 404);
        }
        $firstRun = $request->getStringQuery(SetupStep::FIRST_RUN_QUERY) === SetupStep::FIRST_RUN_VALUE;
        $returnTo = SetupReturn::accepted($request->getStringQuery(SetupStep::RETURN_QUERY));
        $step = SetupStep::tryFrom($request->getStringQuery('step')) ?? SetupStep::Summary;

        $saved = $this->savedSteps->all();
        $lines = SetupChecklist::asSaved($this->checklist->lines(), $saved);

        return Response::html($part === SetupStep::LIVE_RAIL
            ? $this->viewRenderer->render('partials/setup/rail.php', [
                'step'     => $step,
                'firstRun' => $firstRun,
                'states'   => SetupChecklist::stepStates($lines, $saved),
                'returnTo' => $returnTo,
                'exitUrl'  => SetupReturn::exitUrl($returnTo),
            ])
            : $this->viewRenderer->render('partials/setup/summary.php', [
                'firstRun' => $firstRun,
                'lines'    => $lines,
                'returnTo' => $returnTo,
            ]));
    }

    /**
     * What the Connections step draws besides its apps, which it asks for once the page is up:
     * the metadata providers, Provider Language, and the connection dialog's sign-ins.
     *
     * @return array<string, mixed>
     */
    private function connectionsStep(bool $firstRun): array
    {
        return [
            'providers'           => $this->setupConnections->providers($firstRun),
            'languageChoice'      => $this->setupConnections->languageChoice(),
            'metadataChoices'     => $this->setupConnections->metadataChoices(),
            'connection_sign_ins' => $this->signIns->dialogChoices(),
            'connection_login_types' => $this->passwordSignIns->types(),
            'startingChanges'     => $this->startingPermissions->onValues(),
            'connectedTypes'      => array_map(static fn(Connection $app): string => $app->type, $this->setupConnections->apps()),
        ];
    }

    /**
     * POST /setup/{step}/saved records that the person saved the step, which its rail mark
     * needs. The page posts it after the step's own saves took every change.
     */
    public function markSaved(Request $request): Response
    {
        $step = SetupStep::tryFrom(Cast::toString($request->getRouteParam('step', '')));
        $marked = $step === null
            ? null
            : $this->savedSteps->mark($step)->log($this->resultHandler, __METHOD__);

        return $marked === null || $marked->isFailure()
            ? Response::json(['ok' => false, 'error' => $marked === null ? 'There is no such step.' : ReaderMessage::of($marked)], 400)
            : Response::json(['ok' => true]);
    }

    /**
     * POST /setup/automation/check asks each connected media manager to send its test message
     * to the address it would call, and answers the result lines. Nothing is stored anywhere.
     */
    public function checkAutomation(Request $request): Response
    {
        $this->releaseSession();
        $addresses = $this->postedAddresses($request, $request->getStringInput('app_address'));
        $only = trim($request->getStringInput('check_only'));
        if ($only !== '') {
            $addresses = array_intersect_key($addresses, [$only => true]);
        }

        return Response::html($this->viewRenderer->render('partials/setup/automation-checks.php', [
            'results' => $this->setupTriggers->check($addresses),
        ]));
    }

    /**
     * POST /setup/automation/save writes the Automation step: the schedules first, then
     * Tabularr Address and each checked trigger with its webhook. An address that cannot be
     * saved refuses the step before anything is written, and an app's own refusal names what
     * was saved before it. A save that posts no Tabularr Address keeps the stored one, because
     * a way out of the step leaves out an address the step only proposed, and the address may
     * have been saved somewhere else since the step opened. An address posted empty clears it.
     */
    public function saveAutomation(Request $request): Response
    {
        $this->releaseSession();
        // Two saves never write the same app's webhook at once, so a save waits for the last one's apps.
        if ($this->webhookJobs->isRunning(SetupWebhookJobKind::Save)) {
            $refused = Result::invalidArgumentFailure(self::STILL_SAVING, LogLevel::Notice)->log($this->resultHandler, __METHOD__);

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($refused)], 409);
        }
        // A missing field keeps the stored address, and a field posted empty clears it.
        $posted = $request->getInputParam('app_address');
        $appAddress = $posted === null ? $this->setupTriggers->storedAddress() : Cast::toString($posted);
        $addresses = $this->postedAddresses($request, $appAddress);
        $checked = Cast::toTrimmedNonEmptyStringList($request->getBodyParam('trigger', []));
        $takes = $this->setupTriggers->checkAddresses($appAddress, $addresses, $checked)->log($this->resultHandler, __METHOD__);
        if ($takes->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($takes)], 422);
        }
        $posted = [];
        foreach (['library_scan', 'library_scan_time', 'watch_folders', 'recent_changes', 'backups', 'update_check'] as $field) {
            $value = $request->getStringInputOrNull($field);
            if ($value !== null) {
                $posted[$field] = trim($value);
            }
        }
        // An unchecked switch posts nothing, which means off.
        $posted['watch_folders'] ??= '0';
        $posted['update_check'] ??= '0';
        $schedules = $this->setupSchedules->save($posted)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($schedules->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($schedules)], 422);
        }

        $set = Cast::toTrimmedNonEmptyStringList($request->getBodyParam('trigger_set', []));
        // The subtitle managers whose webhook address, which is not Tabularr's, the person
        // answered Replace for in the step's question.
        $replace = Cast::toTrimmedNonEmptyStringList($request->getBodyParam('trigger_replace', []));
        $triggers = $this->setupTriggers->save($appAddress, $addresses, $checked, $set, $replace)
            ->log($this->resultHandler, __METHOD__);
        $saved = $schedules->getValue();
        if ($triggers->isFailure()) {
            $prefix = $saved === [] ? '' : 'Saved: ' . implode(' ', $saved) . ' Not saved: ';

            return Response::json(['ok' => false, 'error' => $prefix . ReaderMessage::of($triggers)], 422);
        }
        ['lines' => $lines, 'jobs' => $steps] = $triggers->getValue();
        if ($steps === []) {
            return Response::json(['ok' => true, 'message' => implode(' ', [...$saved, ...$lines])]);
        }
        // Each app's webhook is written by a background job, so the step answers at once and shows
        // each app's result when its job ends.
        $begun = $this->webhookJobRunner->begin(SetupWebhookJobKind::Save, $steps)->log($this->resultHandler, __METHOD__);
        if ($begun->isFailure() || $begun->getValue() === null) {
            $prefix = [...$saved, ...$lines] === [] ? '' : 'Saved: ' . implode(' ', [...$saved, ...$lines]) . ' Not saved: ';

            $refused = $begun->isFailure() ? $begun : Result::invalidArgumentFailure(self::STILL_SAVING, LogLevel::Notice)->log($this->resultHandler, __METHOD__);

            return Response::json(['ok' => false, 'error' => $prefix . ReaderMessage::of($refused)], 409);
        }
        $names = ListWords::joined(array_map(static fn(SetupWebhookJob $job): string => $job->name, $steps));

        return Response::json([
            'ok'      => true,
            'message' => implode(' ', [...$saved, ...$lines, sprintf('Tabularr is setting up the webhook in %s now, and each result shows on this step when it ends.', $names)]),
        ])->withHeader(self::WEBHOOK_JOBS_HEADER, (string) count($steps));
    }

    /**
     * GET /setup/automation/webhooks draws what the last save of the Automation step did in each
     * app again, which the step asks for each time one of its webhook jobs ends.
     */
    public function automationWebhooks(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/setup/automation-webhooks.php', [
            'webhookRun' => $this->lastWebhookRun(),
        ]));
    }

    /**
     * GET /setup/automation/adds?app={id} draws what Setup adds in one app again, which the list does
     * each time a webhook job ends while it names the new trigger's ID with a placeholder, so the
     * trigger a save made shows by its own URL without a reload. The address is the one the app's
     * job of the last save used, else Tabularr Address, else the address this browser used.
     */
    public function automationAdds(Request $request): Response
    {
        $id = $request->getStringQuery('app');
        $job = $this->lastWebhookRun()?->job($id);
        $stored = $this->setupTriggers->storedAddress();
        $address = match (true) {
            $job !== null && $job->address !== '' => $job->address,
            $stored !== ''                        => $stored,
            default                               => $this->plainHttpVisitor->browserAddress($request),
        };
        $app = $this->setupTriggers->adds($id, $address);
        if ($app === null) {
            return Response::html('', 404);
        }

        return Response::html($this->viewRenderer->render('partials/setup/automation-adds.php', ['app' => $app]));
    }

    /** The last save's run while it runs and for a day after it ended, or null. */
    private function lastWebhookRun(): ?SetupWebhookRun
    {
        return $this->webhookJobs->shown(SetupWebhookJobKind::Save);
    }

    /**
     * POST /setup/features/save writes the Features step: each feature's switch and its other
     * settings that the step shows, the same settings its Settings page writes. A switch that posts
     * nothing is off, and a setting the step leaves out keeps its value.
     */
    public function saveFeatures(Request $request): Response
    {
        // Each key is read through getInputParam(), because PHP turns the dots of a multipart
        // form's field names into underscores, and it finds the key either way.
        $posted = [];
        foreach (Feature::cases() as $feature) {
            foreach ($feature->setupSettings() as $setting) {
                $posted[$setting->key] = $request->getInputParam($setting->key);
            }
        }
        // A switch is on after the save when it posted "1", as the step reads it, so a switch that
        // shapes the top bar and differs from how it stands now changes the pages the bar shows or
        // what it counts. Each switch is compared, because one of the wrong episode guard's two
        // switches changes what Metadata Matches counts even while the other keeps the guard on.
        $switched = array_filter(
            array_merge(...array_map(static fn(Feature $feature): array => $feature->switches(), Feature::shapingTheTopBar())),
            fn(FeatureSetting $switch): bool => (($posted[$switch->key] ?? null) === '1') !== $this->featureSwitches->isSwitchOn($switch),
        );
        $saved = $this->featuresStep->save($posted)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($saved)], 422);
        }
        if ($switched === []) {
            return Response::json(['ok' => true]);
        }
        // A switch that changed changes which pages the top bar shows. Every open page's bar follows
        // through Mercure, and this tab's through the body event its save raises, with Mercure or without.
        $this->topbarPages->changed();

        return Response::json(['ok' => true])->withHeader('HX-Trigger', TopbarPagesNotifier::EVENT);
    }

    /**
     * POST /setup/safety/scan-requests stores Scan Requests at This App's Changes on one media
     * server, which the Safety step asks for each server it names once Read and Write is picked.
     */
    public function saveScanRequests(Request $request): Response
    {
        $saved = $this->safetyStep->saveScanRequests(trim($request->getStringInput('id')))->log($this->resultHandler, __METHOD__);

        return $saved->isFailure()
            ? Response::json(['ok' => false, 'error' => ReaderMessage::of($saved)], 400)
            : Response::json(['ok' => true]);
    }

    /**
     * Closes the session before an app is asked to call back. PHP holds the session file while
     * it waits, so every other request of this browser would wait with it.
     */
    private function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /**
     * The address each app calls: its own field when the step shows one per app, else `$appAddress`,
     * which is Tabularr Address as the request posted it or as the save resolved it.
     *
     * @return array<string, string> connection id => address
     */
    private function postedAddresses(Request $request, string $appAddress): array
    {
        $shared = trim($appAddress);
        $split = $request->getStringInput('split_addresses') === '1';
        $perApp = Cast::toStringKeyedArray($request->getBodyParam('app_address_for', []));
        $addresses = [];
        foreach (Cast::toTrimmedNonEmptyStringList($request->getBodyParam('app_ids', [])) as $id) {
            $own = trim(Cast::toString($perApp[$id] ?? ''));
            $addresses[$id] = $split && $own !== '' ? $own : $shared;
        }

        return $addresses;
    }

    /**
     * What the Automation step draws, read from the schedules, the triggers, and the apps.
     *
     * @return array{schedules: array<string, mixed>, triggers: array<string, mixed>, webhookRun: SetupWebhookRun|null}
     */
    private function automationView(Request $request, bool $firstRun): array
    {
        $browserAddress = $this->plainHttpVisitor->browserAddress($request);

        return [
            'schedules'  => $this->setupSchedules->view(),
            'triggers'   => $this->setupTriggers->view($browserAddress, $firstRun),
            'webhookRun' => $this->lastWebhookRun(),
        ];
    }

    /**
     * The theme cards Welcome draws, each checked when it is the stored theme.
     *
     * @return list<array{value: string, label: string, desc: string, checked: bool}>
     */
    private function themeChoices(): array
    {
        $stored = $this->config->settingString('general.theme');
        $known = $this->themeDiscovery->discover();
        $choices = [];
        foreach (self::THEMES as $value => $desc) {
            if (!isset($known[$value])) {
                continue;
            }
            $choices[] = ['value' => $value, 'label' => $known[$value], 'desc' => $desc, 'checked' => $value === $stored];
        }

        return $choices;
    }
}
