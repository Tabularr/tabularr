<?php

declare(strict_types=1);

namespace App\RequestJsonFixtures;

use App\Core\Utils\Json;
use App\Web\Http\Request;

final class FlaggedController
{
    public function __construct(private readonly FieldReader $reader, private readonly Parser $parser) {}

    public function direct(Request $request): void
    {
        Json::decodeValue($request->getStringInput('names'), $error);
        Json::decodeArrayOrEmpty(trim($request->getStringQuery('ids')));
        json_decode((string) $request->getInputParam('rows'), true);
    }

    public function throughVariables(Request $request): void
    {
        $raw = trim($request->getStringInput('changes'));
        $copy = $raw;
        Json::decodeObjectOrEmpty($copy);
        $body = $request->getBodyParams();
        foreach ($body['library'] ?? [] as $posted) {
            Json::decodeValue((string) $posted, $error);
        }
    }

    public function throughHelpers(Request $request): void
    {
        self::helper($request->getInputParam('exceptions'));
        $this->reader->read($request->getStringInput('file'));
        $this->parser->parse($request->getStringInput('set_json'));
        $value = $request->getStringInput('json');
        $this->forward($value);
    }

    private static function helper(mixed $raw): void
    {
        Json::decodeValue(\App\Core\Utils\Cast::toString($raw), $error);
    }

    private function forward(string $value): void
    {
        $this->reader->read($value);
    }
}

final class FieldReader
{
    public function read(string $json): mixed
    {
        return Json::decodeValue(Json::withoutBom($json), $error);
    }
}

interface Parser
{
    public function parse(string $json): mixed;
}

final class JsonParser implements Parser
{
    public function parse(string $json): mixed
    {
        return Json::decodeStored($json, $error);
    }
}

/** S1 as it was before its fix: the filter of a link is kept in a property and decoded by another class. */
final class QueryState
{
    public string $tempFiltersRaw = '';

    public static function fromRequest(Request $request): self
    {
        $self = new self();
        $self->tempFiltersRaw = trim($request->getStringQuery('temp_filters', ''));

        return $self;
    }
}

final class ContextResolver
{
    public function __construct(private readonly TempFilterParser $parser) {}

    /** @return array<array-key, mixed> */
    public function resolve(QueryState $state): array
    {
        return $this->parser->parseWithErrors($state->tempFiltersRaw);
    }
}

final class TempFilterParser
{
    /** @return array<array-key, mixed> */
    public function parseWithErrors(string $rawJson): array
    {
        $raw = trim($rawJson);

        return Json::decodeArrayOrEmpty($raw);
    }
}

/** A value object that takes the request's value through its constructor, and one through a setter. */
final class PostedFilters
{
    private string $draft = '';

    public function __construct(public readonly string $rules) {}

    public function keep(string $draft): void
    {
        $this->draft = $draft;
    }

    public function draft(): mixed
    {
        return Json::decodeValue($this->draft, $error);
    }
}

final class ThroughPropertiesAndReturns
{
    private string $raw = '';

    public function properties(Request $request, PostedFilters $filters): void
    {
        $posted = new PostedFilters($request->getStringInput('rules'));
        Json::decodeValue($posted->rules, $error);
        Json::decodeValue($filters->rules, $error);
        $filters->keep($request->getStringInput('draft'));
        $this->raw = $request->getStringQuery('raw');
    }

    public function later(): void
    {
        Json::decodeValue($this->raw, $error);
    }

    public function returns(Request $request): void
    {
        Json::decodeValue($this->rawFilter($request), $error);
        $cleaned = self::cleaned($request->getStringInput('cleaned'));
        Json::decodeValue($cleaned, $error);
        Json::decodeValue(strtr($request->getStringInput('quoted'), ["'" => '"']), $error);
        Json::decodeValue(str_replace("'", '"', $request->getStringInput('replaced')), $error);
    }

    private function rawFilter(Request $request): string
    {
        return $request->getStringQuery('filter');
    }

    private static function cleaned(string $value): string
    {
        return strtr($value, ["\u{FEFF}" => '']);
    }
}

