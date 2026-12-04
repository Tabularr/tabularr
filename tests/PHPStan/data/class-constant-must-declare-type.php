<?php

declare(strict_types=1);

namespace Tests\PHPStan\Data\ClassConstantTypes;

const GLOBAL_TEXT = 'global';

class UntypedClass
{
    public const CLASS_TEXT = 'text';
    protected const CLASS_NUMBER = 3;
    private const FIRST = 'first',
        SECOND = 'second';
    final public const CLASS_FINAL = true;
    const lowerNamed = false;
}

interface UntypedInterface
{
    public const INTERFACE_TEXT = 'interface';
}

trait UntypedTrait
{
    public const TRAIT_TEXT = 'trait';
}

enum UntypedEnum: string
{
    case Ready = 'ready';

    public const DEFAULT_CASE = self::Ready;
    public const self TYPED_CASE = self::Ready;
}

$anonymous = new class {
    public const ANONYMOUS_TEXT = 'anonymous';
    public const string TYPED_TEXT = 'typed';
};

class TypedConstants
{
    public const string TEXT = 'text', OTHER_TEXT = 'other';
    protected const int NUMBER = 3;
    private const float RATIO = 1.5;
    final public const bool ENABLED = true;
    public const array VALUES = ['text'];
    public const UntypedEnum ENUM_VALUE = UntypedEnum::Ready;
}

class UsesUntypedTrait
{
    use UntypedTrait;
}

trait TypedTrait
{
    public const string TEXT = 'trait';
}

interface TypedInterface
{
    public const string TEXT = 'interface';
}
