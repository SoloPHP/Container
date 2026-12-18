<?php

declare(strict_types=1);

namespace Solo\Tests\Fixtures;

final class StatelessWithDestructor
{
    public static int $instances = 0;

    public function __construct()
    {
        ++self::$instances;
    }

    public function __destruct()
    {
        --self::$instances;
    }
}
