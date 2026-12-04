<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Extensions\ExtensionGroupUsageFinder;
use App\Library\Extensions\OpeningRules\OpeningChoice;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Library\Extensions\OpeningRules\OpeningRule;
use App\Library\Extensions\OpeningRules\OpeningRulesService;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\OpeningRuleText;
use App\Web\Templating\ViewRenderer;

/**
 * Default Apps: what opening a file does, by extension group.
 *
 * {@see resolved()} is what the page's own JS fetches once to resolve a file's extension
 * against, on any page with file rows. {@see openingRulesPartial()} is the settings card on
 * Settings, Desktop, and the other four are its changes. Each reads the whole current list,
 * applies one change, and hands the result to {@see OpeningRulesService::saveRules()}, which
 * takes a whole list because an order has no partial update. A change answers with the card
 * drawn again. A refusal answers with JSON, and the card and the dialog keep what they show.
 */
final class OpeningRulesController
{
    public function __construct(
        private readonly OpeningRulesService      $openingRulesService,
        private readonly ExtensionGroupService     $extensionGroupService,
        private readonly ExtensionGroupUsageFinder $usageFinder,
        private readonly ViewRenderer              $viewRenderer,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface           $logger,
    ) {}

    /** GET /ui/opening-rules */
    public function resolved(Request $request): Response
    {
        return ApiResponder::ok(['rows' => $this->rowPayloads($this->openingRulesService->resolvedRows())]);
    }

    /** GET /partials/settings/opening-rules */
    public function openingRulesPartial(Request $request): Response
    {
        return Response::html($this->renderOpeningRulesPartial());
    }

    /** POST /ui/settings/opening-rules */
    public function create(Request $request): Response
    {
        $group = trim($request->getStringInput('group'));
        if ($group === '') {
            return $this->errorResponse('A rule needs a group of files.', 422, 'invalid_argument');
        }

        $choiceResult = $this->choiceFromRequest($request);
        if ($choiceResult->isFailure()) {
            return $this->errorResponse(ReaderMessage::of($choiceResult), 422, 'invalid_argument');
        }

        $rules = $this->openingRulesService->getRules();
        $newRule = new OpeningRule(self::newRuleId(), $group, $choiceResult->getValue());

        // Inserted right before "Everything Else", which must stay last.
        $withoutLast = $rules === [] ? [] : array_slice($rules, 0, -1);
        $lastRule = $rules === [] ? [] : array_slice($rules, -1);

        return $this->saveAndRespond(array_merge($withoutLast, [$newRule], $lastRule), $request);
    }

    /** PUT /ui/settings/opening-rules/{id} */
    public function update(Request $request): Response
    {
        $id = $request->getStringRoute('id');
        $group = trim($request->getStringInput('group'));

        $choiceResult = $this->choiceFromRequest($request);
        if ($choiceResult->isFailure()) {
            return $this->errorResponse(ReaderMessage::of($choiceResult), 422, 'invalid_argument');
        }
        $choice = $choiceResult->getValue();

        $found = false;
        $updated = [];
        foreach ($this->openingRulesService->getRules() as $rule) {
            if ($rule->id !== $id) {
                $updated[] = $rule;
                continue;
            }
            $found = true;
            // "Everything Else" has no group picker; only its choice can change.
            $updated[] = new OpeningRule($id, $rule->isEverythingElse() ? $rule->group : $group, $choice);
        }
        if (!$found) {
            return $this->errorResponse('Rule "' . $id . '" was not found.', 404, 'not_found');
        }

        return $this->saveAndRespond($updated, $request);
    }

    /** DELETE /ui/settings/opening-rules/{id} */
    public function delete(Request $request): Response
    {
        $id = $request->getStringRoute('id');
        $rules = $this->openingRulesService->getRules();

        $target = null;
        foreach ($rules as $rule) {
            if ($rule->id === $id) {
                $target = $rule;
                break;
            }
        }
        if ($target === null) {
            return $this->errorResponse('Rule "' . $id . '" was not found.', 404, 'not_found');
        }
        if ($target->isEverythingElse()) {
            return $this->errorResponse('"Everything Else" cannot be deleted.', 422, 'invalid_argument');
        }

        $updated = array_values(array_filter($rules, static fn(OpeningRule $rule): bool => $rule->id !== $id));

        return $this->saveAndRespond($updated, $request);
    }

