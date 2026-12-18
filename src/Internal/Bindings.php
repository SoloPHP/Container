<?php

declare(strict_types=1);

namespace Solo\Container\Internal;

/**
 * Traversal of the container's bindings. Neither direction builds a service.
 *
 * @internal
 */
final class Bindings
{
    /**
     * The last id in the chain, or null if it loops.
     *
     * @param array<string, class-string> $bindings
     */
    public static function target(array $bindings, string $id): ?string
    {
        $seen = [];
        while (isset($bindings[$id])) {
            if (isset($seen[$id])) {
                return null;
            }
            $seen[$id] = true;
            $id = $bindings[$id];
        }

        return $id;
    }

    /**
     * The changed id and every alias pointing to it, even through a binding
     * that has not been built yet (a lazy proxy may already be cached).
     *
     * @param array<string, class-string> $bindings
     * @return list<string>
     */
    public static function affected(array $bindings, string $id): array
    {
        if (!in_array($id, $bindings, true)) {
            return [$id];
        }

        $aliases = [];
        foreach ($bindings as $alias => $target) {
            $aliases[$target][] = (string) $alias;
        }

        $affected = [$id];
        $seen = [$id => true];
        for ($i = 0; $i < count($affected); ++$i) {
            foreach ($aliases[$affected[$i]] ?? [] as $alias) {
                if (!isset($seen[$alias])) {
                    $seen[$alias] = true;
                    $affected[] = $alias;
                }
            }
        }

        return $affected;
    }
}
