<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Services;

use App\Auth\ApiToken;
use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Connections\Registry\Connection;
use App\Core\AppAddress;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\MediaManager\MediaManagerWebhookSetup;
use App\MediaManager\MediaManagerWebhookSetups;
use App\MediaManager\Models\MediaManagerWebhook;
use App\MediaManager\Models\MediaManagerWebhookCheck;
use App\MediaManager\Models\MediaManagerWebhookReach;
use App\MediaManager\Models\MediaManagerWebhookSaveFailure;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Config\Icon;
use App\Web\Controllers\TriggerController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\OrDivider;
use App\Web\Setup\AddressCheckCode;
use App\Web\Setup\SetupTriggers;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The trigger wizard's Set up step for a Sonarr trigger, on a disposable install: the check of
 * whether Sonarr reaches Tabularr, the webhook Tabularr adds for the trigger, and its removal when the
 * trigger is deleted. A fake Sonarr holds the webhooks, so nothing leaves the test.
 */
final class MediaManagerTriggerWebhookTest extends SettingsControllerFixture
{
    use AssertsResults;

    /** The address this browser opened Tabularr at, which the fake request's Host header names. */
    private const string BROWSER = 'http://192.168.1.10:7676';

    /**
     * The webhooks each fake Sonarr holds, by connection id, each by its id, name, and URL.
     *
     * @var array<string, list<array{id: int, name: string, url: string}>>
     */
    public array $held = [];

    /** @var array<string, string> the token each webhook a fake Sonarr holds sends, by its name */
    public array $tokens = [];

    /** @var array<string, bool> whether each webhook a fake Sonarr holds checks On Rename, by its name */
    public array $renames = [];

    /** @var list<string> every token Tabularr handed a fake Sonarr to save, whether or not the save went through */
    public array $sentTokens = [];

    /** @var list<string> the addresses the fake Sonarrs reach Tabularr at */
    public array $reachable = [self::BROWSER];

    /** @var list<string> the addresses where a server answers that is not Tabularr */
    public array $refusing = [];

    /** @var list<string> the addresses where a server answers every request with a success, so the app's test passes there but never reaches this Tabularr */
    public array $answeringEverything = [];

    /** Whether the fake Sonarrs answer Tabularr at all. */
    public bool $answering = true;