    /** POST /ui/settings/opening-rules/reorder */
    public function reorder(Request $request): Response
    {
        $requested = $request->getBodyParam('order', []);
        if (!is_array($requested)) {
            return $this->errorResponse('order must be a list of rule IDs.', 422, 'invalid_argument');
        }
        $order = array_map(static fn(mixed $id): string => Cast::toString($id), $requested);

        $rules = $this->openingRulesService->getRules();
        $byId = [];
        foreach ($rules as $rule) {
            $byId[$rule->id] = $rule;
        }

        // "Everything Else" always stays last, whatever the request sent, since the drag
        // handle for it is disabled on the page and nothing here should trust the client to
        // have kept it there.
        $reordered = [];
        foreach ($order as $id) {
            if (isset($byId[$id]) && !$byId[$id]->isEverythingElse()) {
                $reordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        // A rule the request left out keeps its relative place at the end, rather than
        // disappearing.
        foreach ($rules as $rule) {
            if (isset($byId[$rule->id]) && !$rule->isEverythingElse()) {
                $reordered[] = $rule;
            }
        }
        foreach ($rules as $rule) {
            if ($rule->isEverythingElse()) {
                $reordered[] = $rule;
            }
        }

        return $this->saveAndRespond($reordered, $request);
    }

    /** @return Result<OpeningChoice> */
    private function choiceFromRequest(Request $request): Result
    {
        $kindRaw = $request->getStringInput('kind');
        $kind = OpeningChoiceKind::tryFrom($kindRaw);
        if ($kind === null) {
            return Result::invalidArgumentFailure('Unknown choice "' . $kindRaw . '".');
        }

        $fallbackRaw = $request->getStringInputOrNull('browser_fallback');
        $fallback = null;
        if ($fallbackRaw !== null && $fallbackRaw !== '') {
            $fallback = OpeningChoiceKind::tryFrom($fallbackRaw);
            if ($fallback === null) {
                return Result::invalidArgumentFailure('Unknown browser fallback "' . $fallbackRaw . '".');
            }
        }

        return OpeningChoice::validated($kind, trim($request->getStringInput('user_app_name')), $fallback);
    }

    /** @param list<OpeningRule> $rules */
    private function saveAndRespond(array $rules, Request $request): Response
    {
        $result = $this->openingRulesService->saveRules($rules)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->errorResponse(ReaderMessage::of($result), 422, 'invalid_argument');
        }

        if ($request->wantsJson()) {
            return ApiResponder::ok(['rows' => $this->rowPayloads($this->openingRulesService->resolvedRows())]);
        }

        return Response::html($this->renderOpeningRulesPartial());
    }

    private function errorResponse(string $message, int $status, string $code): Response
    {
        $this->logger->log($status >= 500 ? LogLevel::Warning : LogLevel::Notice, $message, LogCategory::forClass(self::class));

        return ApiResponder::error($message, $status, $code);
    }

    private function renderOpeningRulesPartial(): string
    {
        $groups = [];
        foreach ($this->extensionGroupService->getMergedGroups() as $name => $extensions) {
            $groups[] = [
                'name'       => $name,
                'title'      => OpeningRuleText::groupTitle($name),
                'extensions' => $extensions,
                'usedBy'     => $this->usageFinder->describeUsage($name),
            ];
        }

        return $this->viewRenderer->render('partials/opening-rules-settings.php', [
            'rows'   => $this->openingRulesService->resolvedRows(),
            'groups' => $groups,
        ]);
    }

    /**
     * @param list<array{rule: OpeningRule, extensions: list<string>, ...}> $rows
     * @return list<array<string, mixed>>
     */
    private function rowPayloads(array $rows): array
    {
        return array_map(static function (array $row): array {
            return [
                'id'              => $row['rule']->id,
                'group'           => $row['rule']->group,
                'everything_else' => $row['rule']->isEverythingElse(),
                'extensions'      => $row['extensions'],
                'choice'          => $row['rule']->choice->toArray(),
            ];
        }, $rows);
    }

    private static function newRuleId(): string
    {
        return bin2hex(random_bytes(6));
    }
}
