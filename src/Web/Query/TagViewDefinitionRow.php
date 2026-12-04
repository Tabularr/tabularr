<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagRule;

/**
 * A rule or safety policy in its server-sorted view, with the tags it assigns or protects.
 *
 * `$rule` is the decoded rule for a rule row and null for a policy, whose effect is
 * `$policyType`.
 */
final readonly class TagViewDefinitionRow
{
    public int $id;
    public string $kind;
    public string $name;
    public bool $enabled;
    public string $configJson;
    public string $statsJson;
    public string $updatedAt;
    public string $policyType;
    public ?TitleTagRule $rule;
    /** @var list<TitleTag> */
    public array $tags;
    /** @var list<string> why each send of the rule's tags that an app's own rule stopped is stopped */
    public array $stoppedSends;

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>>|list<TitleTag> $tagRows the `tags` rows, or the tags themselves
     * @param list<string> $stoppedSends
     */
    private function __construct(array $row, array $tagRows, ?TitleTagRule $rule, string $policyType, array $stoppedSends = [])
    {
        $this->stoppedSends = $stoppedSends;
        $this->id = RowCast::int($row['id'] ?? null);
        $this->kind = RowCast::string($row['kind'] ?? null);
        $this->name = RowCast::string($row['name'] ?? null);
        $this->enabled = RowCast::bool($row['enabled'] ?? null);
        $this->configJson = RowCast::string($row['config_json'] ?? null);
        $this->statsJson = RowCast::string($row['stats_json'] ?? null);
        $this->updatedAt = RowCast::string($row['updated_at'] ?? null);
        $this->tags = array_values(array_map(static fn(array|TitleTag $tag): TitleTag => $tag instanceof TitleTag ? $tag : TitleTag::fromRow($tag), $tagRows));
        $this->rule = $rule;
        $this->policyType = $policyType;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $tagRows the `tags` rows the definition names
     * @return Result<self>
     */
    public static function fromRow(array $row, array $tagRows = []): Result
    {
        $problem = '';
        $rule = null;
        $policyType = '';
        $kind = RowCast::string($row['kind'] ?? null);
        if ($kind === 'rule') {
            $tags = array_map(TitleTag::fromRow(...), $tagRows);
            $decoded = TitleTagRule::fromRow($row, array_map(static fn(TitleTag $tag): int => $tag->id, $tags));
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $rule = $decoded->getValue();
            return Result::successWithObject(new self($row, $tagRows, $rule, $policyType), ReaderMessage::of($decoded) === '' ? '' : 'Rule view decoded.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class))->withCause($decoded);
        }
        $policyJson = RowCast::string($row['config_json'] ?? null);
        $policy = trim($policyJson) === '' ? [] : Json::decodeValue($policyJson, $jsonError);
        if (!is_array($policy)) {
            $problem = StoredJsonProblem::row('tag_definitions', 'config_json', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no policy settings');
            $policy = [];
        }
        $policyType = $kind === 'policy' ? RowCast::string($policy['policy_type'] ?? null) : '';
        return Result::successWithObject(new self($row, $tagRows, $rule, $policyType), $problem, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The same row, saying why each of its stopped sends is stopped.
     *
     * @param list<string> $reasons
     */
    public function withStoppedSends(array $reasons): self
    {
        return new self(
            ['id' => $this->id, 'kind' => $this->kind, 'name' => $this->name, 'enabled' => $this->enabled ? 1 : 0,
                'config_json' => $this->configJson, 'stats_json' => $this->statsJson, 'updated_at' => $this->updatedAt],
            $this->tags,
            $this->rule,
            $this->policyType,
            $reasons,
        );
    }

    /** @return list<int> */
    public function tagIds(): array
    {
        return array_map(static fn(TitleTag $tag): int => $tag->id, $this->tags);
    }
}
