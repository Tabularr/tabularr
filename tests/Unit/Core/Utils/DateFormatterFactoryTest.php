<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Local Format writes in the browser's language only on a formatter built for that browser.
 *
 * A worker process keeps one factory for thousands of requests, so these run several browsers
 * through a single factory and read each answer in turn.
 */
#[RequiresPhpExtension('intl')]
final class DateFormatterFactoryTest extends TestCase
{
    private const int MAY_31_2026 = 1780237320;
    private const string GERMAN = '31.05.2026, 14:22';
    private const string FRENCH = '31 mai 2026, 14:22';

    private string $serverLocale;

    protected function setUp(): void
    {
        $this->serverLocale = \Locale::getDefault();
        \Locale::setDefault('en_US');
    }

    protected function tearDown(): void
    {
        \Locale::setDefault($this->serverLocale);
        unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
    }

    public function testOneFactoryAnswersEachBrowserInItsOwnLanguage(): void
    {
        $factory = $this->factory();

        self::assertSame(self::GERMAN, $factory->forBrowser('de-DE,de;q=0.9,en;q=0.8')->event(self::MAY_31_2026));
        self::assertSame(self::FRENCH, $factory->forBrowser('fr')->event(self::MAY_31_2026));
        self::assertSame($this->server(), $factory->forBrowser('')->event(self::MAY_31_2026));
        self::assertSame(self::GERMAN, $factory->forBrowser('de')->event(self::MAY_31_2026));
    }

    public function testALaterBrowserLeavesAnEarlierFormatterAndTheServerLocaleAlone(): void
    {
        $factory = $this->factory();
        $german = $factory->forBrowser('de');

        $factory->forBrowser('fr');

        self::assertSame(self::GERMAN, $german->event(self::MAY_31_2026));
        self::assertSame('en_US', \Locale::getDefault());
    }

    /** create() carries no browser's language, even inside a web request that has one. */
    public function testCreateIgnoresABrowserHeaderOnTheCurrentRequest(): void
    {
        $factory = $this->factory();
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-DE';
        $factory->forBrowser('de-DE');

        self::assertSame($this->server(), $factory->create()->event(self::MAY_31_2026));
    }

    /** @return iterable<string, array{string}> */
    public static function headersNamingNoKnownLanguage(): iterable
    {
        yield 'no header' => [''];
        yield 'any language' => ['*'];
        yield 'an unknown language' => ['zz-QQ'];
        yield 'markup' => ['x"><script>'];
        yield 'an oversized value' => [str_repeat('a', 400)];
    }

    #[DataProvider('headersNamingNoKnownLanguage')]
    public function testAHeaderNamingNoKnownLanguageIsTheServersLanguage(string $header): void
    {
        self::assertSame($this->server(), $this->factory()->forBrowser($header)->event(self::MAY_31_2026));
    }

    public function testAnotherTimeFormatIgnoresTheHeader(): void
    {
        $formatter = $this->factory(DateFormatter::FORMAT_ISO)->forBrowser('de');

        self::assertSame('2026-05-31 14:22:00', $formatter->event(self::MAY_31_2026));
    }

    /** The factory lives as long as the worker, so a writable property is where a language could stay. */
    public function testTheFactoryHasNoPropertyARequestCouldWrite(): void
    {
        foreach ((new \ReflectionClass(DateFormatterFactory::class))->getProperties() as $property) {
            self::assertTrue($property->isReadOnly(), $property->getName() . ' can be written after boot.');
        }
    }

    private function server(): string
    {
        return (string) (new \IntlDateFormatter(
            'en_US',
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT,
            new \DateTimeZone('UTC'),
        ))->format(self::MAY_31_2026);
    }

    private function factory(string $format = DateFormatter::FORMAT_LOCALE): DateFormatterFactory
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.date_format' ? $format : 'UTC',
        );

        return new DateFormatterFactory($config, new AutomaticSettings());
    }
}
