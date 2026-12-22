<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Auth\ApiTokenRepository;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Controllers\TriggerController;
use App\Web\Http\Request;
use App\Web\Templating\ViewRenderer;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Pins the Triggers page against the real container: a wizard save reaches the store, and the
 * page names the trigger while no token plaintext reaches the page or the logs.
 */
final class TriggerControllerCoverageTest extends SettingsControllerFixture
{
    private const string TOKEN = 'tbr_01234567' . 'private-trigger-secret';

    public function testASavedTriggerIsListedWithoutItsTokenPlaintext(): void
    {
        $tokenId = $this->tokenId();
        $this->replace(ViewRenderer::class, $this->realRenderer);
        $controller = $this->service(TriggerController::class);

        [$status, $payload] = $this->jsonResponse($controller->create(new Request('POST', '/ui/settings/triggers', body: [
            'name' => 'Sonarr imports', 'source' => 'sonarr', 'task_key' => TaskKeys::of(CleanSubtitleFiles::class),
            'preset_ids' => [], 'token_id' => $tokenId,
        ])));
        self::assertSame(201, $status);
        self::assertIsArray($payload);
        $triggers = $this->service(TriggerRepository::class)->listAll();
        self::assertTrue($triggers->isSuccess());
        self::assertSame(['Sonarr imports'], array_map(static fn($trigger): string => $trigger->name, $triggers->getValue() ?? []));

        $response = $controller->index(new Request('GET', '/settings/triggers'));
        self::assertSame([200, true, true, false], [
            $response->getStatusCode(),
            str_contains($response->getBody(), 'Sonarr imports'),
            str_contains($response->getBody(), 'Clean Subtitle Files'),
            str_contains($response->getBody() . $this->logs(), substr(self::TOKEN, 12)),
        ]);
    }

    /** The task list of the trigger wizard finds a task by a search term its name does not hold, as Run Task does. */
    public function testTheWizardsTaskListCarriesEachTasksSearchTerms(): void
    {
        $this->replace(ViewRenderer::class, $this->realRenderer);

        $body = $this->service(TriggerController::class)->index(new Request('GET', '/settings/triggers'))->getBody();

        // The task combobox's options carry the words as keywords, in the page's JSON, HTML-escaped.
        self::assertStringContainsString('keywords&quot;:&quot;OCR Tesseract SUP bitmap', $body);
    }

    public function testThePageDegradesWhenTheTriggerTableIsGone(): void
    {
        $this->db->exec('DROP TABLE trigger_task_presets');
        $this->db->exec('DROP TABLE triggers');
        $this->replace(ViewRenderer::class, $this->realRenderer);

        $response = $this->service(TriggerController::class)->index(new Request('GET', '/settings/triggers'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('callout--danger', $response->getBody());
    }

    private function tokenId(): int
    {
        $created = $this->service(ApiTokenRepository::class)->create('Sonarr', self::TOKEN, ['triggers:fire'], [], null);
        self::assertTrue($created->isSuccess());

        return (int) $created->getValue();
    }
}
