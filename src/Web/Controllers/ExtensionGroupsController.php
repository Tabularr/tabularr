<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupService;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * Extension-groups CRUD, split out of SettingsController. Owns the merged
 * default+override extension-group table on the Libraries settings page.
 */
class ExtensionGroupsController
{
    public function __construct(
        private readonly ViewRenderer          $viewRenderer,
        private readonly ResultHandler         $resultHandler,
        private readonly CsrfService           $csrfService,
        private readonly ExtensionGroupService $extensionGroupService,
        private readonly LoggerInterface        $logger,
    ) {}

    /**
     * GET /partials/settings/extension-groups
     */
    public function extensionGroupsPartial(Request $request): Response
    {
        $html = $this->renderExtensionGroupsPartial('');
        return Response::html($html);
    }

    /**
     * GET /partials/settings/extension-groups/{name}/edit
     */
    public function extensionGroupsEditRow(Request $request): Response
    {
        $name = $request->getStringRoute('name');
        $merged = $this->extensionGroupService->getMergedGroups();

        if (!array_key_exists($name, $merged)) {
            return Response::html('<tr><td colspan="4">Group not found.</td></tr>', 404);
        }

        $html = $this->viewRenderer->render('partials/extension-groups-edit-row.php', [
            'groupName' => $name,
            'extString' => implode(', ', $merged[$name]),
            'csrfToken' => $this->csrfService->ensureSessionToken(),
        ]);
        return Response::html($html);
    }

    /**
     * POST /ui/settings/extension-groups
     */
    public function extensionGroupsCreate(Request $request): Response
    {
        $name = trim($request->getStringInput('name'));
        $extensions = trim($request->getStringInput('extensions'));

        $result = $this->extensionGroupService->createGroup($name, $extensions)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->extensionGroupsErrorResponse($request, ReaderMessage::of($result), 422);
        }

        return $this->extensionGroupsSuccessResponse($request);
    }

    /**
     * PUT /ui/settings/extension-groups/{name}
     */
    public function extensionGroupsUpdate(Request $request): Response
    {
        $name = $request->getStringRoute('name');
        $extensions = trim($request->getStringInput('extensions'));

        $result = $this->extensionGroupService->updateGroup($name, $extensions)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->extensionGroupsErrorResponse($request, ReaderMessage::of($result), 422);
        }

        return $this->extensionGroupsSuccessResponse($request);
    }

    /**
     * DELETE /ui/settings/extension-groups/{name}
     */
    public function extensionGroupsDelete(Request $request): Response
    {
        $name = $request->getStringRoute('name');
        $result = $this->extensionGroupService->deleteGroup($name)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->extensionGroupsErrorResponse($request, ReaderMessage::of($result), 422);
        }

        return $this->extensionGroupsSuccessResponse($request);
    }

    private function extensionGroupsSuccessResponse(Request $request): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['ok' => true]);
        }
        return Response::html($this->renderExtensionGroupsPartial(''));
    }

    private function extensionGroupsErrorResponse(Request $request, string $message, int $status): Response
    {
        if ($request->wantsJson()) {
            $this->logger->log($status >= 500 ? LogLevel::Warning : LogLevel::Notice, 'extensionGroupsErrorResponse error="' . $message . '" status=' . $status, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => $message], $status);
        }
        return Response::html($this->renderExtensionGroupsPartial($message), $status);
    }

    private function renderExtensionGroupsPartial(string $error): string
    {
        $merged = $this->extensionGroupService->getMergedGroups();
        $overrides = $this->extensionGroupService->getOverrides();

        return $this->viewRenderer->render('partials/extension-groups-settings.php', [
            'mergedGroups'  => $merged,
            'overrideNames' => array_keys($overrides),
            'error'         => $error,
        ]);
    }
}
