<?php

declare(strict_types=1);

namespace Solo\Tests\Fixtures;

class WithVariadicServices
{
    /** @var list<ServiceInterface> */
    public array $services;

    public function __construct(ServiceInterface ...$services)
    {
        $this->services = array_values($services);
    }
}
