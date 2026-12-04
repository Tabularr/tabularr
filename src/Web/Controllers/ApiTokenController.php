<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Auth\ApiToken;
use App\Auth\ApiTokenExpiry;
use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Config\Model\PathMapper;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * JSON management of external-API bearer tokens, for the Security settings page.
 *
 * This is the CSRF-protected, session-based admin surface, distinct from the
 * token-authenticated `/api/v1` and `/hooks` routes it manages tokens for. A plaintext
 * token leaves the server in two places and nowhere else: {@see create()} returns a
 * freshly minted one, and {@see reveal()} returns a single stored one on request. The
 * list and the page render carry {@see ApiToken::displayPrefix()} and a mask.
 *
 * The page lives on {@see SecurityController}, and this controller is the
 * `/ui/settings/api-tokens*` resource, which is why it needs no renderer, no task registry
 * and no Mercure settings.
 */
class ApiTokenController
{
    public function __construct(
        private readonly ApiTokenService      $apiTokenService,
        private readonly ApiTokenRepository   $apiTokenRepository,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
    ) {}

    /**
     * GET /ui/settings/api-tokens returns the JSON list that refreshes the table.
     */
    public function list(Request $request): Response
    {
        $tokensResult = $this->apiTokenRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($tokensResult->isFailure()) {
            $this->logger->warning('list failed: ' . $tokensResult->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($tokensResult), 500, 'query_failed');
        }

        // Internal tokens are the app's own plumbing (see ApiToken::isInternal()) and
        // never appear here: listing one would offer the user a revoke button whose
        // only effect is to break auto-release until the app mints another.
        $visible = array_values(array_filter(
            $tokensResult->getValue(),
            static fn(#[\SensitiveParameter] ApiToken $token): bool => !$token->isInternal(),
        ));

        return ApiResponder::ok(['tokens' => $visible]);
    }

    /**
     * POST /ui/settings/api-tokens mints a new token and returns the plaintext once.
     */
    public function create(Request $request): Response
    {
        $label = trim($request->getStringInput('label'));
        if ($label === '') {
            $this->logger->notice('create missing label', LogCategory::forClass(self::class));
            return ApiResponder::error('A token needs a name.', 400, 'validation_error');
        }

        $scopes = $this->readScopes($request);

        $mappingsResult = $this->readPathMappings($request);
        if ($mappingsResult->isFailure()) {
            $this->logger->notice('create invalid path mapping: ' . $mappingsResult->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($mappingsResult), 400, 'validation_error');
        }

        // An unknown or absent choice falls back to Never rather than being refused. The
        // field is a closed list of four, so a value outside it is a client that has gone
        // wrong, and the cost of the safe reading is a token that lasts longer than the
        // user asked, which the card then shows and they can revoke.
        $expiry = ApiTokenExpiry::fromRequest(Cast::toString($request->getBodyParam('expires', '')));

        $mintResult = $this->apiTokenService
            ->mint($label, $scopes, $mappingsResult->getValue(), $expiry)
            ->log($this->resultHandler, __METHOD__);
        if ($mintResult->isFailure()) {
            $this->logger->notice('create mint failed: ' . $mintResult->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($mintResult), 400, 'token_mint_failed');
        }

        $payload = $mintResult->getValue();

        return ApiResponder::ok([
            // The plaintext is shown once, so the UI surfaces it now.
            'token' => $payload['token'],
            'model' => $payload['model'],
        ], 201);
    }

    /**
     * POST /ui/settings/api-tokens/{id}/reveal returns one token's plaintext.
     *
     * The Security page renders masks, so this is how the Show and Copy buttons and the
     * webhook wizard get a real token. It is a POST rather than a GET because it carries a
     * CSRF token and must never be reachable by navigating to a URL, and it answers for one
     * id at a time so a single request can never collect the set.
     *
     * An internal token is refused. Those are the app's own plumbing, {@see list()} hides
     * them, and nothing a person does needs their plaintext.
     */
    public function reveal(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        if ($id < 1) {
            $this->logger->notice('reveal invalid token ID', LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid token ID.', 400, 'validation_error');
        }

        $tokenResult = $this->apiTokenRepository->findById($id)->log($this->resultHandler, __METHOD__);
        if ($tokenResult->isFailure()) {
            $this->logger->warning('reveal failed id=' . $id . ': ' . $tokenResult->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($tokenResult), 500, 'query_failed');
        }

        $token = $tokenResult->getValue();
        if (!$token instanceof ApiToken || $token->isInternal()) {
            $this->logger->notice('reveal no such token id=' . $id, LogCategory::forClass(self::class));
            return ApiResponder::error('No such token.', 404, 'not_found');
        }

        return ApiResponder::ok(['id' => $token->id, 'token' => $token->token]);
    }

    /**
     * POST /ui/settings/api-tokens/{id}/revoke permanently disables a token.
     */
    public function revoke(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        if ($id < 1) {
            $this->logger->notice('revoke invalid token ID', LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid token ID.', 400, 'validation_error');
        }

        $revokeResult = $this->apiTokenRepository->revoke($id)->log($this->resultHandler, __METHOD__);
        if ($revokeResult->isFailure()) {
            $this->logger->warning('revoke failed id=' . $id . ': ' . $revokeResult->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($revokeResult), 500, 'revoke_failed');
        }

        return ApiResponder::ok(['id' => $id, 'revoked' => true]);
    }

    /**
     * Read the requested scopes from the request, defaulting to the full set
     * when none are supplied (the UI grants everything by default).
     *
     * @return list<string>
     */
    private function readScopes(Request $request): array
    {
        $raw = $request->getBodyParam('scopes');
        if (!is_array($raw)) {
            return ApiTokenService::SCOPES;
        }

        $scopes = [];
        foreach ($raw as $scope) {
            $scope = trim(Cast::toString($scope));
            if ($scope !== '') {
                $scopes[] = $scope;
            }
        }

        return $scopes !== [] ? $scopes : ApiTokenService::SCOPES;
    }

    /**
     * Read the optional per-token path mappings from the request body.
     *
     * Prefixes are normalized through {@see PathMapper::normalizePrefix()}, the function
     * that normalizes a connection's mappings, so `\` and `/`, and a trailing separator,
     * are one rule rather than several spellings of it, and the value the user sees back is
     * the value that will be matched.
     *
     * A row with only one half filled in is an error rather than a silent drop: the user
     * typed something and meant it, and half a rule translates nothing. A wholly blank
     * row is how the form submits an untouched field, so it is skipped.
     *
     * @return Result<list<array{remote: string, local: string}>>
     */
    private function readPathMappings(Request $request): Result
    {
        $raw = $request->getBodyParam('path_mappings');
        if (!is_array($raw)) {
            return Result::successWithArray([]);
        }

        $mappings = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $remote = PathMapper::normalizePrefix(Cast::toString($entry['remote'] ?? ''));
            $local = PathMapper::normalizePrefix(Cast::toString($entry['local'] ?? ''));

            if ($remote === '' && $local === '') {
                continue;
            }
            if ($remote === '' || $local === '') {
                return Result::invalidArgumentFailure(
                    'A path mapping needs both halves: the path the calling app sends and the path it means here.',
                );
            }

            $mappings[] = ['remote' => $remote, 'local' => $local];
        }

        return Result::successWithArray($mappings);
    }
}
