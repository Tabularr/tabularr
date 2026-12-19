<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions\OpeningRules;

use App\Core\Utils\NameMark;
use App\Library\Extensions\OpeningRules\OpeningChoice;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use PHPUnit\Framework\TestCase;

final class OpeningChoiceTest extends TestCase
{
    // validated()

    public function testValidatedBuildsAView(): void
    {
        $result = OpeningChoice::validated(OpeningChoiceKind::Preview);

        self::assertTrue($result->isSuccess());
        self::assertSame(OpeningChoiceKind::Preview, $result->getValue()->kind);
    }

    public function testValidatedRefusesAFallbackOnAView(): void
    {
        $result = OpeningChoice::validated(OpeningChoiceKind::Preview, browserFallback: OpeningChoiceKind::Preview);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('no browser fallback', $result->getMessage());
    }

    public function testValidatedRefusesANonViewFallback(): void
    {
        $result = OpeningChoice::validated(OpeningChoiceKind::DefaultApp, browserFallback: OpeningChoiceKind::Ask);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString(NameMark::fromStars('must be *Preview* or *Edit Subtitles*'), $result->getMessage());
    }

    public function testValidatedRefusesAUserAppWithNoName(): void
    {
        $result = OpeningChoice::validated(OpeningChoiceKind::UserApp, '');

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString('Choose an app', $result->getMessage());
    }

    public function testValidatedKeepsTheNameOnlyForUserApp(): void
    {
        $result = OpeningChoice::validated(OpeningChoiceKind::DefaultApp, 'VLC');

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue()->userAppName);
    }

    public function testValidatedBuildsAUserApp(): void
    {
        $result = OpeningChoice::validated(OpeningChoiceKind::UserApp, 'VLC', OpeningChoiceKind::Preview);

        self::assertTrue($result->isSuccess());
        $choice = $result->getValue();
        self::assertSame('VLC', $choice->userAppName);
        self::assertSame(OpeningChoiceKind::Preview, $choice->browserFallback);
    }

    // fromArray() / toArray() round trip

    public function testFromArrayRoundTripsAView(): void
    {
        $choice = OpeningChoice::validated(OpeningChoiceKind::SubtitleManager)->getValue();

        $decoded = OpeningChoice::fromArray($choice->toArray());

        self::assertEquals($choice, $decoded);
    }

    public function testFromArrayRoundTripsADefaultAppWithFallback(): void
    {
        $choice = OpeningChoice::validated(OpeningChoiceKind::DefaultApp, browserFallback: OpeningChoiceKind::Preview)->getValue();

        self::assertEquals($choice, OpeningChoice::fromArray($choice->toArray()));
    }

    public function testFromArrayRoundTripsAUserApp(): void
    {
        $choice = OpeningChoice::validated(OpeningChoiceKind::UserApp, 'Handbrake', OpeningChoiceKind::Preview)->getValue();

        self::assertEquals($choice, OpeningChoice::fromArray($choice->toArray()));
    }

    public function testFromArrayDefaultsAnUnknownKindToDefaultApp(): void
    {
        $choice = OpeningChoice::fromArray(['kind' => 'launch-missiles']);

        self::assertSame(OpeningChoiceKind::DefaultApp, $choice->kind);
        self::assertNull($choice->browserFallback);
    }

    public function testFromArrayDefaultsAUserAppWithNoNameToDefaultApp(): void
    {
        $choice = OpeningChoice::fromArray(['kind' => 'user_app']);

        self::assertSame(OpeningChoiceKind::DefaultApp, $choice->kind);
    }

    public function testFromArrayDropsAFallbackThatIsNotAView(): void
    {
        $choice = OpeningChoice::fromArray(['kind' => 'default_app', 'browser_fallback' => 'ask']);

        self::assertNull($choice->browserFallback);
    }

    public function testFromArrayDropsAFallbackOnAView(): void
    {
        $choice = OpeningChoice::fromArray(['kind' => 'preview', 'browser_fallback' => 'subtitle_manager']);

        self::assertNull($choice->browserFallback);
    }

    public function testFromArrayOnAnEmptyRowIsDefaultAppWithNoFallback(): void
    {
        $choice = OpeningChoice::fromArray([]);

        self::assertSame(OpeningChoiceKind::DefaultApp, $choice->kind);
        self::assertSame('', $choice->userAppName);
        self::assertNull($choice->browserFallback);
    }

    // toArray() shape

    public function testToArrayOmitsUserAppNameForNonUserAppChoices(): void
    {
        $choice = OpeningChoice::validated(OpeningChoiceKind::DefaultApp)->getValue();

        self::assertArrayNotHasKey('user_app_name', $choice->toArray());
    }

    public function testToArrayOmitsBrowserFallbackForViews(): void
    {
        $choice = OpeningChoice::validated(OpeningChoiceKind::Preview)->getValue();

        self::assertArrayNotHasKey('browser_fallback', $choice->toArray());
    }

    public function testToArrayCarriesANullBrowserFallbackExplicitlyForDesktopOnlyChoices(): void
    {
        $choice = OpeningChoice::validated(OpeningChoiceKind::Ask)->getValue();

        $data = $choice->toArray();
        self::assertArrayHasKey('browser_fallback', $data);
        self::assertNull($data['browser_fallback']);
    }
}
