<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Web\Controllers\ExtensionGroupsController;
use App\Web\Http\Request;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class ExtensionGroupsControllerTest extends TestCase
{
    private ExtensionGroupsController $controller;

    /** @var Stub&ViewRenderer */
    private ViewRenderer $viewRenderer;
    /** @var Stub&ResultHandler */
    private ResultHandler $resultHandler;
    /** @var Stub&CsrfService */
    private CsrfService $csrfService;
    /** @var MockObject&ExtensionGroupService */
    private ExtensionGroupService $extensionGroupService;
    /** @var MockObject&LoggerInterface */
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->viewRenderer = self::createStub(ViewRenderer::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->csrfService = self::createStub(CsrfService::class);
        $this->extensionGroupService = $this->createMock(ExtensionGroupService::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->controller = new ExtensionGroupsController(
            $this->viewRenderer,
            $this->resultHandler,
            $this->csrfService,
            $this->extensionGroupService,
            $this->logger,
        );
    }

    public function testEditRowReturns404WhenGroupMissing(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringRoute')->willReturn('nonexistent');
        $this->extensionGroupService->method('getMergedGroups')->willReturn([]);

        $response = $this->controller->extensionGroupsEditRow($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('Group not found', $response->getBody());
    }

    public function testCreateSuccessReturnsJsonOk(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(true);
        $request->method('getStringInput')->willReturnMap([
            ['name', '', 'video'],
            ['extensions', '', 'mkv, mp4'],
        ]);
        $this->csrfService->method('validateRequest')->willReturn(true);
        $this->extensionGroupService->expects($this->once())->method('createGroup')
            ->with('video', 'mkv, mp4')
            ->willReturn(Result::success('created.', LogLevel::Debug)->withCategory('test'));

        $response = $this->controller->extensionGroupsCreate($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"ok":true', $response->getBody());
    }

    public function testUpdateReturnsErrorPartialOnFailure(): void
    {
        $request = self::createStub(Request::class);
        $request->method('wantsJson')->willReturn(false);
        $request->method('getStringRoute')->willReturn('video');
        $request->method('getStringInput')->willReturn('mkv');
        $this->csrfService->method('validateRequest')->willReturn(true);
        $this->extensionGroupService->method('updateGroup')
            ->willReturn(Result::invalidArgumentFailure('bad group.', LogLevel::Warning)->withCategory('test'));
        $this->extensionGroupService->method('getMergedGroups')->willReturn([]);
        $this->extensionGroupService->method('getOverrides')->willReturn([]);
        $this->viewRenderer->method('render')->willReturn('<div>groups</div>');

        $response = $this->controller->extensionGroupsUpdate($request);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('<div>groups</div>', $response->getBody());
    }
}
