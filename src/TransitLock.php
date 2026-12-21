<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

/**
 * Rows of glpi_plugin_transitmanager_locks (SPEC.md §3.3).
 *
 * A row exists while an asset belongs to an open shipment line. UNIQUE(itemtype, items_id)
 * makes a concurrent second shipment of the same asset fail on insert, which rolls back the
 * whole ship transaction (DBmysql throws on query errors in GLPI 11).
 *
 * Plain query-builder access on purpose: locks are technical rows, not GLPI objects, and must
 * not create history or trigger hooks.
 */
final class TransitLock
{
    /** @var array<string, array|null> per-request cache, key "itemtype:id" */
    private static array $cache = [];

    /**
     * @return array{id: int, itemtype: string, items_id: int, plugin_transitmanager_shipments_items_id: int}|null
     */
    public static function get(string $itemtype, int $items_id): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $key = $itemtype . ':' . $items_id;
        if (!array_key_exists($key, self::$cache)) {
            $row = $DB->request([
                'FROM'  => Install::TABLE_LOCKS,
                'WHERE' => ['itemtype' => $itemtype, 'items_id' => $items_id],
                'LIMIT' => 1,
            ])->current();
            self::$cache[$key] = $row ?: null;
        }
        return self::$cache[$key];
    }

    public static function isLocked(string $itemtype, int $items_id): bool
    {
        return self::get($itemtype, $items_id) !== null;
    }

    /**
     * Must be called inside the ship transaction. Throws if the item is already locked.
     */
    public static function lock(string $itemtype, int $items_id, int $shipments_items_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->insert(Install::TABLE_LOCKS, [
            'itemtype'                                 => $itemtype,
            'items_id'                                 => $items_id,
            'plugin_transitmanager_shipments_items_id' => $shipments_items_id,
            'date_creation'                            => $_SESSION['glpi_currenttime'],
        ]);
        unset(self::$cache[$itemtype . ':' . $items_id]);
    }

    /**
     * Release the lock held by a given shipment line (never someone else's lock).
     */
    public static function unlock(string $itemtype, int $items_id, int $shipments_items_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(Install::TABLE_LOCKS, [
            'itemtype'                                 => $itemtype,
            'items_id'                                 => $items_id,
            'plugin_transitmanager_shipments_items_id' => $shipments_items_id,
        ]);
        unset(self::$cache[$itemtype . ':' . $items_id]);
    }

    /**
     * Item types that currently have at least one locked item.
     *
     * @return string[]
     */
    public static function getLockedItemtypes(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $itemtypes = [];
        foreach (
            $DB->request([
                'SELECT'   => ['itemtype'],
                'DISTINCT' => true,
                'FROM'     => Install::TABLE_LOCKS,
            ]) as $row
        ) {
            $itemtypes[] = (string) $row['itemtype'];
        }
        return $itemtypes;
    }

    public static function clearCache(): void
    {
        self::$cache = [];
    }
}
