<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TagPaneIsland;
use App\Web\Repositories\StarterRuleRepository;
use App\Web\Services\StarterRuleInstaller;
use App\Web\Templating\ViewRenderer;

/**
 * The starter Auto Tagging rules: the list a person picks from, adding one to the Auto Tagging
 * pane switched off, and filling the rule dialog from one.
 */
final readonly class TitleTagStarterController
{
    /**
     * The header naming the rule a starter added, which the page reads once the pane settles to
     * open the rule's preview dialog. An event would fire on the Add button, which the closed
     * dialog removed.
     */
    public const string ADDED_HEADER = 'X-Ttag-Starter-Rule';

    public function __construct(
        private StarterRuleRepository $starters,
        private StarterRuleInstaller $installer,
        private TagPaneIsland $pane,
        private ViewRenderer $viewRenderer,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * GET /partials/tags/rules/starters
     *
     * The picker, or for a JSON request the starters' ids, names, and categories, which the rule
     * dialog's Start From lists.
     */
    public function list(Request $request): Response
    {
        $starters = $this->starters->listStarters()->log($this->resultHandler, __METHOD__);
        if ($request->wantsJson()) {
            return $starters->isFailure()
                ? Response::json(['ok' => false, 'error' => ReaderMessage::of($starters)], 422)
                : Response::json(['ok' => true, 'data' => array_map(
                    static fn(array $starter): array => ['id' => $starter['id'], 'name' => $starter['name'], 'category' => $starter['category']],
                    $starters->getValue(),
                )]);
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/rule-starters.php', [
            'starters' => $starters->isSuccess() ? $starters->getValue() : [],
            'error' => $starters->isFailure() ? ReaderMessage::of($starters) : '',
        ]));
    }

    /**
     * POST /ui/tags/rules/starters/add
     *
     * Adds the starter as a rule that is off and answers the Auto Tagging pane. The page then
     * opens the new rule's preview dialog.
     */
    public function add(Request $request): Response
    {
        $added = $this->installer->addRule($request->getStringInput('id'))->log($this->resultHandler, __METHOD__);
        if ($added->isFailure()) {
            return $this->pane->answer($request, 'The starter rule was not added. ' . ReaderMessage::of($added), true);
        }
        $rule = $added->getValue();

        return $this->pane->answer($request, sprintf('%s is added and off, so it tags no title until you turn it on. Preview in its menu shows the titles it would tag.', $rule->name), true)
            ->withHeader(self::ADDED_HEADER, (string) $rule->id);
    }

    /**
     * POST /ui/tags/rules/starters/fields
     *
     * A starter's fields for the rule dialog, making its tag when the library has none by that
     * name, so the dialog can pick it.
     */
    public function fields(Request $request): Response
    {
        $fields = $this->installer->fields($request->getStringInput('id'))->log($this->resultHandler, __METHOD__);

        return $fields->isFailure()
            ? Response::json(['ok' => false, 'error' => ReaderMessage::of($fields)], 422)
            : Response::json(['ok' => true, 'data' => $fields->getValue()]);
    }
}
