<?php

declare(strict_types=1);

namespace Solo\Container\Internal;

use ReflectionNamedType;
use ReflectionParameter;
use Solo\Container\Attribute\Inject;
use Solo\Container\Attribute\Lazy;
use Solo\Container\Exceptions\ContainerException;

/**
 * A constructor parameter as the container sees it, read from reflection.
 *
 * @internal
 */
final readonly class Parameter
{
    public ?string $id;
    public bool $lazy;
    public bool $optional;
    public bool $variadic;

    private string $name;
    private bool $nullable;
    private ?ReflectionParameter $default;

    private function __construct(ReflectionParameter $param, public ?string $type, private string $class)
    {
        $this->name = $param->getName();
        $this->nullable = $param->allowsNull();
        $this->lazy = $param->getAttributes(Lazy::class) !== [];
        $this->variadic = $param->isVariadic();

        // Only a default expression needs reflection again when the class is built.
        $this->default = $param->isDefaultValueAvailable() ? $param : null;
        $this->optional = $this->variadic || $this->default !== null;

        try {
            $this->id = ($param->getAttributes(Inject::class)[0] ?? null)?->newInstance()->id;
        } catch (\Error $e) {
            throw new ContainerException(
                "Invalid #[Inject] on {$this->description()}: {$e->getMessage()}.",
                0,
                $e
            );
        }
    }

    /**
     * @param class-string $declaringClass
     * @throws ContainerException
     */
    public static function fromReflection(ReflectionParameter $param, string $declaringClass): string|self
    {
        $type = self::classType($param, $declaringClass);
        if ($type !== null && !$param->isOptional() && !$param->getAttributes()) {
            return $type;
        }

        return new self($param, $type, $declaringClass);
    }

    /** @throws ContainerException */
    public function checked(string $id, mixed $value): mixed
    {
        $type = $this->type;
        if ($type === null || $value instanceof $type || ($value === null && $this->nullable)) {
            return $value;
        }

        throw new ContainerException(
            "Service '$id' injected into {$this->description()} is " . get_debug_type($value) . ", not $type."
        );
    }

    /** The default value, evaluated on each call as PHP does: `= new Foo()` yields a new Foo. */
    public function defaultValue(): mixed
    {
        if ($this->default === null) {
            throw new ContainerException("Cannot resolve parameter {$this->description()}.");
        }

        return $this->default->getDefaultValue();
    }

    /** How errors name the parameter: '$name' in class 'Foo'. */
    public function description(): string
    {
        return "'\${$this->name}' in class '$this->class'";
    }

    /**
     * The class or interface a parameter is typed with, or null for an untyped,
     * builtin, union or intersection type.
     *
     * @param class-string $declaringClass
     */
    private static function classType(ReflectionParameter $param, string $declaringClass): ?string
    {
        $type = $param->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        $name = $type->getName();

        // `self` and `parent` are relative to the declaring class, not class names of their own.
        return match (strtolower($name)) {
            'self' => $declaringClass,
            'parent' => get_parent_class($declaringClass) ?: null,
            default => $name,
        };
    }
}
