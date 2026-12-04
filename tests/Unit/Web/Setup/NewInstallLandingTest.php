<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Config\AppSettingsRepository;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Setup\NewInstallLanding;
use App\Web\Setup\SetupSavedSteps;
use App\Web\Setup\SetupStep;
use PHPUnit\Framework\TestCase;

/**
 * A new install's first page visit lands on Setup's Welcome, because no claim page stands in
 * front of it any more. A new install is one with no library and no saved Setup step.
 */
final class NewInstallLandingTest extends TestCase
{
    public function testANewInstallsHomePageOpensSetupsWelcome(): void
    {
        $response = $this->landing([], [])->redirect(new Request('GET', '/'));

        self::assertNotNull($response);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(SetupStep::Welcome->url(firstRun: true), $response->getHeaders()['Location'] ?? '');
    }

    public function testAPartialOrAFetchIsNeverSentAway(): void
    {
        $landing = $this->landing([], []);

        self::assertNull($landing->redirect(new Request('GET', '/', [], ['HX-Request' => 'true'])));
        self::assertNull($landing->redirect(new Request('GET', '/', [], ['Accept' => 'application/json'])));
    }

    public function testAnInstallWithALibraryOpensItsTable(): void
    {
        self::assertNull($this->landing(['a library'], [])->redirect(new Request('GET', '/')));
    }

    /** Start Setup on Welcome saves a step, so a person who began Setup and left is not sent back. */
    public function testAnInstallWithASavedSetupStepOpensItsTable(): void
    {
        self::assertNull($this->landing([], [SetupStep::Welcome->value])->redirect(new Request('GET', '/')));
    }

    /**
     * @param list<string> $libraries
     * @param list<string> $savedSteps
     */
    private function landing(array $libraries, array $savedSteps): NewInstallLanding
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn($libraries);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray(['value' => $savedSteps]));

        return new NewInstallLanding(
            $registry,
            new SetupSavedSteps($settings, new ResultHandler(self::createStub(LoggerInterface::class))),
        );
    }
}
