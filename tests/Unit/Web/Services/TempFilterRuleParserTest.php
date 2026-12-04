<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Web\Services\TempFilterRuleParser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The `temp_filters` parameter is hand-editable URL input, so every malformed shape must
 * degrade to "no temporary filter" with a notice. Never an exception, and never a
 * partially-applied filter that still looks applied.
 */
#[AllowMockObjectsWithoutExpectations]
final class TempFilterRuleParserTest extends TestCase
{
    /** @var LoggerInterface&MockObject */
    private LoggerInterface $logger;

    private TempFilterRuleParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = $this->createMock(LoggerInterface::class);
        $this->parser = new TempFilterRuleParser($this->logger);
    }

    /** A parser whose logger asserts exactly one notice was emitted. */
    private function parserExpectingNotice(): TempFilterRuleParser
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice');

        return new TempFilterRuleParser($logger);
    }

    // Absent / empty

    /**
     * The temporary filter is a query parameter that holds JSON, so it is read under the limit of
     * members one object of a request may hold, and an object one member past it is not decoded.
     */
    public function testAnObjectPastTheMemberLimitOfARequestIsNotRead(): void
    {
        $members = [];
        for ($i = 0; $i <= \App\Config\SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS; $i++) {
            $members['k' . $i] = 1;
        }
        $rule = ['source' => 'video', 'field' => 'codec', 'operator' => 'eq', 'value' => 'hevc'];

        $over = $this->parserExpectingNotice()->parseWithErrors((string) json_encode([$rule + $members]));
        self::assertSame([], $over['rules']);
        self::assertSame(['The temporary filter could not be read.'], $over['errors']);

        array_pop($members);
        array_pop($members);
        array_pop($members);
        array_pop($members);
        array_pop($members);
        $under = $this->parser->parseWithErrors((string) json_encode([$rule + $members]));
        self::assertSame([], $under['errors']);
        self::assertCount(1, $under['rules']);
    }

    public function testEmptyStringYieldsNoRulesAndNoLog(): void
    {
        $this->logger->expects(self::never())->method('notice');

        self::assertSame([], $this->parser->parse(''));
        self::assertSame([], $this->parser->parse('   '));
    }

    public function testExplicitEmptyArrayIsNotAnError(): void
    {
        // The JS writes "" to clear, but a hand-written `temp_filters=[]` means the same
        // thing and must not be logged as malformed.
        $this->logger->expects(self::never())->method('notice');

        self::assertSame([], $this->parser->parse('[]'));
    }

    // Happy path

    public function testParsesASingleRule(): void
    {
        $rules = $this->parser->parse('[{"source":"video","field":"format","operator":"eq","values":["AV1"]}]');

        self::assertSame([[
            'source'    => 'video',
            'field'     => 'format',
            'operator'  => 'eq',
            'values'    => ['AV1'],
            'connector' => 'and',
            'enabled'   => true,
        ]], $rules);
    }

    /** A URL keeps a rule's track, one that names none included, which the rule reader refuses. */
    public function testParsesATrackPosition(): void
    {
        $rules = $this->parser->parse(
            '[{"source":"audio","field":"language","operator":"eq","values":["en"],"track":2},'
            . '{"source":"text","field":"format","operator":"eq","values":["ASS"],"track":"last"},'
            . '{"source":"audio","field":"format","operator":"eq","values":["AAC"],"track":"second"},'
            . '{"source":"file","field":"filename","operator":"eq","values":["a.mkv"],"track":2}]',
        );

        self::assertSame([2, 'last', 'second', null], array_map(
            static fn(array $rule): mixed => $rule['track'] ?? null,
            $rules,
        ));
    }

    public function testParsesMultipleRulesWithAnOrConnector(): void
    {
        $rules = $this->parser->parse(
            '[{"source":"audio","field":"language_normalized","operator":"eq","values":["und"],"connector":"or"},'
            . '{"source":"audio","field":"language_normalized","operator":"is_null"}]',
        );

        self::assertCount(2, $rules);
        self::assertSame('or', $rules[0]['connector']);
        // A no-value operator legitimately omits `values`.
        self::assertSame([], $rules[1]['values']);
        self::assertSame('is_null', $rules[1]['operator']);
    }

    public function testSourceFieldAreTrimmedAndOperatorLowercased(): void
    {
        $rules = $this->parser->parse('[{"source":" video ","field":" format ","operator":"EQ","values":["AV1"]}]');

        self::assertSame('video', $rules[0]['source']);
        self::assertSame('format', $rules[0]['field']);
        self::assertSame('eq', $rules[0]['operator']);
    }

    public function testUnknownConnectorNormalizesToAnd(): void
    {
        $rules = $this->parser->parse('[{"source":"video","field":"format","operator":"eq","values":["AV1"],"connector":"xor"}]');

        self::assertSame('and', $rules[0]['connector']);
    }

    public function testDisabledFlagIsPreserved(): void
    {
        $rules = $this->parser->parse('[{"source":"video","field":"format","operator":"eq","values":["AV1"],"enabled":false}]');

        self::assertFalse($rules[0]['enabled']);
    }

    public function testNumericValuesBecomeStrings(): void
    {
        $rules = $this->parser->parse('[{"source":"video","field":"width","operator":"gt","values":[1920]}]');

        self::assertSame(['1920'], $rules[0]['values']);
    }

    public function testFieldComparisonAndPercentageArePreserved(): void
    {
        $rules = $this->parser->parse('[{"source":"file","field":"file_size","operator":"percent_below_gte",'
            . '"values":[],"compare_to":{"source":"general","field":"file_size"},"percent":"50"}]');

        self::assertSame(['source' => 'general', 'field' => 'file_size'], $rules[0]['compare_to']);
        self::assertSame('50', $rules[0]['percent']);
        self::assertSame([], $rules[0]['values']);
    }

    public function testInvalidFieldComparisonRejectsTheWholeTemporaryFilter(): void
    {
        $result = $this->parserExpectingNotice()->parseWithErrors('[{"source":"file","field":"file_size","operator":"eq",'
            . '"values":["10"],"compare_to":{"source":"general","field":"file_size"}}]');

        self::assertSame([], $result['rules']);
        self::assertSame(
            ['Invalid field comparison: A field comparison cannot also contain values.'],
            $result['errors'],
        );
    }

    public function testPercentageOperatorWithoutOperandIsReportedAsAnInvalidComparison(): void
    {
        $result = $this->parserExpectingNotice()->parseWithErrors(
            '[{"source":"file","field":"file_size","operator":"percent_above_gte","values":[],"percent":"10"}]',
        );

        self::assertSame([], $result['rules']);
        self::assertSame(['Invalid field comparison: Select a comparison field.'], $result['errors']);
    }

    public function testIncompletePercentageComparisonDoesNotAssumeCompareToExists(): void
    {
        $result = $this->parserExpectingNotice()->parseWithErrors(
            '[{"field":"file_size","operator":"percent_above_gte","values":[],"percent":"10"}]',
        );

        self::assertSame([], $result['rules']);
        self::assertSame(['Select a comparison source, field, and operator.'], $result['errors']);
    }

    public function testComparisonCannotSmuggleTrustedCompilerProperties(): void
    {
        $result = $this->parserExpectingNotice()->parseWithErrors('[{"source":"file","field":"file_size","operator":"eq",'
            . '"values":[],"compare_to":{"source":"general","field":"file_size"},"expression":"1"}]');

        self::assertSame([], $result['rules']);
        self::assertSame(
            ['Invalid field comparison: A comparison rule contains unsupported properties.'],
            $result['errors'],
        );
    }

    public function testUnknownKeysAreDropped(): void
    {
        // resolved_lookup is the OUTPUT of name to id resolution and is trusted by the query
        // builder; a URL must never be able to supply it directly and skip the per-instance
        // connection scoping.
        $rules = $this->parser->parse(
            '[{"source":"mediamanager_title","field":"tags","operator":"eq","values":["Anime"],'
            . '"resolved_lookup":{"ids_by_type":{"sonarr":[1]},"connection_ids_by_type":{"sonarr":[1]}},'
            . '"id":"rule_abc"}]',
        );

        self::assertArrayNotHasKey('resolved_lookup', $rules[0]);
        self::assertArrayNotHasKey('id', $rules[0]);
    }

    // Malformed input to no filter + one notice

    public function testInvalidJsonIsRejected(): void
    {
        self::assertSame([], $this->parserExpectingNotice()->parse('[{"source":'));
    }

    public function testJsonObjectIsRejected(): void
    {
        self::assertSame([], $this->parserExpectingNotice()->parse('{"source":"video"}'));
    }

    public function testJsonScalarIsRejected(): void
    {
        self::assertSame([], $this->parserExpectingNotice()->parse('"video.format"'));
    }

    public function testNonObjectRuleIsRejected(): void
    {
        self::assertSame([], $this->parserExpectingNotice()->parse('["video.format"]'));
    }

    public function testRuleMissingSourceIsRejected(): void
    {
        self::assertSame([], $this->parserExpectingNotice()->parse('[{"field":"format","operator":"eq","values":["AV1"]}]'));
    }

    public function testRuleMissingOperatorIsRejected(): void
    {
        self::assertSame([], $this->parserExpectingNotice()->parse('[{"source":"video","field":"format","values":["AV1"]}]'));
    }

    public function testNonListValuesIsRejected(): void
    {
        self::assertSame([], $this->parserExpectingNotice()->parse('[{"source":"video","field":"format","operator":"eq","values":{"a":"b"}}]'));
    }

    public function testNestedArrayValueIsRejected(): void
    {
        self::assertSame([], $this->parserExpectingNotice()->parse('[{"source":"video","field":"format","operator":"eq","values":[["AV1"]]}]'));
    }

    // Caps

    public function testValueCapsAcceptTheirExactBoundaries(): void
    {
        $values = array_fill(0, TempFilterRuleParser::MAX_VALUES_PER_RULE, str_repeat('x', TempFilterRuleParser::MAX_VALUE_LENGTH));
        $json = json_encode([['source' => 'video', 'field' => 'format', 'operator' => ' eq ', 'values' => $values, 'connector' => ' OR ']], JSON_THROW_ON_ERROR);

        $result = $this->parser->parseWithErrors($json);
        self::assertSame([], $result['errors']);
        self::assertSame($values, $result['rules'][0]['values']);
        self::assertSame('eq', $result['rules'][0]['operator']);
        self::assertSame('or', $result['rules'][0]['connector']);
    }

    public function testDisabledComparisonRemainsEditableWithoutValidation(): void
    {
        $result = $this->parser->parseWithErrors('[{"source":"file","field":"file_size","operator":"eq","values":["10"],"enabled":false,"compare_to":{"source":"general","field":"file_size"}}]');

        self::assertSame([], $result['errors']);
        self::assertCount(1, $result['rules']);
        self::assertFalse($result['rules'][0]['enabled']);
        self::assertSame(['10'], $result['rules'][0]['values']);
    }

    public function testTooManyRulesIsRejectedWholesale(): void
    {
        $rule = '{"source":"video","field":"format","operator":"eq","values":["AV1"]}';
        $json = '[' . implode(',', array_fill(0, TempFilterRuleParser::MAX_RULES + 1, $rule)) . ']';

        // All-or-nothing: a truncated-to-the-cap filter would silently mean something else.
        self::assertSame([], $this->parserExpectingNotice()->parse($json));
    }

    /** The table puts these after "Filter could not be applied.", so they name no field and promise no partial filter. */
    public function testARejectedFilterIsNamedInWordsOfTheTable(): void
    {
        $errors = static fn(string $json): array => (new TempFilterRuleParser(self::createStub(LoggerInterface::class)))->parseWithErrors($json)['errors'];
        $rule = '{"source":"video","field":"format","operator":"eq","values":["AV1"]}';

        foreach (['not json', '{"a":1}', '["a"]', '[{"source":"video"}]'] as $json) {
            self::assertSame(['The temporary filter could not be read.'], $errors($json));
        }
        self::assertSame(
            ['The temporary filter has 25 rules, and the limit is 24.'],
            $errors('[' . implode(',', array_fill(0, TempFilterRuleParser::MAX_RULES + 1, $rule)) . ']'),
        );
        self::assertSame(
            ['A value of the temporary filter could not be read.'],
            $errors('[{"source":"video","field":"format","operator":"eq","values":[["nested"]]}]'),
        );
    }

    public function testRuleCountAtTheCapIsAccepted(): void
    {
        $rule = '{"source":"video","field":"format","operator":"eq","values":["AV1"]}';
        $json = '[' . implode(',', array_fill(0, TempFilterRuleParser::MAX_RULES, $rule)) . ']';

        self::assertCount(TempFilterRuleParser::MAX_RULES, $this->parser->parse($json));
    }

    public function testTooManyValuesIsRejected(): void
    {
        $values = implode(',', array_map(
            static fn(int $i): string => '"v' . $i . '"',
            range(0, TempFilterRuleParser::MAX_VALUES_PER_RULE),
        ));
        $json = '[{"source":"video","field":"format","operator":"eq","values":[' . $values . ']}]';

        self::assertSame([], $this->parserExpectingNotice()->parse($json));
    }

    public function testOverlongValueIsRejected(): void
    {
        $json = '[{"source":"video","field":"format","operator":"eq","values":["'
            . str_repeat('x', TempFilterRuleParser::MAX_VALUE_LENGTH + 1) . '"]}]';

        self::assertSame([], $this->parserExpectingNotice()->parse($json));
    }
}