/** The superglobals a request fills are request values, as the methods of Request are. */
final class FromSuperglobals
{
    public function read(): void
    {
        Json::decodeValue($_GET['filters'] ?? '', $error);
        $rules = $_POST['rules'];
        Json::decodeValue($rules, $error);
        Json::decodeValue((string) $_REQUEST['any'], $error);
        Json::decodeValue((string) $_COOKIE['layout'], $error);
        Json::decodeValue((string) $_FILES['upload']['name'], $error);
    }
}

/** Each way a variable keeps the value: a `??`, text built around it, `.=`, a reference, and every text function. */
final class ThroughEveryTextShape
{
    public function shapes(Request $request): void
    {
        $either = $request->getStringInput('first') ?? $request->getStringInput('second');
        Json::decodeValue($either, $error);
        $wrapped = '[' . $request->getStringInput('list') . ']';
        Json::decodeValue($wrapped, $error);
        $grown = '[';
        $grown .= $request->getStringInput('more');
        Json::decodeValue($grown, $error);
        $posted = $request->getStringInput('referenced');
        $alias = &$posted;
        Json::decodeValue($alias, $error);
        Json::decodeValue(ltrim($request->getStringInput('a')), $error);
        Json::decodeValue(rtrim($request->getStringInput('b')), $error);
        Json::decodeValue(strval($request->getInputParam('c')), $error);
        Json::decodeValue(base64_decode($request->getStringInput('d')), $error);
        Json::decodeValue(urldecode($request->getStringInput('e')), $error);
        Json::decodeValue(rawurldecode($request->getStringInput('f')), $error);
        Json::decodeValue(mb_convert_encoding($request->getStringInput('g'), 'UTF-8'), $error);
        Json::decodeValue(substr($request->getStringInput('h'), 1), $error);
        Json::decodeValue(strtolower($request->getStringInput('i')), $error);
        Json::decodeValue(stripslashes($request->getStringInput('j')), $error);
        Json::decodeValue(str_ireplace('a', 'b', $request->getStringInput('k')), $error);
        Json::decodeValue((string) preg_replace('~x~', 'y', $request->getStringInput('l')), $error);
        Json::decodeValue(strtr('{"name":NAME}', ['NAME' => $request->getStringInput('m')]), $error);
        Json::decodeValue(\App\Core\Utils\RowCast::string($request->getInputParam('n')), $error);
        Json::decodeStoredArrayOrEmpty($request->getStringInput('o'));
    }

    /** A closure shares the variables of the function around it. */
    public function closures(Request $request): void
    {
        $value = $request->getStringInput('captured');
        $decode = static function () use ($value): mixed {
            return Json::decodeValue($value, $error);
        };
        $arrow = static fn(): mixed => Json::decodeValue($value, $error);
        array_map(static fn(Request $each): mixed => Json::decodeValue($each->getStringInput('each'), $error), [$request]);
    }

    /** A method a parent class declares is followed into the subclass that decodes. */
    public function throughAParent(Request $request, BaseDocumentReader $reader): void
    {
        $reader->readDocument($request->getStringInput('document'));
    }
}

abstract class BaseDocumentReader
{
    abstract public function readDocument(string $json): mixed;
}

final class StoredDocumentReader extends BaseDocumentReader
{
    public function readDocument(string $json): mixed
    {
        return Json::decodeStored($json, $error);
    }
}

/** A call given the value by name after another argument, and a value taken apart by destructuring. */
final class ByNameAndDestructured
{
    public function byName(Request $request): void
    {
        Json::decodeValue(error: $error, value: $request->getStringInput('named'));
        json_decode(flags: 0, json: $request->getStringInput('named_json'));
        Json::decodeValue(trim(characters: ' ', string: $request->getStringInput('trimmed')), $error);
        Json::decodeValue(\App\Core\Utils\Cast::toString(default: '', value: $request->getInputParam('cast')), $error);
    }

    public function destructured(Request $request): void
    {
        [$first] = [$request->getStringInput('list')];
        Json::decodeValue($first, $error);
        ['k' => $second] = ['k' => $request->getStringInput('keyed')];
        Json::decodeValue($second, $error);
        [[$nested]] = [[$request->getStringInput('nested')]];
        Json::decodeValue($nested, $error);
        list($old) = [$request->getStringInput('list_call')];
        Json::decodeValue($old, $error);
        foreach ([[$request->getStringInput('pairs')]] as [$pair]) {
            Json::decodeValue($pair, $error);
        }
    }
}
