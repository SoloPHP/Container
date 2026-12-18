<?php

declare(strict_types=1);

namespace Solo\Tests\Fixtures;

class WithVariadics
{
    /** @var list<string> */
    public array $values;

    public function __construct(public string $label = 'default', string ...$values)
    {
        $this->values = array_values($values);
    }
}
