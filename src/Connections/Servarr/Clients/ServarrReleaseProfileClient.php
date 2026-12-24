<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Reads, adds, and deletes the release profiles of Sonarr and Radarr, at `/releaseprofile`.
 *
 * Radarr before version 5 calls them restrictions, at `/restriction`. A restriction has no name and
 * no switch, and it keeps its terms as one text with commas between them. {@see all()} answers which
 * of the two the app has, and the other calls take that answer.
 */
class ServarrReleaseProfileClient extends AbstractServarrClient
{
    private const string PROFILES = '/releaseprofile';
    private const string RESTRICTIONS = '/restriction';

    /**
     * Every release profile, as the app sent it, and whether the app keeps them as restrictions.
     *
     * @return Result<array{restrictions: bool, rows: list<array<string, mixed>>}>
     */
    public function all(ServarrContext $context): Result
    {
        $url = $this->address($context, false);
        $response = $this->get($context, $url);
        $restrictions = $response['status'] === 404 && $context->isRadarr();
        if ($restrictions) {
            $url = $this->address($context, true);
            $response = $this->get($context, $url);
        }
        $read = $this->decoded($context, $url, $response);
        if ($read->isFailure()) {
            return $read;
        }
        if (!self::isJsonList($response['body'])) {
            return $this->unreadableAnswer($context, $url, 'the answer was not a JSON list');
        }
        $rows = array_values(array_map(Cast::toStringKeyedArray(...), array_filter($read->getValue(), is_array(...))));

        return Result::successWithArray(['restrictions' => $restrictions, 'rows' => $rows], 'Read the release profiles.', LogLevel::Debug);
    }

    /**
     * One release profile by its ID.
     *
     * @return Result<array<string, mixed>>
     */
    public function find(ServarrContext $context, int $id, bool $restriction): Result
    {
        $url = $this->address($context, $restriction) . '/' . $id;
        $read = $this->decoded($context, $url, $this->get($context, $url));

        return $read->isFailure() ? $read : Result::successWithArray(Cast::toStringKeyedArray($read->getValue()), 'Read the release profile.', LogLevel::Debug);
    }

    /**
     * The label of one tag in lowercase, read from the app now rather than from the kept tag list.
     *
     * @return Result<string>
     */
    public function tagLabel(ServarrContext $context, int $tagId): Result
    {
        $url = $context->getApiPrefix() . '/tag/' . $tagId;
        $read = $this->decoded($context, $url, $this->get($context, $url));

        return $read->isFailure() ? $read : Result::successWithString(strtolower(trim(Cast::toString($read->getValue()['label'] ?? ''))), 'Read the tag.', LogLevel::Debug);
    }

    /**
     * Adds a release profile that requires `$term` of the titles that carry the tag `$tagId`, and
     * answers what the app sent back. A tag ID below 1 is refused, because the app takes a profile
     * without a tag and holds it for every title.
     *
     * @return Result<array<string, mixed>>
     */
    public function create(ServarrContext $context, string $name, string $term, int $tagId, bool $restriction): Result
    {
        if ($tagId < 1 || trim($term) === '') {
            return Result::invalidArgumentFailure('A release profile needs a term and a tag.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $body = $restriction
            ? ['required' => $term, 'ignored' => '', 'tags' => [$tagId]]
            : ['name' => $name, 'enabled' => true, 'required' => [$term], 'ignored' => [], 'indexerId' => 0, 'tags' => [$tagId]];
        $written = $this->writeJson($context, 'POST', $this->address($context, $restriction), $body);

        return $written->isFailure() ? $written : Result::successWithArray(Cast::toStringKeyedArray($written->getValue()), 'Added the release profile.', LogLevel::Debug);
    }

    /** @return Result<null> */
    public function delete(ServarrContext $context, int $id, bool $restriction): Result
    {
        $url = $this->address($context, $restriction) . '/' . $id;
        // The Result below is the one line about a failed delete, so the HTTP client logs none.
        $response = $this->httpClient->request('DELETE', $url, ['X-Api-Key: ' . $context->getApiKey()], null, ['log_failure' => false]);
        if (!$response['ok']) {
            [$failure, $line] = $this->failedRequest($context, 'DELETE', $url, $response);

            return Result::commandFailure($line)->withFailureReason($failure)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Deleted the release profile.', LogLevel::Debug);
    }

    private function address(ServarrContext $context, bool $restriction): string
    {
        return $context->getApiPrefix() . ($restriction ? self::RESTRICTIONS : self::PROFILES);
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, content_type: string, headers?: array<string, string>, errno?: int, connected?: bool} */
    private function get(ServarrContext $context, string $url): array
    {
        return $this->httpClient->get($url, ['X-Api-Key: ' . $context->getApiKey()], self::readOptions());
    }

    /**
     * The decoded answer of a read. A failure's message is the one line about the request, which
     * its caller logs.
     *
     * @param array{ok: bool, status: int, body: string, error: ?string, content_type: string, headers?: array<string, string>, errno?: int, connected?: bool} $response
     * @return Result<array<mixed>>
     */
    private function decoded(ServarrContext $context, string $url, array $response): Result
    {
        if (!$response['ok']) {
            [$failure, $line] = $this->failedRequest($context, 'GET', $url, $response);

            return Result::dependencyFailure($line, LogLevel::Warning)->withFailureReason($failure)->withCategory(LogCategory::forClass(self::class));
        }
        $decoded = Json::decodeValue($response['body'], $error);

        return is_array($decoded)
            ? Result::successWithArray($decoded, 'Read the answer.', LogLevel::Debug)
            : $this->unreadableAnswer($context, $url, $error ?? 'the answer was not a JSON array or object');
    }

    /** @return Result<never> */
    private function unreadableAnswer(ServarrContext $context, string $url, string $why): Result
    {
        return Result::dependencyFailure(ConnectionFailure::Unreadable->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), $why), LogLevel::Warning)
            ->withFailureReason(ConnectionFailure::Unreadable)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
