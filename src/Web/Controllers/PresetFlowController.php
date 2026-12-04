<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\PresetFlows;

/**
 * Copy All's file of a collection, and Share…'s checks, which ask no website and save nothing.
 */
final readonly class PresetFlowController
{
    public function __construct(
        private PresetFlows $flows,
        private LoggerInterface $logger,
    ) {}

    /** POST /ui/media/presets/collection-check, with Copy All's `file`: one review of every preset in it. Nothing is saved. */
    public function checkCollectionFile(Request $request): Response
    {
        $result = $this->flows->checkCollectionFile($request->getStringInput('file'));
        if ($result->isFailure()) {
            $this->logger->notice('A collection was not imported: ' . $result->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 422);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /** POST /ui/media/presets/share, with the builder's `type` and the exported `file`: Share…'s checks. */
    public function checkSharedPreset(Request $request): Response
    {
        $result = $this->flows->checkSharedPreset($request);
        if ($result->isFailure()) {
            $this->logger->notice('A preset was not shared: ' . $result->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 422);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }
}
