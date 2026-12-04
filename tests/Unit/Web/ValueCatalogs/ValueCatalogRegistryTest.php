<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\ValueCatalogProvider;
use App\Web\ValueCatalogs\ValueCatalogRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ValueCatalogRegistryTest extends TestCase
{
    public function testEveryCatalogHasExactlyOneProviderClass(): void
    {
        $servedBy = [];
        foreach (glob(dirname(__DIR__, 4) . '/src/Web/ValueCatalogs/*.php') ?: [] as $file) {
            $class = 'App\\Web\\ValueCatalogs\\' . basename($file, '.php');
            self::assertTrue(class_exists($class) || interface_exists($class), $class);
            $reflection = new ReflectionClass($class);
            if ($reflection->isInterface() || !$reflection->implementsInterface(ValueCatalogProvider::class)) {
                continue;
            }
            $provider = $reflection->newInstanceWithoutConstructor();
            self::assertInstanceOf(ValueCatalogProvider::class, $provider);
            $servedBy[$provider->catalog()->value][] = $class;
        }

        foreach (ValueCatalog::cases() as $catalog) {
            self::assertCount(1, $servedBy[$catalog->value] ?? [], $catalog->value . ' needs exactly one provider.');
        }
        self::assertCount(count(ValueCatalog::cases()), $servedBy);
    }

    public function testThePayloadKeepsLibraryValuesTheSuppliedListHoldsInItsSpelling(): void
    {
        $registry = $this->registry($this->provider(
            ValueCatalog::SubtitleLanguage,
            [new CatalogEntry('en', 'English', ['eng']), new CatalogEntry('ja', 'Japanese'), new CatalogEntry('en-US', 'English')],
            Result::successWithArray([' JA ', 'QAA', 'EN', ' en ', 'EN-us']),
        ));

        self::assertSame(
            [
                'entries' => [
                    ['value' => 'en', 'label' => 'English', 'aliases' => ['eng']],
                    ['value' => 'ja', 'label' => 'Japanese', 'aliases' => []],
                    ['value' => 'en-US', 'label' => 'English', 'aliases' => []],
                ],
                'library' => ['ja', 'en', 'en-US'],
            ],
            $registry->payload(ValueCatalog::SubtitleLanguage),
        );
    }

    public function testACatalogWithNoLibrarySourceServesNull(): void
    {
        $registry = $this->registry($this->provider(ValueCatalog::AudioCodec, [new CatalogEntry('dca', 'DTS')], null));

        $payload = $registry->payload(ValueCatalog::AudioCodec);

        self::assertNotNull($payload);
        self::assertArrayHasKey('library', $payload);
        self::assertNull($payload['library']);
    }

    public function testDuplicateCaseVariantsUseTheFirstSuppliedSpelling(): void
    {
        $registry = $this->registry($this->provider(
            ValueCatalog::SubtitleLanguage,
            [new CatalogEntry('en-US', 'English'), new CatalogEntry('EN-us', 'English variant')],
            Result::successWithArray([' EN-US ', 'en-us']),
        ));

        $payload = $registry->payload(ValueCatalog::SubtitleLanguage);

        self::assertNotNull($payload);
        self::assertSame(['en-US'], $payload['library']);
        self::assertSame([
            ['value' => 'en-US', 'label' => 'English', 'aliases' => []],
            ['value' => 'EN-us', 'label' => 'English variant', 'aliases' => []],
        ], $payload['entries']);
    }

    public function testOnlyACatalogOfIdsCarriesHideValues(): void
    {
        $registry = $this->registry(
            $this->provider(ValueCatalog::Connection, [new CatalogEntry('3', 'Sonarr Main')], null),
            $this->provider(ValueCatalog::TitleTag, [new CatalogEntry('dont-encode', "Don't Encode")], null),
        );

        self::assertTrue($registry->payload(ValueCatalog::Connection)['hideValues'] ?? false);
        self::assertArrayNotHasKey('hideValues', $registry->payload(ValueCatalog::TitleTag) ?? []);
        self::assertSame('Removed Connection', $registry->payload(ValueCatalog::Connection)['gone'] ?? null);
        self::assertArrayNotHasKey('gone', $registry->payload(ValueCatalog::TitleTag) ?? []);
    }

    public function testAFailedLibraryReadIsLoggedAndServedEmpty(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('log');
        $registry = new ValueCatalogRegistry(
            [$this->provider(ValueCatalog::ChannelLayout, [new CatalogEntry('L R', 'Stereo')], Result::databaseFailure('locked'))],
            new ResultHandler($logger),
        );

        self::assertSame([], $registry->payload(ValueCatalog::ChannelLayout)['library'] ?? null);
    }

    public function testACatalogWithNoProviderHasNoPayload(): void
    {
        $registry = $this->registry();

        self::assertNull($registry->provider(ValueCatalog::TitleTag));
        self::assertNull($registry->payload(ValueCatalog::TitleTag));
    }

    private function registry(ValueCatalogProvider ...$providers): ValueCatalogRegistry
    {
        return new ValueCatalogRegistry(array_values($providers), new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    /**
     * @param list<CatalogEntry> $entries
     * @param Result<list<string>>|null $library
     */
    private function provider(ValueCatalog $catalog, array $entries, ?Result $library): ValueCatalogProvider
    {
        return new readonly class ($catalog, $entries, $library) implements ValueCatalogProvider {
            /**
             * @param list<CatalogEntry> $entries
             * @param Result<list<string>>|null $library
             */
            public function __construct(private ValueCatalog $catalog, private array $entries, private ?Result $library) {}

            public function catalog(): ValueCatalog
            {
                return $this->catalog;
            }

            public function supplied(): array
            {
                return $this->entries;
            }

            public function library(): ?Result
            {
                return $this->library;
            }
        };
    }
}
