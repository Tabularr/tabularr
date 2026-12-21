<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Realtime\Mercure\MercurePublisher;
use App\Web\Controllers\MetadataChoicesController;
use App\Web\Http\Request;
use App\Web\Presenters\MetadataChoicesChanges;
use App\Web\Presenters\OptionName;
use App\Web\Security\CsrfService;
use App\Web\Services\MetadataChoiceEditor;
use App\Web\Services\MetadataChoiceSaved;
use App\Web\Services\TitleModalArt;
use App\Web\ValueCatalogs\CountryCatalog;
use App\Web\ValueCatalogs\LanguageCatalog;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;
use Tests\Support\Web\ReadsTriggerRows;

/** What the dialog's routes read and answer. */
final class MetadataChoicesControllerTest extends TestCase
{
    use ReadsTriggerRows;

    /** @var list<array{ids: list<int>, patch: MetadataChoicePatch}> */
    private array $asked = [];

    public function testASaveReadsTheTouchedFieldsAndSaysWhatItDid(): void
    {
        $response = $this->controller()->save(new Request('POST', '/x', body: [
            'title_ids' => '3,4,3,x', 'first_source' => 'themoviedb', 'language' => '', 'certification_country' => 'keep',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([3, 4], $this->asked[0]['ids']);
        $patch = $this->asked[0]['patch'];
        self::assertSame([MetadataChoicePart::FirstSource, MetadataChoicePart::Language], $patch->parts, 'No Change sets nothing.');
        self::assertSame(['themoviedb', null], [$patch->firstSource?->value, $patch->providerLanguage]);
        self::assertSame(['artwork' => true, 'message' => 'Saved.', 'warns' => false, 'titleIds' => [3, 4]], self::triggerDetail($response, 'metadataChoicesSaved', ['titleIds']));
        self::assertSame(
            '{"metadataChoicesSaved":{"artwork":true,"message":"Saved.","warns":false},"titleTagsChanged":{"catalog_changed":false}}',
            $response->getHeaders()['HX-Trigger-After-Swap'] ?? '',
            'The header names no title, so it is one size for any selection.',
        );
        self::assertSame(['metadataChoicesSaved' => ['titleIds' => [3, 4]], 'titleTagsChanged' => ['media_title_ids' => [3, 4]]], json_decode($response->getBody(), true));
    }

    public function testAnEpisodeOrderOfASelectionIsReadAsItIsPosted(): void
    {
        $this->controller()->save(new Request('POST', '/x', body: ['title_ids' => '3,4', 'first_source' => 'keep', 'episode_order' => 'absolute']));
        $this->controller()->save(new Request('POST', '/x', body: ['title_ids' => '3,4', 'episode_order' => '']));

        self::assertSame([MetadataChoicePart::EpisodeOrder], $this->asked[0]['patch']->parts);
        self::assertSame('absolute', $this->asked[0]['patch']->episodeOrder);
        self::assertNull($this->asked[1]['patch']->episodeOrder);
    }

    /**
     * The dialog shows one series' order and opens its card on Episode Matching, where the order is
     * changed, so an order posted for one title is refused before the editor is asked anything, in a
     * preview and in a save, and a post that leaves the order out goes on.
     */
    public function testAnEpisodeOrderOfOneTitleIsRefused(): void
    {
        $this->controller()->save(new Request('POST', '/x', body: ['title_ids' => '3', 'language' => 'es-MX', 'episode_order' => 'keep']));
        self::assertSame([MetadataChoicePart::Language], $this->asked[0]['patch']->parts);

        foreach (['themoviedb|alternate:g1', 'absolute', ''] as $order) {
            foreach (['changes', 'save'] as $route) {
                $answer = $this->controller()->{$route}(new Request('POST', '/x', body: ['title_ids' => '3,3', 'episode_order' => $order]));
                self::assertSame(400, $answer->getStatusCode(), $route . ' of ' . $order);
                self::assertStringContainsString(OptionName::marked(MetadataChoicesController::ONE_ORDER_REFUSED), $answer->getBody());
            }
        }
        self::assertCount(1, $this->asked, 'No refused post reached the editor.');
    }

    public function testUseOriginalTitleIsYesNoOrTheDefault(): void
    {
        foreach (['yes', 'no', ''] as $posted) {
            $this->controller()->save(new Request('POST', '/x', body: ['title_ids' => '3', 'original_title' => $posted]));
        }

        self::assertSame([true, false, null], array_map(static fn(array $asked): ?bool => $asked['patch']->useOriginalTitle, $this->asked));
        self::assertSame([MetadataChoicePart::OriginalTitle], $this->asked[2]['patch']->parts);
    }

    /** @param array<string, string> $fields */
    #[DataProvider('refused')]
    public function testAValueNoFieldOffersIsRefused(array $fields): void
    {
        $response = $this->controller()->save(new Request('POST', '/x', body: ['title_ids' => '3'] + $fields));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->asked);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function refused(): iterable
    {
        yield 'source' => [['first_source' => 'nobody']];
        yield 'language' => [['language' => 'Not a language']];
        yield 'country' => [['certification_country' => 'XX9']];
        yield 'original title' => [['original_title' => 'maybe']];
    }

    public function testAPreviewDrawsItsLinesAndAFailureItsReason(): void
    {
        $answer = $this->controller()->changes(new Request('POST', '/x', body: ['title_ids' => '3', 'language' => 'es-MX']));
        self::assertStringContainsString('<li>The title stays.</li>', $answer->getBody());
        self::assertSame('es-MX', $this->asked[0]['patch']->providerLanguage);

        $refused = $this->controller(Result::invalidArgumentFailure('None of the selected titles is in the library.', LogLevel::Notice))->changes(new Request('POST', '/x', body: ['title_ids' => '']));
        self::assertSame(400, $refused->getStatusCode());
        self::assertStringContainsString('None of the selected titles is in the library.', $refused->getBody());
    }

    /** @param Result<MetadataChoicesChanges>|null $changes */
    private function controller(?Result $changes = null): MetadataChoicesController
    {
        $logger = self::createStub(LoggerInterface::class);
        $editor = self::createStub(MetadataChoiceEditor::class);
        $editor->method('changes')->willReturnCallback(function (array $ids, MetadataChoicePatch $patch) use ($changes): Result {
            $this->note($ids, $patch);

            return $changes ?? Result::successWithObject(new MetadataChoicesChanges(['The title stays.']));
        });
        $editor->method('save')->willReturnCallback(function (array $ids, MetadataChoicePatch $patch): Result {
            $this->note($ids, $patch);

            return Result::successWithObject(new MetadataChoiceSaved([3, 4], true, 'Saved.', false));
        });
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(Result::success('Published.'));

        return new MetadataChoicesController(
            $editor,
            new ProviderLocaleCatalog(new LanguageCatalog(new LanguageUtils()), new CountryCatalog()),
            self::createStub(CsrfService::class),
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $mercure,
            new ResultHandler($logger),
            self::createStub(TitleModalArt::class),
            $logger,
        );
    }

    /** @param array<mixed> $ids */
    private function note(array $ids, MetadataChoicePatch $patch): void
    {
        $this->asked[] = ['ids' => array_values(array_filter($ids, is_int(...))), 'patch' => $patch];
    }
}
