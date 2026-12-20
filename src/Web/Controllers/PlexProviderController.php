<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaServer\ProviderSetup\ProviderRequest;
use App\MediaServer\ProviderSetup\ProviderRequestLog;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\PlexProvider\PlexProviderActivity;
use App\Web\PlexProvider\PlexProviderAdmission;
use App\Web\PlexProvider\PlexProviderAnswers;
use App\Web\PlexProvider\PlexProviderAsker;
use App\Web\PlexProvider\PlexProviderCallers;
use App\Web\PlexProvider\PlexProviderKeyFile;

/**
 * The address Plex asks for text, `/plex-provider/<secret>/…`.
 *
 * A request {@see \App\Web\PlexProvider\PlexProviderGate} did not accept gets null, which is the
 * answer of a path no route has. An accepted one is bounded in its rate, its body, and its answer,
 * and nothing it does writes to the library. A request from the address of a Plex that Tabularr has
 * a connection to uses that Plex's own allowance and keeps its rows apart in Recent Requests, which
 * {@see PlexProviderCallers} decides, and every other request shares one allowance. An answer made
 * from many episodes counts as more than one request against the rate, and a request refused for
 * its rate is kept for the Recent Requests list only while it is one of the first of its caller's
 * minute.
 */
final class PlexProviderController
{
    public function __construct(
        private readonly PlexProviderKeyFile $keyFile,
        private readonly PlexProviderActivity $activity,
        private readonly PlexProviderAnswers $answers,
        private readonly ProviderRequestLog $requests,
        private readonly PlexProviderCallers $callers,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function answer(Request $request): ?Response
    {
        $key = $request->hasAcceptedSecretPath() ? $this->keyFile->read() : null;
        // The key is read again here, so an address replaced since the gate is not answered.
        if ($key === null || $request->secretPath()?->holds($key->secret) !== true) {
            return null;
        }
        $asker = PlexProviderAsker::of($request);
        $connection = $this->callers->ofThisRequest($asker->machineId);
        $note = new ProviderRequest($asker->machineId, $asker->name, $connection);
        // The rate comes first, so a body past the limit is counted as any request is.
        $admission = $this->activity->admission($asker, $connection);
        if (!$admission->isAdmitted()) {
            $note->outcome = ProviderRequestOutcome::RateLimited;
            $refusal = self::json(['error' => 'Too many requests.'], 429)->withHeader('Retry-After', '10');

            return $admission === PlexProviderAdmission::RefusedAndKept ? $this->noted($note, $refusal) : $refusal;
        }
        if ($request->bodyBytes() > SettingsRegistry::PLEX_PROVIDER_BODY_MAX_BYTES) {
            $note->outcome = ProviderRequestOutcome::TooLarge;

            return $this->noted($note, self::json(['error' => 'The request is too large.'], 413));
        }
        $document = $this->answers->answer($request, $key, $note);
        $this->activity->chargeEpisodes($note->episodes, $connection);
        if ($document === null) {
            $note->outcome = ProviderRequestOutcome::NotFound;

            return $this->noted($note, self::json(['error' => 'Not found.'], 404));
        }
        $response = self::json($document);
        if (strlen($response->getBody()) > SettingsRegistry::PLEX_PROVIDER_ANSWER_MAX_BYTES) {
            $note->outcome = ProviderRequestOutcome::TooLarge;
            $response = self::json(['error' => 'The answer is too large.'], 500);
        }

        return $this->noted($note, $response);
    }

    /**
     * Keeps the request for the Recent Requests list and writes one debug line of it, which names the
     * server, what was asked, and the outcome, and never the address.
     */
    private function noted(ProviderRequest $note, Response $response): Response
    {
        $this->requests->record($note)->log($this->resultHandler, __METHOD__);
        $numbers = count($note->fileEpisodes) > 1
            ? ' ' . EpisodeCode::ofFile($note->fileEpisodes)
            : ($note->season === null ? '' : ' season ' . $note->season) . ($note->episode === null ? '' : ' episode ' . $note->episode);
        Result::success(sprintf(
            'Plex on %s asked %s%s and got %d: %s',
            $note->server !== '' ? $note->server : 'a server with no name',
            $note->kind,
            $note->titleId === null ? '' : ' of title ' . $note->titleId . $numbers,
            $response->getStatusCode(),
            $note->outcome->sentence($note->items),
        ), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return $response;
    }

    /**
     * Writes the document with any byte that is not valid UTF-8 replaced, because the text is only
     * shown in Plex, and json_encode refuses the whole document for one such byte.
     *
     * @param array<string, mixed> $document
     */
    private static function json(array $document, int $status = 200): Response
    {
        return (new Response(Json::encodeDisplayValue($document) ?? '{}', $status, ['Content-Type' => 'application/json']))
            ->withHeader('Cache-Control', 'no-store');
    }
}
