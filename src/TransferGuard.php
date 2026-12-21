<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;

/**
 * The only way the plugin's own writes get past the asset lock (SPEC.md §7.1).
 *
 * Set from code only (never from request input), scoped to an explicit list of items, and
 * always cleared in `finally`. Nested runs restore the outer scope.
 */
final class TransferGuard
{
    /** @var array<string, array<int, true>>|null itemtype => [id => true]; null = inactive */
    private static ?array $allowed = null;

    /**
     * @template T
     * @param array<string, int[]> $items itemtype => ids the callback may write to
     * @param callable(): T $callback
     * @return T
     */
    public static function run(array $items, callable $callback): mixed
    {
        $previous = self::$allowed;

        $allowed = $previous ?? [];
        foreach ($items as $itemtype => $ids) {
            foreach ($ids as $id) {
                $allowed[$itemtype][(int) $id] = true;
            }
        }
        self::$allowed = $allowed;

        try {
            return $callback();
        } finally {
            self::$allowed = $previous;
        }
    }

    public static function allows(CommonDBTM $item): bool
    {
        return isset(self::$allowed[$item::class][(int) $item->getID()]);
    }

    public static function isActive(): bool
    {
        return self::$allowed !== null;
    }
}
