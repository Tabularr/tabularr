<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Hands out the app's own bearer token for talking to its own HTTP API.
 *
 * The idle memory release runs in the scheduler process and reaches the web workers,
 * which are reachable only over HTTP, so it needs a credential. The alternatives are
 * worse: a second auth mechanism beside {@see \App\Web\Api\ApiAuthGuard} doubles the surface
 * that has to be right, a shared secret in config.json lands in the settings export the user
 * hands around, and reusing a user's token kills the app's plumbing the day someone revokes
 * it.
 *
 * So it is a real token in the real table, scoped to
 * {@see ApiTokenService::SCOPE_SYSTEM_MEMORY} and nothing else, provisioned on first use
 * and reused afterwards. It is invisible in Settings, through
 * {@see ApiToken::isInternal()}, because it is not a decision the user made and
 * not one they can usefully unmake. Revoking it disables auto-release until the next call
 * mints another.
 *
 * Reading the plaintext back is what makes find-or-create possible. `api_tokens` stores
 * the full token so the settings UI can re-show it, as Sonarr, Radarr and Plex do with
 * their API keys, and a mint-only service would re-mint on every scheduler restart and
 * leave a growing pile of live credentials behind. The read is confined to this class,
 * and what it produces goes into one `Authorization` header on a loopback request.
 */
class SystemApiTokenProvider
{
    /**
     * Label of the row, recognizable to a human reading the database directly. The
     * lookup is by scope rather than by this string, so renaming a row by hand cannot
     * orphan it.
     */
    public const string TOKEN_LABEL = 'System — idle memory release (internal)';

    public function __construct(
        private readonly ApiTokenRepository $apiTokenRepository,
        private readonly ApiTokenService    $apiTokenService,
        private readonly ResultHandler      $resultHandler,
        private readonly LoggerInterface    $logger,
    ) {}

    /**
     * The plaintext token for {@see ApiTokenService::SCOPE_SYSTEM_MEMORY}, minting one
     * on first use.
     *
     * @return Result<string>
     */
    public function memoryReleaseToken(): Result
    {
        $existing = $this->findExisting(ApiTokenService::SCOPE_SYSTEM_MEMORY);
        if ($existing->isFailure()) {
            return $existing;
        }

        $token = $existing->getValue();
        if ($token !== '') {
            return Result::successWithString($token, 'Reused the internal memory token.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $mintResult = $this->apiTokenService
            ->mintInternal(self::TOKEN_LABEL, [ApiTokenService::SCOPE_SYSTEM_MEMORY])
            ->log($this->resultHandler, __METHOD__);
        if ($mintResult->isFailure()) {
            return $mintResult;
        }

        $this->logger->debug('Provisioned the internal memory-release token.', LogCategory::forClass(self::class));

        return Result::successWithString(
            $mintResult->getValue()['token'],
            'Internal memory token minted.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The plaintext of the first live token holding `$scope`, or `''` when there is
     * none.
     *
     * It filters {@see ApiTokenRepository::listAll()} rather than adding a lookup query.
     * The table holds a handful of rows, one per integration the user set up plus this
     * one, and `listAll()` orders newest first, so the newest live internal token wins if
     * a hand-edited database holds two.
     *
     * @return Result<string>
     */
    private function findExisting(string $scope): Result
    {
        $listResult = $this->apiTokenRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($listResult->isFailure()) {
            return $listResult;
        }

        foreach ($listResult->getValue() as $token) {
            if (!$token->isUsable() || !$token->hasScope($scope)) {
                continue;
            }

            return Result::successWithString($token->token, 'Found an internal token.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString('', 'No internal token yet.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
