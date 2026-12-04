<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Registry\LibraryRegistry;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetExporter;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\Library\TitleTags\TagSets\TagSetImporter;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Presenters\TagPaneIsland;
use App\Web\Presenters\TagSetPlanWords;

/**
 * The Tag Sets view of the Title Tags page: what a set adds before anything is saved, adding it,
 * and writing one of the tags and rules here.
 *
 * Every set passes {@see TagSetFileReader} on its way in, before any of it is shown and once more
 * when it is added. Adding sends nothing to an app.
 */
final readonly class TitleTagSetController
{
    /** The header naming the rules an import added, whose previews the Auto Tagging pane opens. */
    public const string ADDED_HEADER = TitleTagStarterController::ADDED_HEADER;

    public function __construct(
        private IncludedTagSets $included,
        private TagSetFileReader $reader,
        private TagSetImporter $importer,
        private TagSetExporter $exporter,
        private TitleTagRuleRepository $ruleRepository,
        private TagPaneIsland $pane,
        private MercurePublisher $mercurePublisher,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
        private LibraryRegistry $libraryRegistry,
    ) {}

    /**
     * POST /ui/tags/sets/preview, with `source` as `included` and its `id`, or `file` and the text in
     * `set_json`.
     *
     * A set the reader refuses answers its reason and no plan, so the page can say why.
     */
    public function preview(Request $request): Response
    {
        $source = $request->getStringInput('source');
        $id = trim($request->getStringInput('id'));
        $read = match ($source) {
            'included' => $this->includedFile($id),
            'file' => Result::successWithArray(['entry' => ['name' => ''], 'json' => $request->getStringInput('set_json')], 'A pasted tag set.'),
            default => Result::invalidArgumentFailure('Choose where the tag set comes from.'),
        };
        if ($read->isFailure()) {
            $message = ReaderMessage::of($read->log($this->resultHandler, __METHOD__));
            $this->logger->notice(sprintf('tag set preview refused error="%s"', $message), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => $message], 422);
        }
        ['entry' => $entry, 'json' => $json] = $read->getValue();
        $said = ['source' => $source, 'entry' => $entry, 'json' => $json, 'refused' => '', 'made_with' => '', 'maker' => '', 'plan' => null];
        $set = $this->reader->read($json)->log($this->resultHandler, __METHOD__);
        if ($set->isFailure()) {
            return Response::json(['ok' => true, 'data' => ['refused' => ReaderMessage::of($set)] + $said]);
        }
        $plan = $this->importer->plan($set->getValue())->log($this->resultHandler, __METHOD__);
        if ($plan->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($plan)], 500);
        }

        return Response::json(['ok' => true, 'data' => [
            'made_with' => $set->getValue()->maker?->sentence() ?? '',
            'maker' => $set->getValue()->maker?->label() ?? '',
            'plan' => TagSetPlanWords::of($plan->getValue(), LibraryVocabulary::of($this->libraryRegistry)),
        ] + $said]);
    }

    /**
     * POST /ui/tags/sets/import, with the set's text in `set_json` and the choice for each taken
     * name in `choices_json`.
     *
     * It answers with the Auto Tagging pane, whose rows open the previews of the rules it added.
     */
    public function import(Request $request): Response
    {
        $set = $this->reader->read($request->getStringInput('set_json'))->log($this->resultHandler, __METHOD__);
        if ($set->isFailure()) {
            return $this->refuse(ReaderMessage::of($set));
        }
        $added = $this->importer->apply($set->getValue(), self::choices($request->getStringInput('choices_json')))->log($this->resultHandler, __METHOD__);
        if ($added->isFailure()) {
            return $this->refuse(ReaderMessage::of($added));
        }
        $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())->log($this->resultHandler, __METHOD__);
        $ruleIds = $added->getValue()->ruleIds;
        $answer = $this->pane->answer($request, $added->getValue()->sentence(), true);

        return $ruleIds === [] ? $answer : $answer->withHeader(self::ADDED_HEADER, implode(',', $ruleIds));
    }

    /**
     * GET /ui/tags/sets/export, with the set's `name`, and the `tag_ids` and `rule_ids` it holds,
     * each joined by commas. `download=1` hands out the file alone.
     */
    public function export(Request $request): Response
    {
        $ids = static fn(string $key): array => Cast::toUniquePositiveIntListFromScalarOrArray(explode(',', $request->getStringQuery($key)));
        $exported = $this->exporter->export($request->getStringQuery('name'), $ids('tag_ids'), $ids('rule_ids'))->log($this->resultHandler, __METHOD__);
        if ($exported->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($exported)], 422);
        }
        ['file' => $file, 'notes' => $notes] = $exported->getValue();
        if (!$request->getBoolQuery('download')) {
            return Response::json(['ok' => true, 'data' => ['file' => $file, 'notes' => $notes]]);
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($file['name'])), '-');

        return Response::json($file)->withHeader('Content-Disposition', 'attachment; filename="tag-set-' . ($slug === '' ? 'export' : $slug) . '.json"');
    }

    /** GET /ui/tags/sets/rules: the rules Export Tag Set offers, each with the ids of the tags it gives. */
    public function rules(Request $request): Response
    {
        $rules = $this->ruleRepository->listRules()->log($this->resultHandler, __METHOD__);
        if ($rules->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($rules)], 500);
        }
        $listed = array_map(static fn(TitleTagRule $rule): array => ['id' => $rule->id, 'name' => $rule->name, 'tag_ids' => $rule->tagIds], $rules->getValue());
        usort($listed, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return Response::json(['ok' => true, 'data' => $listed]);
    }

    /** @return Result<array{entry: array<string, mixed>, json: string}> */
    private function includedFile(string $id): Result
    {
        $found = $this->included->find($id);
        if ($found->isFailure()) {
            return $found;
        }
        $set = $found->getValue();
        if ($set === null) {
            return Result::invalidArgumentFailure('That tag set is not in this version of Tabularr.');
        }

        return Result::successWithArray([
            'entry' => ['id' => $set['id'], 'name' => $set['name'], 'category' => $set['category'], 'description' => $set['description']],
            'json' => TagSetFile::json($set['set']),
        ], 'An included tag set.');
    }

    /**
     * The choice for each taken name, by the key of the set's tag. Anything else in the text is left out.
     *
     * @return array<string, array{choice: string, label?: string}>
     */
    private static function choices(string $json): array
    {
        $choices = [];
        foreach (RequestJson::decodeArrayOrEmpty($json) as $key => $choice) {
            $choice = Cast::toStringKeyedArray($choice);
            $kind = Cast::toString($choice['choice'] ?? '');
            if (!is_string($key) || !in_array($kind, [TagSetImporter::USE_YOURS, TagSetImporter::RENAME], true)) {
                continue;
            }
            $choices[$key] = $kind === TagSetImporter::RENAME ? ['choice' => $kind, 'label' => Cast::toString($choice['label'] ?? '')] : ['choice' => $kind];
        }

        return $choices;
    }

    private function refuse(string $message): Response
    {
        $this->logger->notice(sprintf('tag set import refused error="%s"', $message), LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => $message], 422);
    }
}
