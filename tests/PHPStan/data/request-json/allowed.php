<?php

declare(strict_types=1);

namespace App\RequestJsonFixtures;

use App\Core\Http\RequestJson;
use App\Core\Utils\Json;
use App\Web\Http\Request;

final class AllowedController
{
    public function __construct(private readonly RowStore $rows) {}

    public function throughTheDecoder(Request $request): void
    {
        RequestJson::decodeValue($request->getStringInput('names'), $error);
        $raw = $request->getStringInput('ids');
        RequestJson::decodeArrayOrEmpty($raw);
    }

    /** A row found by an id from the request is the app's own data. */
    public function aRowFoundByAnId(Request $request): void
    {
        $row = $this->rows->find($request->getIntInput('id'));
        Json::decodeValue($row, $error);
        Json::decodeValue($this->rows->find($request->getIntInput('id')), $error);
    }

    /** A value that only shares a name with a request read elsewhere is not followed across functions. */
    public function aStoredDocument(): void
    {
        $raw = $this->rows->find(1);
        Json::decodeValue($raw, $error);
        $this->rows->decode('{"a":1}');
    }

    /** Whether a field was sent decides nothing about what is decoded. */
    public function aConditionFromTheRequest(Request $request): void
    {
        $document = $request->isHtmx() ? $this->rows->find(1) : '[]';
        Json::decodeValue($document, $error);
    }
}

final class RowStore
{
    public function find(int $id): string
    {
        return '{"id":' . $id . '}';
    }

    public function decode(string $json): mixed
    {
        return Json::decodeValue($json, $error);
    }
}

/** Properties and returns that hold the app's own data, or only a number made from a request's value, are not followed. */
final class OwnDataThroughPropertiesAndReturns
{
    private string $stored = '';

    public function __construct(private readonly RowStore $rows) {}

    public function properties(): void
    {
        $this->stored = $this->rows->find(1);
        Json::decodeValue($this->stored, $error);
        $kept = new KeptDocument($this->rows->find(2));
        Json::decodeValue($kept->document, $error);
    }

    public function returns(Request $request): void
    {
        Json::decodeValue($this->document(), $error);
        Json::decodeValue(self::lengthOf($request->getStringInput('name')), $error);
    }

    private function document(): string
    {
        return $this->rows->find(3);
    }

    private static function lengthOf(string $value): string
    {
        return (string) strlen($value);
    }
}

final class KeptDocument
{
    public function __construct(public readonly string $document) {}
}

/** A message built around a request's value, such as a failure that names a path, is no value from the request. */
final class MessageKeeper
{
    private string $output = '';

    public function run(string $command): void
    {
        $this->output = 'Could not start ' . $command;
    }

    public function output(): string
    {
        return $this->output;
    }

    public function describe(Request $request): void
    {
        $this->run($request->getStringInput('path'));
        Json::decodeValue($this->output(), $error);
        Json::decodeValue(self::sentence($request->getStringInput('name')), $error);
    }

    private static function sentence(string $name): string
    {
        return "Nothing is named {$name}.";
    }
}

/** A class with a private constructor makes its values through its own factory, which takes a name from a closed list. */
final class SourceName
{
    private function __construct(public readonly string $value) {}

    public static function from(string $value): self
    {
        return new self(in_array($value, ['servarr', 'nfo'], true) ? $value : 'nfo');
    }

    public static function chosen(Request $request): mixed
    {
        return Json::decodeValue(self::from($request->getStringInput('source'))->value, $error);
    }
}

/** A closure's own return is not the return of the function around it, and a number carries no JSON. */
final class ClosureReturnsAndNumbers
{
    public function __construct(private readonly RowStore $rows) {}

    public function document(Request $request): string
    {
        $later = static function () use ($request): string {
            return $request->getStringInput('closure');
        };

        return $this->rows->find(4);
    }

    public function decodeIt(Request $request): void
    {
        Json::decodeValue($this->document($request), $error);
        Json::decodeValue((string) count($request->getBodyParams()), $error);
        Json::decodeValue($this->byNumber($request->getIntInput('id')), $error);
    }

    private function byNumber(int $id): string
    {
        return (string) $id;
    }
}
