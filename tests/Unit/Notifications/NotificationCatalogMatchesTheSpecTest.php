<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Notifications\NotificationEventType;
use App\Tasks\Batch\Results\MediaMutationKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * Holds the event catalog to the `webhooks` section of `api/openapi.yaml`: one entry per type,
 * named by the type, with the option name as its summary and an example its schema accepts.
 */
final class NotificationCatalogMatchesTheSpecTest extends TestCase
{
    public function testEveryTypeIsAWebhookOfTheSameName(): void
    {
        $types = array_map(static fn(NotificationEventType $type): string => $type->value, NotificationEventType::cases());

        self::assertSame($types, array_keys(self::webhooks()));
        self::assertSame($types, self::schema('NotificationEventType')['enum'] ?? null);
    }

    public function testEachWebhookIsSummarizedByItsOptionName(): void
    {
        foreach (NotificationEventType::subscribable() as $type) {
            self::assertSame($type->optionName(), self::operation($type)['summary'] ?? null, $type->value);
        }
        self::assertNotContains(NotificationEventType::Test, NotificationEventType::subscribable());
    }

    /** Each type's schema pins `type` to its own value, so a body of another type is refused. */
    public function testEachWebhookSchemaAcceptsOnlyItsOwnType(): void
    {
        foreach (NotificationEventType::cases() as $type) {
            $pointer = self::schemaPointer($type);
            $examples = 0;
            foreach (self::rawExamples($type) as $example) {
                self::assertSame([], OpenApiResponseValidator::schemaErrors($example, $pointer), $type->value);
                $retyped = clone $example;
                $retyped->type = $type === NotificationEventType::Test ? 'task.failed' : 'test';
                self::assertNotSame([], OpenApiResponseValidator::schemaErrors($retyped, $pointer), $type->value . ' accepted another type.');
                $silent = clone $example;
                $silent->message = '';
                self::assertNotSame([], OpenApiResponseValidator::schemaErrors($silent, $pointer), $type->value . ' accepted an empty message.');
                $examples++;
            }
            self::assertGreaterThan(0, $examples, $type->value . ' has no example.');
        }
    }

    /** `file.changed` names its change by the task engine's own vocabulary. */
    public function testTheFileChangeKindsAreTheMutationKinds(): void
    {
        $data = self::schema('FileChangedNotificationData');
        $change = is_array($data['properties'] ?? null) && is_array($data['properties']['change'] ?? null) ? $data['properties']['change'] : [];

        self::assertSame(
            array_map(static fn(MediaMutationKind $kind): string => $kind->value, MediaMutationKind::cases()),
            $change['enum'] ?? null,
        );
        self::assertSame($change['enum'] ?? null, array_keys(is_array($change['x-enum-descriptions'] ?? null) ? $change['x-enum-descriptions'] : []));
    }

    /** @return array<string, mixed> */
    private static function webhooks(): array
    {
        $webhooks = OpenApiResponseValidator::document()['webhooks'] ?? null;
        self::assertIsArray($webhooks, 'api/openapi.yaml has no webhooks section.');

        /** @var array<string, mixed> $webhooks */
        return $webhooks;
    }

    /** @return array<string, mixed> */
    private static function operation(NotificationEventType $type): array
    {
        $item = self::webhooks()[$type->value] ?? null;
        self::assertIsArray($item, 'api/openapi.yaml has no webhook ' . $type->value);
        $operation = $item['post'] ?? null;
        self::assertIsArray($operation, $type->value . ' is not a POST.');

        /** @var array<string, mixed> $operation */
        return $operation;
    }

    private static function schemaPointer(NotificationEventType $type): string
    {
        return '/webhooks/' . $type->value . '/post/requestBody/content/application~1json/schema';
    }

    /** @return list<\stdClass> */
    private static function rawExamples(NotificationEventType $type): array
    {
        $examples = OpenApiResponseValidator::rawDocument();
        foreach (['webhooks', $type->value, 'post', 'requestBody', 'content', 'application/json', 'examples'] as $segment) {
            self::assertInstanceOf(\stdClass::class, $examples);
            $examples = $examples->{$segment} ?? null;
        }
        self::assertInstanceOf(\stdClass::class, $examples, $type->value . ' has no examples.');

        $values = [];
        foreach (get_object_vars($examples) as $example) {
            self::assertInstanceOf(\stdClass::class, $example);
            self::assertInstanceOf(\stdClass::class, $example->value);
            $values[] = $example->value;
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private static function schema(string $name): array
    {
        $components = OpenApiResponseValidator::document()['components'] ?? null;
        self::assertIsArray($components);
        $schemas = $components['schemas'] ?? null;
        self::assertIsArray($schemas);
        $schema = $schemas[$name] ?? null;
        self::assertIsArray($schema, 'api/openapi.yaml has no schema ' . $name);

        /** @var array<string, mixed> $schema */
        return $schema;
    }
}