    private int $nextId = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useConnections(['sonarr' => 'Sonarr']);
        $this->replace(MediaManagerWebhookSetups::class, new MediaManagerWebhookSetups(['sonarr' => $this->fakeSonarr()]));
    }

    /** Without Tabularr Address the trigger's address is the browser's, and with it the address set there. */
    public function testTheAddressIsTabularrAddressWhenSetElseTheBrowsers(): void
    {
        $id = $this->trigger('Imports');

        self::assertSame(self::BROWSER, $this->check($id)['address']);
        self::assertStringContainsString('data-app-address="' . self::BROWSER . '"', $this->page());

        $this->setAppAddress('https://tabularr.example.test/');
        $this->reachable = ['https://tabularr.example.test'];

        self::assertSame('https://tabularr.example.test', $this->check($id)['address']);
        self::assertStringContainsString('data-app-address="https://tabularr.example.test"', $this->page());
    }

    /** An app that reached Tabularr answers one short line. */
    public function testAReachIsOneShortLine(): void
    {
        $answer = $this->check($this->trigger('Imports'));

        self::assertSame([['id' => 'sonarr', 'name' => 'Sonarr', 'added' => false, 'reached' => true, 'line' => 'Sonarr reached Tabularr at http://192.168.1.10:7676.']], $answer['apps']);
    }

    /**
     * An app that got no answer, or reached a server that is not Tabularr, answers an error that
     * names what it got and Tabularr Address as the fix, and Check Again finds the address once it is set.
     */
    public function testAnAppThatCannotReachTheAddressNamesWhatItGotAndTheFix(): void
    {
        $id = $this->trigger('Imports');
        $this->reachable = [];

        $unreached = $this->check($id);
        self::assertSame('Sonarr tried http://192.168.1.10:7676 and got no answer, so it cannot reach Tabularr there.', $unreached['apps'][0]['line']);
        self::assertSame(NameMark::fromStars('Set *Tabularr Address* on ') . SettingsPath::General->value . ' to an address that Sonarr can reach.', $unreached['line']);
        $this->refusing = [self::BROWSER];
        self::assertSame(
            'Sonarr tried http://192.168.1.10:7676 and reached a server that did not answer as Tabularr, so it cannot reach Tabularr there.',
            $this->check($id)['apps'][0]['line'],
        );

        $this->setAppAddress('http://172.17.0.1:7676');
        $this->reachable = ['http://172.17.0.1:7676'];
        $reached = $this->check($id);
        self::assertSame('Sonarr reached Tabularr at http://172.17.0.1:7676.', $reached['apps'][0]['line']);
        self::assertSame('', $reached['line']);
    }

    /** An app that does not answer Tabularr says so, and the rest of the step still answers. */
    public function testAnAppThatDoesNotAnswerSaysSo(): void
    {
        $this->answering = false;

        $answer = $this->check($this->trigger('Imports'));

        self::assertFalse($answer['apps'][0]['reached']);
        self::assertSame('Tabularr could not ask Sonarr to send its test message, because it did not answer.', $answer['apps'][0]['line']);
    }

    /** With no connection of the trigger's app, the step says that Tabularr cannot check. */
    public function testWithNoConnectionTabularrSaysItCannotCheck(): void
    {
        $this->useConnections([]);

        $answer = $this->check($this->trigger('Imports'));

        self::assertSame([], $answer['apps']);
        self::assertSame('Tabularr cannot check whether Sonarr reaches it at http://192.168.1.10:7676, because no Sonarr connection is set up on the ' . SettingsPath::Connections->value . ' page.', $answer['line']);
        self::assertStringContainsString('Connect Sonarr on the <span class="option-name">' . SettingsPath::Connections->value . '</span> page, and Tabularr can add this webhook to Sonarr itself.', $this->page());
    }

    /** Each connection is checked and named, and the step offers a check box for each, all checked. */
    public function testSeveralConnectionsAreEachCheckedAndNamed(): void
    {
        $this->useConnections(['sonarr' => 'Sonarr', 'sonarr4k' => 'Sonarr 4K']);

        $answer = $this->check($this->trigger('Imports'));
        $page = $this->page();

        self::assertSame(['Sonarr', 'Sonarr 4K'], array_column($answer['apps'], 'name'));
        self::assertSame(['Sonarr reached Tabularr at http://192.168.1.10:7676.', 'Sonarr 4K reached Tabularr at http://192.168.1.10:7676.'], array_column($answer['apps'], 'line'));
        self::assertStringContainsString('<input type="checkbox" value="sonarr" data-wizard-app-connection checked> <bdi>Sonarr</bdi><span', $page);
        self::assertStringContainsString('<input type="checkbox" value="sonarr4k" data-wizard-app-connection checked> <bdi>Sonarr 4K</bdi><span', $page);
        self::assertStringContainsString('>Add to Sonarr</button>', $page);
    }

    /**
     * Add to Sonarr carries the wizard's wand before its words, a divider says that the steps under
     * it are the other way, and the confirmation that takes the place of both once the webhook is
     * added waits hidden.
     */
    public function testTheAddButtonCarriesTheWandAndTheDividerNamesTheManualWay(): void
    {
        $page = $this->page();

        self::assertStringContainsString('data-wizard-app-connections="sonarr">' . Icon::AddWebhookToApp->html('button-icon') . 'Add to Sonarr</button>', $page);
        self::assertSame('fa-wand-magic-sparkles', Icon::AddWebhookToApp->glyph());
        self::assertMatchesRegularExpression('~Add to Sonarr</button>\s*</div>\s*' . preg_quote(OrDivider::html(label: 'Or Set It Up Manually'), '~') . '~', $page);
        self::assertMatchesRegularExpression('~<div class="wizard-added" id="wizard-webhook-added" role="status" hidden>~', $page);
        self::assertStringContainsString('<div id="wizard-webhook-manual">', $page);
    }

    /**
     * Several connections that cannot reach the address each get one short line, and the fix is
     * said once after them and names each of them.
     */
    public function testSeveralUnreachedConnectionsShareOneFix(): void
    {
        $this->useConnections(['sonarr' => 'Sonarr', 'sonarr4k' => 'Sonarr 4K']);
        $this->reachable = [];
        $id = $this->trigger('Imports');

        $checked = $this->check($id);
        $added = $this->addAnswer($id, ['sonarr', 'sonarr4k']);

        self::assertSame([
            'Sonarr tried http://192.168.1.10:7676 and got no answer, so it cannot reach Tabularr there.',
            'Sonarr 4K tried http://192.168.1.10:7676 and got no answer, so it cannot reach Tabularr there.',
        ], array_column($checked['apps'], 'line'));
        self::assertSame(NameMark::fromStars('Set *Tabularr Address* on ') . SettingsPath::General->value . ' to an address that Sonarr and Sonarr 4K can reach.', $checked['line']);
        self::assertSame([
            'Sonarr tried http://192.168.1.10:7676 and got no answer, so Tabularr sent it no token and added no webhook.',
            'Sonarr 4K tried http://192.168.1.10:7676 and got no answer, so Tabularr sent it no token and added no webhook.',
        ], array_column($added['apps'], 'line'));
        self::assertSame(NameMark::fromStars('Set *Tabularr Address* on ') . SettingsPath::General->value . ' to an address that Sonarr and Sonarr 4K can reach.', $added['line']);
    }

    /**
     * Add writes the trigger's own webhook with its token beside the webhook Setup added, which
     * keeps its name and its address, and the step shows it as added when it opens again.
     */
    public function testAddWritesTheTriggersOwnWebhookBesideSetups(): void
    {
        $setupUrl = self::BROWSER . '/hooks/triggers/' . str_repeat('a', 32) . '/sonarr-library-scan';
        $this->held['sonarr'] = [['id' => 1, 'name' => SetupTriggers::WEBHOOK_NAME, 'url' => $setupUrl]];
        $id = $this->trigger('Imports');
        $trigger = $this->service(TriggerRepository::class)->getById($id)->getValue();

        $added = $this->add($id, ['sonarr']);

        self::assertSame([['id' => 'sonarr', 'name' => 'Sonarr', 'added' => true, 'line' => 'Added the webhook "Tabularr: Imports" in Sonarr, and Sonarr reached Tabularr at http://192.168.1.10:7676.']], $added);
        self::assertSame(['Tabularr', 'Tabularr: Imports'], array_column($this->held['sonarr'], 'name'));
        self::assertSame($setupUrl, $this->held['sonarr'][0]['url']);
        self::assertSame(self::BROWSER . '/hooks/triggers/' . $trigger->uid . '/imports', $this->held['sonarr'][1]['url']);
        self::assertSame($this->tokenOf($id), $this->tokens['Tabularr: Imports']);
        self::assertTrue($this->check($id)['apps'][0]['added']);
        $logs = $this->logs();
        self::assertStringNotContainsString($trigger->uid, $logs, 'the log never holds the trigger URL');
        self::assertStringNotContainsString($this->tokenOf($id), $logs, 'nor the token');
    }

    /**
     * An add the app refuses because it cannot reach the address says so in one short line, in
     * place of the app's own reason, which goes to the log, and says the fix once after it.
     */
    public function testAnAddTheAppCannotReachNamesTheFixAndWritesNothing(): void
    {
        $id = $this->trigger('Imports');
        $this->reachable = [];

        $added = $this->addAnswer($id, ['sonarr']);

        self::assertFalse($added['apps'][0]['added']);
        self::assertSame('Sonarr tried http://192.168.1.10:7676 and got no answer, so Tabularr sent it no token and added no webhook.', $added['apps'][0]['line']);
        self::assertSame([], $this->sentTokens, 'no token left Tabularr');
        self::assertSame(NameMark::fromStars('Set *Tabularr Address* on ') . SettingsPath::General->value . ' to an address that Sonarr can reach.', $added['line']);
        self::assertSame([], $this->held['sonarr'] ?? []);
    }

    /**
     * An address where a server answers that is not this Tabularr never receives the trigger's
     * token, because the app's own test of the webhook would carry it there: the add asks the app
     * to send its test with the check code first and hands over the token only when Tabularr
     * answered that test.
     */
    public function testAnAddSendsTheTokenOnlyToAnAddressTheCheckCodeProved(): void
    {
        $id = $this->trigger('Imports');
        $this->refusing = [self::BROWSER];

        $added = $this->addAnswer($id, ['sonarr']);

        self::assertSame([], $this->sentTokens, 'no token left Tabularr');
        self::assertFalse($added['apps'][0]['added']);
        self::assertSame(
            'Sonarr tried http://192.168.1.10:7676 and reached a server that did not answer as Tabularr, so Tabularr sent it no token and added no webhook.',
            $added['apps'][0]['line'],
        );
        self::assertSame(NameMark::fromStars('Set *Tabularr Address* on ') . SettingsPath::General->value . ' to an address that Sonarr can reach.', $added['line']);
        self::assertSame([], $this->held['sonarr'] ?? []);

        $this->refusing = [];
        $this->add($id, ['sonarr']);
        self::assertSame([$this->tokenOf($id)], $this->sentTokens, 'a proved address gets the token');
    }

    /**
     * A server that answers every request with a success passes the app's own test, so only a test
     * that this install's hook received proves the address, and the token never goes to such a server.
     */
    public function testAnAddressWhereEveryRequestSucceedsGetsNoToken(): void
    {
        $id = $this->trigger('Imports');
        $this->answeringEverything = [self::BROWSER];

        self::assertFalse($this->check($id)['apps'][0]['reached'], 'the check step does not call it Tabularr');
        $added = $this->addAnswer($id, ['sonarr']);

        self::assertSame([], $this->sentTokens, 'no token left Tabularr');
        self::assertFalse($added['apps'][0]['added']);
        self::assertStringContainsString('reached a server that did not answer as Tabularr, so Tabularr sent it no token', $added['apps'][0]['line']);
    }

    /**
     * A webhook of that name that another trigger or a person added is never written over, and the
     * answer says which it is and what to rename.
     */
    public function testAWebhookOfThatNameThatIsNotThisTriggersIsNotOverwritten(): void
    {
        $id = $this->trigger('Imports');
        $this->held['sonarr'] = [['id' => 1, 'name' => 'Tabularr: Imports', 'url' => 'http://10.0.0.5:7676/hooks/triggers/' . str_repeat('b', 32) . '/imports']];

        self::assertSame(
            'Sonarr already holds a webhook named "Tabularr: Imports" for another trigger, which calls Tabularr at http://10.0.0.5:7676, so Tabularr changed nothing. Rename this trigger, or remove that webhook in Sonarr, then try again.',
            $this->add($id, ['sonarr'])[0]['line'],
        );
        $this->held['sonarr'] = [['id' => 1, 'name' => 'tabularr: imports', 'url' => 'https://notify.example.test/inbox']];
        self::assertSame(
            'Sonarr already holds a webhook named "tabularr: imports" that Tabularr did not add, which calls https://notify.example.test, so Tabularr changed nothing. Rename this trigger, or rename or remove that webhook in Sonarr, then try again.',
            $this->add($id, ['sonarr'])[0]['line'],
        );
        self::assertSame('https://notify.example.test/inbox', $this->held['sonarr'][0]['url']);
        self::assertCount(1, $this->held['sonarr']);
    }

    /**
     * A trigger's webhook is named after the trigger without the app's name, which the app shows
     * anyway, and only a trigger that starts a library scan checks On Rename.
     */
    public function testATaskTriggersWebhookLeavesOutTheAppsNameAndOnRename(): void
    {
        $task = $this->trigger('Sonarr: Clean Subtitle Files', TaskKeys::of(CleanSubtitleFiles::class));
        $scan = $this->trigger('Imports');

        $added = $this->add($task, ['sonarr']);
        $this->add($scan, ['sonarr']);

        self::assertSame('Added the webhook "Tabularr: Clean Subtitle Files" in Sonarr, and Sonarr reached Tabularr at http://192.168.1.10:7676.', $added[0]['line']);
        self::assertSame(['Tabularr: Clean Subtitle Files', 'Tabularr: Imports'], array_column($this->held['sonarr'], 'name'));
        self::assertSame(['Tabularr: Clean Subtitle Files' => false, 'Tabularr: Imports' => true], $this->renames);
        self::assertTrue($this->check($task)['apps'][0]['added']);
        self::assertSame('Tabularr: Clean Subtitle Files', $this->check($task)['webhook']);
    }

    /**
     * A webhook added under the earlier name, which carried the app's name, moves to the shorter
     * name on the next add, so the trigger keeps one webhook.
     */
    public function testAnAddMovesTheWebhookOfTheEarlierNameToTheShorterName(): void
    {
        $id = $this->trigger('Sonarr: Clean Subtitle Files', TaskKeys::of(CleanSubtitleFiles::class));
        $trigger = $this->service(TriggerRepository::class)->getById($id)->getValue();
        $this->held['sonarr'] = [['id' => 1, 'name' => 'Tabularr: Sonarr: Clean Subtitle Files', 'url' => self::BROWSER . '/hooks/triggers/' . $trigger->uid . '/sonarr-clean-subtitle-files']];

        $this->add($id, ['sonarr']);

        self::assertSame(['Tabularr: Clean Subtitle Files'], array_column($this->held['sonarr'], 'name'));
    }

    /** A renamed trigger's add replaces its webhook under the old name, so the trigger is called once. */
    public function testARenamedTriggerKeepsOneWebhook(): void
    {
        $id = $this->trigger('Imports');
        $this->add($id, ['sonarr']);
        $trigger = $this->service(TriggerRepository::class)->getById($id)->getValue();
        self::assertSucceeded($this->service(TriggerRepository::class)->update($id, 'New Imports', $trigger->source, $trigger->taskKey, [], $trigger->tokenId));

        $this->add($id, ['sonarr']);

        self::assertSame(['Tabularr: New Imports'], array_column($this->held['sonarr'], 'name'));
    }

    /** Deleting a trigger removes the webhook Tabularr added for it, says so, and keeps every other webhook. */
    public function testDeletingATriggerRemovesItsWebhook(): void
    {
        $other = ['id' => 1, 'name' => 'Discord Relay', 'url' => 'https://relay.example.test/hook'];
        $this->held['sonarr'] = [$other];
        $id = $this->trigger('Imports');
        $this->add($id, ['sonarr']);

        [$status, $body] = $this->jsonResponse($this->controller()->delete($this->request('/ui/settings/triggers/' . $id . '/delete', $id)));

        self::assertSame(200, $status);
        self::assertSame([['line' => 'Removed the webhook "Tabularr: Imports" from Sonarr.', 'error' => false]], $this->data($body)['webhooks']);
        self::assertSame([$other], $this->held['sonarr']);
        self::assertTrue($this->service(TriggerRepository::class)->getById($id)->isFileNotFoundFailure());
    }

    /** A trigger deleted while its app is stopped is still deleted, and the answer says where to remove the webhook. */
    public function testDeletingWhileTheAppIsStoppedStillDeletesTheTriggerAndSaysWhere(): void
    {
        $id = $this->trigger('Imports');
        $this->add($id, ['sonarr']);
        $this->answering = false;

        [$status, $body] = $this->jsonResponse($this->controller()->delete($this->request('/ui/settings/triggers/' . $id . '/delete', $id)));

        self::assertSame(200, $status);
        self::assertSame(
            [['line' => 'Sonarr did not answer, so if Tabularr added the webhook "Tabularr: Imports" to Sonarr for this trigger, it is still there. Remove it in Sonarr under ' . SettingsPath::of('Settings', 'Connect') . '.', 'error' => true]],
            $this->data($body)['webhooks'],
        );
        self::assertCount(1, $this->held['sonarr']);
        self::assertTrue($this->service(TriggerRepository::class)->getById($id)->isFileNotFoundFailure());
    }

    /**
     * A webhook a person renamed in Sonarr still calls the deleted trigger, so the delete leaves it,
     * because only a webhook under a name Tabularr gives is Tabularr's to remove, and the answer
     * names it and says where to remove it.
     */
    public function testDeletingNamesAWebhookThatStillCallsTheTriggerUnderAnotherName(): void
    {
        $id = $this->trigger('Imports');
        $this->add($id, ['sonarr']);
        $this->held['sonarr'][0]['name'] = 'Imports to Tabularr';

        [$status, $body] = $this->jsonResponse($this->controller()->delete($this->request('/ui/settings/triggers/' . $id . '/delete', $id)));

        self::assertSame(200, $status);
        self::assertSame(
            [['line' => 'The webhook "Imports to Tabularr" in Sonarr still calls the deleted trigger, but Tabularr did not remove it, because Tabularr did not give it that name. Remove it in Sonarr under ' . SettingsPath::of('Settings', 'Connect') . '.', 'error' => true]],
            $this->data($body)['webhooks'],
        );
        self::assertCount(1, $this->held['sonarr']);
    }

    /**
     * A connection that is turned off is asked nothing, so the delete's answer names it and says
     * where to remove a webhook it may still hold.
     */
    public function testDeletingNamesAConnectionThatIsTurnedOff(): void
    {
        $this->useConnections(['sonarr' => 'Sonarr', 'sonarr4k' => 'Sonarr 4K']);
        $id = $this->trigger('Imports');
        $this->add($id, ['sonarr', 'sonarr4k']);
        $this->useConnections(['sonarr' => 'Sonarr', 'sonarr4k' => 'Sonarr 4K'], ['sonarr4k']);

        [$status, $body] = $this->jsonResponse($this->controller()->delete($this->request('/ui/settings/triggers/' . $id . '/delete', $id)));

        self::assertSame(200, $status);
        self::assertSame([
            ['line' => 'Removed the webhook "Tabularr: Imports" from Sonarr.', 'error' => false],
            ['line' => 'Sonarr 4K is turned off, so Tabularr did not ask it. If Sonarr 4K holds the webhook "Tabularr: Imports" for this trigger, remove it in Sonarr 4K under ' . SettingsPath::of('Settings', 'Connect') . '.', 'error' => true],
        ], $this->data($body)['webhooks']);
        self::assertCount(1, $this->held['sonarr4k']);
    }

    /** A trigger of a source whose webhook Tabularr does not write gets no check and no add. */
    public function testATriggerOfAnotherSourceIsRefused(): void
    {
        $token = self::assertSucceeded($this->service(ApiTokenService::class)->mint('Script', [ApiTokenService::SCOPE_TRIGGERS_FIRE]));
        $id = Cast::toInt(self::assertSucceeded($this->service(TriggerRepository::class)->create('Script', 'script', $this->scanKey(), [], $token['model']->id, true)));

        [$status, $body] = $this->jsonResponse($this->controller()->checkAppWebhook($this->request('/ui/settings/triggers/' . $id . '/app-webhook/check', $id)));

        self::assertSame(400, $status);
        self::assertSame('Tabularr can add a webhook for a trigger of Sonarr, Radarr, or Lidarr only.', Cast::toStringKeyedArray($this->arrayValue($body)['error'] ?? [])['message'] ?? null);
    }

    /**
     * @param array<string, string> $connections connection id => name, each a Sonarr
     * @param list<string> $off the ids of the connections that are turned off
     */
    private function useConnections(array $connections, array $off = []): void
    {
        $this->changeConfig(static function (array $document) use ($connections, $off): array {
            $document['connections'] = [];
            foreach ($connections as $id => $name) {
                $document['connections'][] = ['id' => $id, 'name' => $name, 'type' => 'sonarr', 'enabled' => !in_array($id, $off, true),
                    'address' => $id . '.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'];
            }

            return $document;
        });
    }

    private function trigger(string $name, ?string $taskKey = null): int
    {
        $token = self::assertSucceeded($this->service(ApiTokenService::class)->mint($name, [ApiTokenService::SCOPE_TRIGGERS_FIRE]));

        return Cast::toInt(self::assertSucceeded($this->service(TriggerRepository::class)->create($name, 'sonarr', $taskKey ?? $this->scanKey(), [], $token['model']->id, true)));
    }

    private function scanKey(): string
    {
        return $this->service(TaskRegistry::class)->scanKeyFor('scan');
    }

    private function tokenOf(int $triggerId): string
    {
        $trigger = $this->service(TriggerRepository::class)->getById($triggerId)->getValue();

        $token = self::assertSucceeded($this->service(ApiTokenRepository::class)->findById((int) $trigger->tokenId));
        self::assertInstanceOf(ApiToken::class, $token);

        return $token->token;
    }

    private function setAppAddress(string $address): void
    {
        $this->changeConfig(static function (array $document) use ($address): array {
            $global = Cast::toStringKeyedArray($document['global_config'] ?? []);
            $global[AppAddress::KEY] = $address;
            $document['global_config'] = $global;

            return $document;
        });
    }

    /**
     * The `data` of a JSON answer.
     *
     * @return array<string, mixed>
     */
    private function data(mixed $body): array
    {
        return Cast::toStringKeyedArray($this->arrayValue($body)['data'] ?? []);
    }

    private function controller(): TriggerController
    {
        return $this->service(TriggerController::class);
    }

    /** @param array<string, mixed> $body */
    private function request(string $path, int $id, array $body = []): Request
    {
        return new Request('POST', $path, [], ['host' => '192.168.1.10:7676'], $body, ['id' => (string) $id]);
    }

    /** @return array{address: string, webhook: string, apps: list<array{id: string, name: string, added: bool, reached: bool, line: string}>, line: string} */
    private function check(int $id): array
    {
        [$status, $body] = $this->jsonResponse($this->controller()->checkAppWebhook($this->request('/ui/settings/triggers/' . $id . '/app-webhook/check', $id)));
        self::assertSame(200, $status, (string) json_encode($body));

        /** @var array{address: string, webhook: string, apps: list<array{id: string, name: string, added: bool, reached: bool, line: string}>, line: string} */
        return $this->arrayValue($body)['data'];
    }

    /**
     * @param list<string> $connections
     * @return list<array{id: string, name: string, added: bool, line: string}>
     * @phpstan-impure
     */
    private function add(int $id, array $connections): array
    {
        return $this->addAnswer($id, $connections)['apps'];
    }

    /**
     * The whole answer of an add: a line for each connection, and the fix said once after them.
     *
     * @param list<string> $connections
     * @return array{apps: list<array{id: string, name: string, added: bool, line: string}>, line: string}
     */
    private function addAnswer(int $id, array $connections): array
    {
        [$status, $body] = $this->jsonResponse($this->controller()->addAppWebhook($this->request('/ui/settings/triggers/' . $id . '/app-webhook', $id, ['connections' => $connections])));
        self::assertSame(200, $status, (string) json_encode($body));

        /** @var array{apps: list<array{id: string, name: string, added: bool, line: string}>, line: string} */
        return $this->arrayValue($body)['data'];
    }

    /** The Triggers page as this browser opens it. */
    private function page(): string
    {
        $response = $this->controller()->index(new Request('GET', '/settings/triggers', [], ['host' => '192.168.1.10:7676']));
        self::assertInstanceOf(Response::class, $response);

        return $this->realRenderer->render('pages/settings/triggers.php', Cast::toStringKeyedArray($this->rendered['pages/settings/triggers.php']));
    }

    /** Whether the fake Sonarr reaches Tabularr at the start of `$url`. */
    public function reaches(string $url): bool
    {
        return array_any($this->reachable, static fn(string $address): bool => str_starts_with($url, $address . '/'));
    }

    /** Whether a server that answers every request with a success, and is not Tabularr, answers at the start of `$url`. */
    public function answersEverything(string $url): bool
    {
        return array_any($this->answeringEverything, static fn(string $address): bool => str_starts_with($url, $address . '/'));
    }

    /** Hands the check's code to this install's hook, as the app's test does when it reaches Tabularr, and answers what the app then reports. */
    public function hookReceives(MediaManagerWebhook $webhook): MediaManagerWebhookReach
    {
        return $this->service(AddressCheckCode::class)->accept($webhook->token) ? MediaManagerWebhookReach::Reached : MediaManagerWebhookReach::Refused;
    }

    /** Whether a server that is not Tabularr answers at the start of `$url`. */
    public function refuses(string $url): bool
    {
        return array_any($this->refusing, static fn(string $address): bool => str_starts_with($url, $address . '/'));
    }

    /** @return Result<never> */
    public static function unanswered(Connection $connection, string $doing): Result
    {
        return Result::dependencyFailure(sprintf('Tabularr could not ask %s to %s, because it did not answer.', $connection->name, $doing), LogLevel::Notice);
    }

    /** Adds or updates the webhook of that name in the fake Sonarr. */
    public function save(Connection $connection, MediaManagerWebhook $webhook): bool
    {
        foreach ($this->held[$connection->id] ?? [] as $index => $existing) {
            if (strcasecmp($existing['name'], $webhook->name) === 0) {
                $this->held[$connection->id][$index] = ['id' => $existing['id'], 'name' => $webhook->name, 'url' => $webhook->url];
                $this->tokens[$webhook->name] = $webhook->token;
                $this->renames[$webhook->name] = $webhook->renames;

                return false;
            }
        }
        $this->held[$connection->id][] = ['id' => $this->nextId++, 'name' => $webhook->name, 'url' => $webhook->url];
        $this->tokens[$webhook->name] = $webhook->token;
        $this->renames[$webhook->name] = $webhook->renames;

        return true;
    }

    public function drop(Connection $connection, int $id): void
    {
        $this->held[$connection->id] = array_values(array_filter($this->held[$connection->id] ?? [], static fn(array $webhook): bool => $webhook['id'] !== $id));
    }

    private function fakeSonarr(): MediaManagerWebhookSetup
    {
        return new class ($this) implements MediaManagerWebhookSetup {
            public function __construct(private readonly MediaManagerTriggerWebhookTest $test) {}

            public function types(): array
            {
                return ['sonarr'];
            }

            public function checkedEvents(string $type): array
            {
                return ['On File Import', 'On File Upgrade', 'On Rename'];
            }

            public function check(Connection $connection, MediaManagerWebhook $webhook): Result
            {
                if (!$this->test->answering) {
                    return MediaManagerTriggerWebhookTest::unanswered($connection, 'send its test message');
                }
                $reach = match (true) {
                    $this->test->refuses($webhook->url) => MediaManagerWebhookReach::Refused,
                    $this->test->answersEverything($webhook->url) => MediaManagerWebhookReach::Reached,
                    $this->test->reaches($webhook->url) => $this->test->hookReceives($webhook),
                    default => MediaManagerWebhookReach::NoAnswer,
                };

                return Result::successWithObject(new MediaManagerWebhookCheck($reach));
            }

            public function install(Connection $connection, MediaManagerWebhook $webhook): Result
            {
                $this->test->sentTokens[] = $webhook->token;
                if (!$this->test->answering) {
                    return MediaManagerTriggerWebhookTest::unanswered($connection, 'save the webhook');
                }
                if (!$this->test->reaches($webhook->url)) {
                    $address = substr($webhook->url, 0, (int) strpos($webhook->url, '/hooks/'));

                    return Result::invalidArgumentFailure($connection->name . ' saved no webhook, because its test got no answer from ' . $address . ': Connection refused (' . substr($address, 7) . ')', LogLevel::Notice)
                        ->withFailureReason(MediaManagerWebhookSaveFailure::TestFailed);
                }
                $this->test->save($connection, $webhook);

                return Result::success('Saved.');
            }

            public function installedUrl(Connection $connection, string $name): Result
            {
                return Result::successWithString('', 'Not asked here.', LogLevel::Debug);
            }

            public function webhooks(Connection $connection): Result
            {
                return $this->test->answering
                    ? Result::successWithArray($this->test->held[$connection->id] ?? [], 'Listed.', LogLevel::Debug)
                    : MediaManagerTriggerWebhookTest::unanswered($connection, 'list its connections');
            }

            public function remove(Connection $connection, int $id, string $name): Result
            {
                if (!$this->test->answering) {
                    return MediaManagerTriggerWebhookTest::unanswered($connection, 'remove the webhook "' . $name . '"');
                }
                $this->test->drop($connection, $id);

                return Result::success('Removed.');
            }
        };
    }
}
