<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TrackPosition;

/**
 * Parses the ad-hoc `temp_filters` request parameter, a URL-encoded JSON array of filter
 * rules in the shape a filter preset stores its config, into a rule list that
 * {@see MediaFilterRuleResolver} merges with the active preset's rules.
 *
 * This is an untrusted-input boundary, because the value arrives verbatim from a URL anyone
 * may hand-edit or truncate. Parsing is therefore total: every malformed shape becomes an
 * error the table refuses the request with, plus one notice-level log, and never an
 * exception. Rejection is all or nothing, because a partially applied filter still looks
 * applied in the UI while returning the wrong rows.
 *
 * Field comparisons also pass the shared catalog validator here, while the compiler remains
 * the final allowlist boundary for every expression that may reach SQL.
 */
final class TempFilterRuleParser
{
    /** Max rules accepted in one temporary filter (a chip link carries 1–2). */
    public const int MAX_RULES = 24;

    /** What the table says about a filter it cannot read, after that it could not be applied. */
    private const string UNREADABLE = 'The temporary filter could not be read.';

    /** Max values accepted per rule. */
    public const int MAX_VALUES_PER_RULE = 50;

    /** Max length of a single rule value. */
    public const int MAX_VALUE_LENGTH = 2000;

    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * Decode + shape-check the raw parameter.
     *
     * @return array<int, array<string, mixed>> Rules in preset-config shape; empty when
     *                                          absent, empty, or rejected.
     */
    public function parse(string $rawJson): array
    {
        return $this->parseWithErrors($rawJson)['rules'];
    }

    /**
     * @return array{rules: list<array<string, mixed>>, errors: list<string>}
     */
    public function parseWithErrors(string $rawJson): array
    {
        $raw = trim($rawJson);
        if ($raw === '' || $raw === '[]') {
            return ['rules' => [], 'errors' => []];
        }

        if (!Json::isValid($raw)) {
            return $this->rejected(self::UNREADABLE);
        }

        // The filter comes in a query parameter, so it is decoded under the limits of a request.
        $decoded = RequestJson::decodeArrayOrEmpty($raw);
        if ($decoded === [] || !array_is_list($decoded)) {
            return $this->rejected(self::UNREADABLE);
        }

        if (count($decoded) > self::MAX_RULES) {
            return $this->rejected(sprintf(
                'The temporary filter has %s rules, and the limit is %d.',
                CountFormatter::format(count($decoded)),
                self::MAX_RULES,
            ));
        }

        $rules = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                return $this->rejected(self::UNREADABLE);
            }

            $normalized = $this->normalizeRule($item);
            if ($normalized['error'] !== null) {
                return $this->rejected($normalized['error']);
            }

            $rules[] = $normalized['rule'];
        }

        return ['rules' => $rules, 'errors' => []];
    }

    /**
     * Rebuild one rule from a fixed key allowlist.
     *
     * Rebuilding rather than passing the decoded item through drops any extra key a
     * hand-written URL carries, notably `resolved_lookup`, which the query builder trusts
     * as the output of resolving a name to an id. A caller supplying it directly sidesteps
     * the per-instance-type connection scoping MediaFilterRuleResolver exists to apply.
     *
     * @param array<mixed> $item
     * @return array{rule: array<string, mixed>, error: string|null}
     */
    private function normalizeRule(array $item): array
    {
        $source = trim(Cast::toString($item['source'] ?? ''));
        $field = trim(Cast::toString($item['field'] ?? ''));
        $operator = strtolower(trim(Cast::toString($item['operator'] ?? '')));

        if ($source === '' || $field === '' || $operator === '') {
            if (FieldComparisonRuleValidator::claimsComparison($item)) {
                $rule = [
                    'source' => $source,
                    'field' => $field,
                    'operator' => $operator,
                    'values' => [],
                    'connector' => strtolower(trim(Cast::toString($item['connector'] ?? 'and'))) === 'or' ? 'or' : 'and',
                    'enabled' => ($item['enabled'] ?? true) !== false,
                ];
                foreach (['compare_to', 'percent', 'sql', 'expression', 'alias', 'resolved_lookup'] as $key) {
                    if (array_key_exists($key, $item)) {
                        $rule[$key] = $item[$key];
                    }
                }
                return ['rule' => $rule, 'error' => 'Select a comparison source, field, and operator.'];
            }
            return ['rule' => [], 'error' => self::UNREADABLE];
        }

        $values = $this->normalizeValues($item['values'] ?? []);
        if ($values === null) {
            return ['rule' => [], 'error' => 'A value of the temporary filter could not be read.'];
        }

        $rule = [
            'source'    => $source,
            'field'     => $field,
            'operator'  => $operator,
            'values'    => $values,
            'connector' => strtolower(trim(Cast::toString($item['connector'] ?? 'and'))) === 'or' ? 'or' : 'and',
            'enabled'   => ($item['enabled'] ?? true) !== false,
        ];
        foreach (['compare_to', 'percent'] as $key) {
            if (array_key_exists($key, $item)) {
                $rule[$key] = $item[$key];
            }
        }
        $rule = TrackPosition::carry($rule, $item[TrackPosition::KEY] ?? null);
        // What the rule reader cannot read is kept, so the rule matches nothing.
        if (!isset($rule[TrackPosition::KEY]) && isset($item[TrackPosition::KEY]) && MediaTableMetadata::isMultiTrackSource($source)) {
            $rule[TrackPosition::KEY] = Cast::toString($item[TrackPosition::KEY]);
        }
        if (isset($item['value'])) {
            $rule['value'] = Cast::toString($item['value']);
        }
        if (FieldComparisonRuleValidator::claimsComparison($item)) {
            foreach (['sql', 'expression', 'alias', 'resolved_lookup'] as $key) {
                if (array_key_exists($key, $item)) {
                    $rule[$key] = $item[$key];
                }
            }
        }
        if ($rule['enabled'] !== false && FieldComparisonRuleValidator::claimsComparison($rule)) {
            $error = FieldComparisonRuleValidator::error($rule);
            if ($error !== null) {
                return ['rule' => $rule, 'error' => 'Invalid field comparison: ' . $error];
            }
        }

        return ['rule' => $rule, 'error' => null];
    }

    /** @return array{rules: list<array<string, mixed>>, errors: list<string>} */
    private function rejected(string $message): array
    {
        $this->logger->notice($message, LogCategory::forClass(self::class));
        return ['rules' => [], 'errors' => [$message]];
    }

    /**
     * @return list<string>|null null when the value list is invalid or over a cap.
     */
    private function normalizeValues(mixed $rawValues): ?array
    {
        // A no-value operator (is_null / is_not_null) legitimately omits `values`.
        if ($rawValues === null) {
            return [];
        }

        if (!is_array($rawValues) || !array_is_list($rawValues)) {
            return null;
        }

        if (count($rawValues) > self::MAX_VALUES_PER_RULE) {
            return null;
        }

        $values = [];
        foreach ($rawValues as $rawValue) {
            if (is_array($rawValue)) {
                return null;
            }

            $value = Cast::toString($rawValue);
            if (strlen($value) > self::MAX_VALUE_LENGTH) {
                return null;
            }

            $values[] = $value;
        }

        return $values;
    }
}
