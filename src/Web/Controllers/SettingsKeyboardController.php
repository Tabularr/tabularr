<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\CommandKey;
use App\Web\Config\KeyboardChord;
use App\Web\Config\KeyboardKeyClaims;
use App\Web\Config\KeyboardShortcut;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Services\KeyboardShortcuts\KeyboardShortcutBindings;
use App\Web\Templating\ViewRenderer;

/**
 * Settings → Keyboard: the page listing every command and its keys, the check the capture
 * popover runs on a pressed key, and the save each change makes at once. It also draws the
 * list of the shortcuts dialog `?` opens on every page.
 *
 * A save answers with the whole list rather than one row, because binding a key another
 * command holds changes that command's row too. docs/KEYBOARD_SHORTCUTS.md, "Rebinding".
 */
final class SettingsKeyboardController
{
    public function __construct(
        private readonly KeyboardShortcutBindings $bindings,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercureSettings $mercureSettings,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    public function index(Request $request): Response
    {
        $content = $this->viewRenderer->render('pages/settings/keyboard.php', [
            'bindings' => $this->bindings->effective(),
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Keyboard Settings',
            'activeNav'   => 'keyboard',
            'contentHtml' => $content,
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    /** GET /partials/shortcut-help: the list the shortcuts dialog shows, with the keys as saved. */
    public function help(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/shortcut-help.php', [
            'bindings' => $this->bindings->effective(),
        ]));
    }

    /**
     * GET /settings/keyboard/check: what binding a pressed key to a command would do.
     *
     * The capture popover shows the answer before Save, so a refused key never reaches the
     * save, and a key another command holds is named before it moves.
     */
    public function check(Request $request): Response
    {
        $command = KeyboardShortcut::tryFrom($request->getStringQuery('command'));
        if ($command === null) {
            $this->logger->notice('check unknown command', LogCategory::forClass(self::class));
            return ApiResponder::error('Unknown command', 400, 'validation_error', ['field' => 'command']);
        }

        $chord = KeyboardChord::normalize($request->getStringQuery('chord'));
        if ($chord === null) {
            return Response::json(['ok' => true, 'chord' => '', 'keys' => [], 'refusal' => 'That key cannot be bound.', 'warning' => null, 'moves' => null]);
        }

        $commandKey = CommandKey::current();
        $holders = $this->bindings->holders($command, $chord);
        $moves = $holders === [] ? null : KeyboardChord::display($chord, $commandKey) . ' runs '
            . implode(' and ', array_map(static fn(KeyboardShortcut $holder): string => $holder->label(), $holders))
            . '. Saving moves it to ' . $command->label() . '.';

        return Response::json([
            'ok'      => true,
            'chord'   => $chord,
            'keys'    => KeyboardChord::keys($chord, $commandKey),
            'refusal' => KeyboardKeyClaims::refusal($chord, $command->surface(), $commandKey),
            'warning' => KeyboardKeyClaims::warning($chord, $commandKey),
            'moves'   => $moves,
        ]);
    }

    /**
     * POST /settings/keyboard/bindings: one change, saved at once, answered with the list.
     *
     * `change` is `assign` with a `chord`, `unbind`, `reset`, or `reset-all`, and every change
     * but the last names its `command`.
     */
    public function save(Request $request): Response
    {
        $change = $request->getStringInput('change');
        $command = KeyboardShortcut::tryFrom($request->getStringInput('command'));
        $result = match (true) {
            $change === 'reset-all' => $this->bindings->resetAll(),
            $command === null => null,
            $change === 'assign' => $this->bindings->assign($command, $request->getStringInput('chord')),
            $change === 'unbind' => $this->bindings->unbind($command),
            $change === 'reset' => $this->bindings->reset($command),
            default => null,
        };
        if (!$result instanceof Result) {
            $this->logger->notice('save refused change=' . $change, LogCategory::forClass(self::class));
            return ApiResponder::error('Unknown change', 400, 'validation_error', ['field' => 'change']);
        }

        $result->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $result->isInvalidArgumentFailure()
                ? ApiResponder::error(ReaderMessage::of($result), 422, 'validation_error', ['field' => 'chord'])
                : ApiResponder::error(ReaderMessage::of($result), 500, 'save_failed');
        }

        return Response::html($this->viewRenderer->render('partials/settings/keyboard/shortcuts.php', [
            'bindings' => $result->getValue(),
        ]));
    }
}
