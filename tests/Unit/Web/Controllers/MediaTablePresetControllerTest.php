<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Services\MediaTablePresetService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Covers column, filter and style preset save, duplicate, delete, export and templates.
 *
 * Every mutation requires CSRF validation. Every id-taking endpoint rejects an empty id
 * before it calls {@see MediaTablePresetService}.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaTablePresetControllerTest extends TestCase
{
    private MediaTablePresetService&MockObject $service;
    private CsrfService&Stub $csrf;

    protected function setUp(): void
    {
        $this->service = $this->createMock(MediaTablePresetService::class);
        $this->csrf = self::createStub(CsrfService::class);
    }

    private function controller(): MediaTablePresetController
    {
        return new MediaTablePresetController(
            $this->service,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
    }

    /** @param array<string, mixed> $body */
    private function post(array $body = []): Request
    {
        return new Request('POST', '/ui/media/presets', [], [], $body, []);
    }

    /** @param array<string, mixed> $query */
    private function get(array $query = []): Request
    {
        return new Request('GET', '/ui/media/presets/templates', $query, [], [], []);
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** A preset save that met a database error says so and keeps SQLite's text in the log. */
    public function testADatabaseErrorIsOneSentenceInTheAnswer(): void
    {
        $this->service->method('saveColumnPreset')->willReturn(Result::databaseFailure('executeWrite failed (1): no such column: secret'));

        $response = $this->controller()->saveColumnPreset($this->post(['name' => 'Wide']));

        self::assertSame(ReaderMessage::DATABASE_ERROR, $this->error($response));
    }

    private function error(Response $response): string
    {
        $error = $this->body($response)['error'] ?? null;
        self::assertIsString($error);
        return $error;
    }

    // CSRF gate. Every mutation, before the service is touched

    // missing preset_id. The id-taking verbs

    public function testDuplicateColumnPresetRejectsAMissingPresetId(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->expects(self::never())->method('duplicateColumnPreset');

        // Whitespace-only must trim to empty and be rejected.
        $response = $this->controller()->duplicateColumnPreset($this->post(['preset_id' => '   ']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Missing preset_id', $this->body($response)['error']);
    }

    public function testDeleteStylePresetRejectsAMissingPresetId(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->expects(self::never())->method('deleteStylePreset');

        $response = $this->controller()->deleteStylePreset($this->post([]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Missing preset_id', $this->body($response)['error']);
    }

    public function testExportColumnPresetRejectsAMissingPresetId(): void
    {
        // Export has no CSRF gate (read-only); the id guard is its only door.
        $this->service->expects(self::never())->method('exportColumnPreset');

        $response = $this->controller()->exportColumnPreset($this->post([]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Missing preset_id', $this->body($response)['error']);
    }

    // service delegation. Failure surfaces as 400, success carries data

    public function testSaveColumnPresetSurfacesAServiceFailure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->method('saveColumnPreset')->willReturn(Result::commandFailure('name taken'));

        $response = $this->controller()->saveColumnPreset($this->post(['name' => 'Dup']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('name taken', $this->body($response)['error']);
    }

    public function testSaveColumnPresetReturnsTheServiceData(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->method('saveColumnPreset')->willReturn(
            Result::successWithArray(['saved_preset_id' => 'col-9', 'presets' => [['id' => 'col-9']]]),
        );

        $response = $this->controller()->saveColumnPreset($this->post(['name' => 'Wide']));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->body($response);
        self::assertTrue($body['ok']);
        self::assertIsArray($body['data']);
        self::assertSame('col-9', $body['data']['saved_preset_id']);
    }

    public function testDeleteColumnPresetPassesTheTrimmedIdToTheService(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // The controller must trim before delegating. Assert the exact argument.
        $this->service->expects(self::once())->method('deleteColumnPreset')
            ->with('col-3')
            ->willReturn(Result::successWithArray(['presets' => []]));

        $response = $this->controller()->deleteColumnPreset($this->post(['preset_id' => '  col-3  ']));

        self::assertSame(200, $response->getStatusCode());
    }

    // listPresetTemplates. A GET with its own type whitelist, 500 on failure

    /** @return array<string, array{string, bool}> */
    public static function hiddenInputs(): array
    {
        return ['hide' => ['1', true], 'show' => ['0', false]];
    }

    #[DataProvider('hiddenInputs')]
    public function testSetFilterPresetHiddenPassesTheIdAndTheFlag(string $input, bool $expected): void
    {
        $this->service->expects(self::once())->method('setFilterPresetHidden')->with('p1', $expected)
            ->willReturn(Result::successWithArray(['presets' => []], 'ok'));

        $response = $this->controller()->setFilterPresetHidden($this->post(['preset_id' => ' p1 ', 'hidden' => $input]));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testListPresetTemplatesRejectsAMissingType(): void
    {
        $response = $this->controller()->listPresetTemplates($this->get([]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Missing type', $this->error($response));
    }

    public function testListPresetTemplatesRejectsAnUnknownType(): void
    {
        $response = $this->controller()->listPresetTemplates($this->get(['type' => 'layout']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Invalid type', $this->error($response));
    }

    public function testListPresetTemplatesSurfacesAServiceFailureAs500(): void
    {
        // Unlike the mutation verbs (400), a template read failure is a 500.
        $this->service->method('listPresetTemplates')->willReturn(Result::commandFailure('disk gone'));

        $response = $this->controller()->listPresetTemplates($this->get(['type' => 'column']));

        self::assertSame(500, $response->getStatusCode());
    }

    public function testListPresetTemplatesReturnsTheTemplates(): void
    {
        $this->service->method('listPresetTemplates')->willReturn(
            Result::successWithArray([['id' => 't1', 'name' => 'Default', 'preset_type' => 'column', 'config' => []]]),
        );

        $response = $this->controller()->listPresetTemplates($this->get(['type' => 'column']));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->body($response);
        self::assertTrue($body['ok']);
        self::assertIsArray($body['data']);
        self::assertCount(1, $body['data']);
    }
    // The JSON envelope, on every endpoint

    /** @return array<string, array{string}> */
    public static function csrfGuardedVerbs(): array
    {
        $verbs = [
            'saveColumnPreset', 'duplicateColumnPreset', 'deleteColumnPreset', 'setColumnPresetHidden',
            'saveFilterPreset', 'duplicateFilterPreset', 'deleteFilterPreset', 'setFilterPresetHidden',
            'saveStylePreset', 'duplicateStylePreset', 'deleteStylePreset', 'setStylePresetHidden',
            'saveRenamePreset', 'deleteRenamePreset',
        ];

        $cases = [];
        foreach ($verbs as $verb) {
            $cases[$verb] = [$verb];
        }

        return $cases;
    }

    /**
     * The id-taking verbs each refuse a blank preset_id with the same envelope, before the
     * service is consulted. An empty id reaching the repository is a delete with no WHERE
     * clause's worth of intent behind it.
     */
    #[DataProvider('presetIdTakingVerbs')]
    public function testABlankPresetIdIsAWellFormedFailureEnvelope(string $method, string $requestKind): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->expects(self::never())->method(self::anything());

        $request = $requestKind === 'get' ? $this->get(['preset_id' => '   ']) : $this->post(['preset_id' => '   ']);
        $response = $this->call($method, $request);

        self::assertSame(400, $response->getStatusCode(), $method);
        $body = $this->body($response);
        self::assertFalse($body['ok'] ?? null, $method . ' must report ok=false');
        self::assertSame('Missing preset_id', $body['error'] ?? null, $method);
    }

    /** @return array<string, array{string, string}> */
    public static function presetIdTakingVerbs(): array
    {
        return [
            'duplicate column' => ['duplicateColumnPreset', 'post'],
            'delete column'    => ['deleteColumnPreset', 'post'],
            'hide column' => ['setColumnPresetHidden', 'post'],
            'duplicate filter' => ['duplicateFilterPreset', 'post'],
            'delete filter'    => ['deleteFilterPreset', 'post'],
            'hide filter' => ['setFilterPresetHidden', 'post'],
            'duplicate style'  => ['duplicateStylePreset', 'post'],
            'delete style'     => ['deleteStylePreset', 'post'],
            'hide style' => ['setStylePresetHidden', 'post'],
            'delete rename'    => ['deleteRenamePreset', 'post'],
            'export column'    => ['exportColumnPreset', 'get'],
            'export filter'    => ['exportFilterPreset', 'get'],
        ];
    }

    /**
     * A service failure is reported as a failure envelope carrying the service's OWN
     * message. The dialogs show it verbatim, and a swallowed one leaves "something went
     * wrong" as the whole account of a refused write.
     */
    #[DataProvider('serviceBackedVerbs')]
    public function testAServiceFailureIsAWellFormedFailureEnvelopeCarryingItsMessage(
        string $method,
        string $serviceMethod,
        string $requestKind,
    ): void {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->method($serviceMethod)->willReturn(Result::runtimeFailure('the service said no'));

        $request = $requestKind === 'get' ? $this->get(['preset_id' => 'p1']) : $this->post(['preset_id' => 'p1']);
        $response = $this->call($method, $request);

        self::assertSame(400, $response->getStatusCode(), $method);
        $body = $this->body($response);
        self::assertFalse($body['ok'] ?? null, $method . ' must report ok=false');
        self::assertSame('the service said no', $body['error'] ?? null, $method);
    }

    /**
     * …and a success is a well-formed SUCCESS envelope: `ok` true, the service's value
     * under `data`, and no `error` key at all. A stray one would have the dialog show an
     * error beside a write that landed.
     */
    #[DataProvider('serviceBackedVerbs')]
    public function testAServiceSuccessIsAWellFormedSuccessEnvelope(
        string $method,
        string $serviceMethod,
        string $requestKind,
    ): void {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->service->method($serviceMethod)->willReturn(Result::successWithArray(['from' => $serviceMethod], 'ok'));

        $request = $requestKind === 'get' ? $this->get(['preset_id' => 'p1']) : $this->post(['preset_id' => 'p1']);
        $response = $this->call($method, $request);

        self::assertSame(200, $response->getStatusCode(), $method);
        $body = $this->body($response);
        self::assertTrue($body['ok'] ?? null, $method . ' must report ok=true');
        self::assertSame(['from' => $serviceMethod], $body['data'] ?? null, $method . ' must carry the service value');
        self::assertArrayNotHasKey('error', $body, $method . ' must carry no error');
    }

    /** @return array<string, array{string, string, string}> */
    public static function serviceBackedVerbs(): array
    {
        return [
            'save column'      => ['saveColumnPreset', 'saveColumnPreset', 'post'],
            'duplicate column' => ['duplicateColumnPreset', 'duplicateColumnPreset', 'post'],
            'delete column'    => ['deleteColumnPreset', 'deleteColumnPreset', 'post'],
            'hide column' => ['setColumnPresetHidden', 'setColumnPresetHidden', 'post'],
            'save filter'      => ['saveFilterPreset', 'saveFilterPreset', 'post'],
            'duplicate filter' => ['duplicateFilterPreset', 'duplicateFilterPreset', 'post'],
            'delete filter'    => ['deleteFilterPreset', 'deleteFilterPreset', 'post'],
            'hide filter' => ['setFilterPresetHidden', 'setFilterPresetHidden', 'post'],
            'save style'       => ['saveStylePreset', 'saveStylePreset', 'post'],
            'duplicate style'  => ['duplicateStylePreset', 'duplicateStylePreset', 'post'],
            'delete style'     => ['deleteStylePreset', 'deleteStylePreset', 'post'],
            'hide style' => ['setStylePresetHidden', 'setStylePresetHidden', 'post'],
            'save rename'      => ['saveRenamePreset', 'saveRenamePreset', 'post'],
            'delete rename'    => ['deleteRenamePreset', 'deleteRenamePreset', 'post'],
            'export column'    => ['exportColumnPreset', 'exportColumnPreset', 'get'],
            'export filter'    => ['exportFilterPreset', 'exportFilterPreset', 'get'],
            'export style'     => ['exportStylePreset', 'exportStylePreset', 'get'],
        ];
    }

    /**
     * The template listing is the one endpoint whose service failure is a 500 rather than
     * a 400. The request was well formed and the fault is this installation's. Its two
     * request refusals stay 400.
     *
     * @param array<string, string> $query
     */
    #[DataProvider('templateListingRefusals')]
    public function testEveryTemplateListingRefusalIsAWellFormedFailureEnvelope(array $query, string $expected): void
    {
        $this->service->expects(self::never())->method('listPresetTemplates');

        $response = $this->controller()->listPresetTemplates($this->get($query));

        self::assertSame(400, $response->getStatusCode());
        $body = $this->body($response);
        self::assertFalse($body['ok'] ?? null);
        self::assertSame($expected, $body['error'] ?? null);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function templateListingRefusals(): array
    {
        return [
            'no type'      => [[], 'Missing type query parameter.'],
            'a blank type' => [['type' => '  '], 'Missing type query parameter.'],
            'an unknown type' => [
                ['type' => 'rename'],
                'Invalid type: must be "column", "filter", or "style".',
            ],
        ];
    }

    /**
     * One handler, one dispatch. Every provider above names a real public method, and a
     * dynamic call keeps them from needing fourteen near-identical test bodies.
     */
    private function call(string $method, Request $request): Response
    {
        $response = $this->controller()->{$method}($request);
        self::assertInstanceOf(Response::class, $response, $method . ' must return a Response');

        return $response;
    }
}
