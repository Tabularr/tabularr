<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\MediaTablePresetService;

/**
 * The column, filter and style preset endpoints for the Media Table: save, duplicate,
 * delete, hide, export, and template listing.
 *
 * MediaTableController retains the table, detail, tree, history and search endpoints.
 * This controller delegates preset operations to {@see MediaTablePresetService}.
 */
class MediaTablePresetController
{
    public function __construct(
        private readonly MediaTablePresetService $mediaTablePresetService,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface            $logger,
    ) {}

    // -------------------------------------------------------------------------
    // Column preset API endpoints
    // -------------------------------------------------------------------------

    public function saveColumnPreset(Request $request): Response
    {
        $this->logger->debug('Request: name=' . Json::encodeDisplayValue($request->getInputParam('name', '')) . ' preset_id=' . Json::encodeDisplayValue($request->getInputParam('preset_id', '')) . ' columns_json_len=' . strlen($request->getStringInput('columns_json', '')) . ' columns_raw=' . Json::encodeDisplayValue($request->getInputParam('columns', '')), LogChannel::COLUMN_PRESET_SAVE);

        $result = $this->mediaTablePresetService->saveColumnPreset($request)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        $data = $result->getValue();
        /** @var array<string, mixed> $data */
        $this->logger->debug('SUCCESS: saved_preset_id=' . Cast::toString($data['saved_preset_id'] ?? '?') . ' preset_count=' . count((array) ($data['presets'] ?? [])), LogChannel::COLUMN_PRESET_SAVE);
        return Response::json(['ok' => true, 'data' => $data]);
    }

    public function duplicateColumnPreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->duplicateColumnPreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    public function deleteColumnPreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->deleteColumnPreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /** Hides a column preset from the toolbar menu, or shows it there again. */
    public function setColumnPresetHidden(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->setColumnPresetHidden($presetId, $request->getBoolInput('hidden'))->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    // -------------------------------------------------------------------------
    // Filter preset API endpoints
    // -------------------------------------------------------------------------

    public function saveFilterPreset(Request $request): Response
    {
        $result = $this->mediaTablePresetService->saveFilterPreset($request)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    public function duplicateFilterPreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->duplicateFilterPreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    public function deleteFilterPreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->deleteFilterPreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /** Hides a filter preset from the toolbar menu, or shows it there again. */
    public function setFilterPresetHidden(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->setFilterPresetHidden($presetId, $request->getBoolInput('hidden'))->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    // -------------------------------------------------------------------------
    // Style preset API endpoints
    // -------------------------------------------------------------------------

    public function saveStylePreset(Request $request): Response
    {
        $result = $this->mediaTablePresetService->saveStylePreset($request)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    public function duplicateStylePreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->duplicateStylePreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    public function deleteStylePreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->deleteStylePreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /** Hides a style preset from the toolbar menu, or shows it there again. */
    public function setStylePresetHidden(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->setStylePresetHidden($presetId, $request->getBoolInput('hidden'))->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    // -------------------------------------------------------------------------
    // Rename preset API endpoints (bulk-rename dialog)
    // -------------------------------------------------------------------------

    public function saveRenamePreset(Request $request): Response
    {
        $result = $this->mediaTablePresetService->saveRenamePreset($request)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    public function deleteRenamePreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->deleteRenamePreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    // -------------------------------------------------------------------------
    // Export / import
    // -------------------------------------------------------------------------

    public function exportColumnPreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->exportColumnPreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    public function exportFilterPreset(Request $request): Response
    {
        $presetId = trim($request->getStringInput('preset_id', ''));
        if ($presetId === '') {
            $this->logger->notice(__METHOD__ . ' Missing preset_id', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing preset_id'], 400);
        }

        $result = $this->mediaTablePresetService->exportFilterPreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /** The builder's styles as a file, from its `name` and `config_json`. */
    public function exportStylePreset(Request $request): Response
    {
        $result = $this->mediaTablePresetService->exportStylePreset($request)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /**
     * POST /ui/media/presets/check, with the builder's `type` and the `file` as text.
     *
     * Answers what the builder may show of a pasted preset, and saves nothing.
     */
    public function checkImportedPreset(Request $request): Response
    {
        $result = $this->mediaTablePresetService->checkImportedPreset($request);
        if ($result->isFailure()) {
            $this->logger->notice('The preset was not imported: ' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 422);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /**
     * GET /ui/media/presets/templates?type=<type>
     *
     * Lists built-in preset templates shipped with the application.
     * The full config is included inline so the client can list and
     * preview in a single request.
     */
    public function listPresetTemplates(Request $request): Response
    {
        $type = trim($request->getStringQuery('type', ''));
        if ($type === '') {
            $this->logger->notice('listPresetTemplates missing type query parameter', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing type query parameter.'], 400);
        }

        if (!in_array($type, ['column', 'filter', 'style'], true)) {
            $this->logger->notice('listPresetTemplates invalid type=' . $type, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Invalid type: must be "column", "filter", or "style".'], 400);
        }

        $result = $this->mediaTablePresetService->listPresetTemplates($type)
            ->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            $this->logger->warning(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }

        return Response::json([
            'ok'   => true,
            'data' => $result->getValue(),
        ]);
    }
}
