<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\StyleRangeSuggestion;

/** Serves the style builder's Suggest. */
final class StyleRangeController
{
    public function __construct(
        private readonly StyleRangeSuggestion $suggestion,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
    ) {}

    /**
     * GET /ui/media/style-range?columns=file.file_size&library_ids=3
     *
     * The query is the media table's own, which names the library scope, with `columns` added.
     * The body is `{ok, data: {from, to, files}}`.
     */
    public function suggest(Request $request): Response
    {
        $keys = array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $request->getStringQuery('columns', ''))),
            static fn(string $key): bool => $key !== '',
        )));
        $result = $this->suggestion->suggest($request, $keys)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('No range suggested for ' . implode(', ', $keys) . ': ' . $result->getMessage(), LogCategory::forClass(self::class));

            return $result->isInvalidArgumentFailure()
                ? ApiResponder::error(ReaderMessage::of($result), 422, 'no_range')
                : ApiResponder::error('The range could not be read.', 500, 'range_read_failed');
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }
}
