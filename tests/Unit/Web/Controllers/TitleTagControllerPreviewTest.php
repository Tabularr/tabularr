<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\Web\Controllers\TitleTagController;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class TitleTagControllerPreviewTest extends TestCase
{
    public function testAdHocPreviewReturnsConditionValidationError(): void
    {
        $controller = (new ReflectionClass(TitleTagController::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($controller, 'ruleConditionValidator'))->setValue(
            $controller,
            new TitleTagRuleConditionValidator(),
        );
        $request = new Request('POST', '/ui/tags/rules/preview', body: [
            'conditions_json' => json_encode([
                ['source' => 'title', 'field' => 'kind', 'operator' => 'contains'],
            ], JSON_THROW_ON_ERROR),
            'file_match_mode' => 'any_file',
        ]);

        $response = $controller->previewRule($request);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Condition row 1', $response->getBody());
        self::assertStringContainsString('title.kind', $response->getBody());
        self::assertStringContainsString('contains', $response->getBody());
    }
}
