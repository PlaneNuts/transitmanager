<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;
use Infocom;

/**
 * Scan lookup for the ship form (SPEC.md §8.3): find assets by an exact identifier.
 *
 * Modelled on itemloans Loans::searchForItem() (serial, inventory number, immobilization number,
 * Fields plugin legacy id), with three differences on purpose:
 * - the entity restriction is part of every query (ShipScope), so items outside the user's
 *   entities are never loaded, listed or named: they are simply "not found";
 * - the scope comes from the entity tree, not from a completename prefix (which also matched
 *   sibling entities sharing the beginning of the name);
 * - deleted items and templates are excluded, and only configured item types are searched.
 */
final class ItemLookup
{
    public const MAX_CODE_LENGTH = 255;

    /**
     * @return array<int, CommonDBTM> matching assets, in the ship scope, deduplicated
     */
    public static function find(string $code): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $code     = trim($code);
        $entities = ShipScope::getEntities();
        if ($code === '' || mb_strlen($code) > self::MAX_CODE_LENGTH || $entities === []) {
            return [];
        }

        $config   = Config::getInstance();
        $builtins = $config->getLookupFields();
        $fields   = $config->getFieldsLookup();
        $found    = [];   // "itemtype:id" => [itemtype, id]

        foreach ($config->getItemtypes() as $itemtype) {
            $item = getItemForItemtype($itemtype);
            // Types the user can't read are never searched (no names disclosed).
            if (!$item || !$item::canView()) {
                continue;
            }
            $table = $item::getTable();

            // Columns of the asset itself.
            $or = [];
            foreach ([Config::LOOKUP_SERIAL, Config::LOOKUP_OTHERSERIAL] as $column) {
                if (in_array($column, $builtins, true) && $DB->fieldExists($table, $column)) {
                    $or[] = ["$table.$column" => $code];
                }
            }
            if ($or !== []) {
                foreach (
                    $DB->request([
                        'SELECT' => ["$table.id"],
                        'FROM'   => $table,
                        'WHERE'  => [['OR' => $or]] + self::assetCriteria($itemtype, $table, $entities),
                    ]) as $row
                ) {
                    $found[$itemtype . ':' . $row['id']] = [$itemtype, (int) $row['id']];
                }
            }

            // Immobilization number, on the financial information.
            if (in_array(Config::LOOKUP_IMMO_NUMBER, $builtins, true)) {
                $infocoms = Infocom::getTable();
                foreach (
                    $DB->request([
                        'SELECT'     => ["$table.id"],
                        'FROM'       => $table,
                        'INNER JOIN' => [
                            $infocoms => ['ON' => [$infocoms => 'items_id', $table => 'id', [
                                'AND' => ["$infocoms.itemtype" => $itemtype],
                            ]]],
                        ],
                        'WHERE'      => ["$infocoms.immo_number" => $code] + self::assetCriteria($itemtype, $table, $entities),
                    ]) as $row
                ) {
                    $found[$itemtype . ':' . $row['id']] = [$itemtype, (int) $row['id']];
                }
            }

            // Fields plugin container, where this item type has it.
            if ($fields !== null) {
                $fields_table = self::getFieldsTable($itemtype, $fields['container']);
                if ($DB->tableExists($fields_table) && $DB->fieldExists($fields_table, $fields['field'])) {
                    foreach (
                        $DB->request([
                            'SELECT'     => ["$table.id"],
                            'FROM'       => $table,
                            'INNER JOIN' => [
                                $fields_table => ['ON' => [$fields_table => 'items_id', $table => 'id']],
                            ],
                            'WHERE'      => ["$fields_table.{$fields['field']}" => $code]
                                + self::assetCriteria($itemtype, $table, $entities),
                        ]) as $row
                    ) {
                        $found[$itemtype . ':' . $row['id']] = [$itemtype, (int) $row['id']];
                    }
                }
            }
        }

        $items = [];
        foreach ($found as [$itemtype, $id]) {
            $item = getItemForItemtype($itemtype);
            if ($item && $item->getFromDB($id)) {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * Table of a Fields plugin container for an item type, e.g.
     * glpi_plugin_fields_computerlegacyinventoryids. Namespaced classes (custom assets) lose
     * their separators, as the Fields plugin names them.
     */
    public static function getFieldsTable(string $itemtype, string $container): string
    {
        return 'glpi_plugin_fields_' . strtolower(str_replace('\\', '', $itemtype)) . $container;
    }

    /**
     * In the ship scope, not deleted, not a template (when the type has those columns), and of
     * this item type.
     *
     * @param class-string<CommonDBTM> $itemtype
     * @param int[] $entities
     */
    private static function assetCriteria(string $itemtype, string $table, array $entities): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        // Custom assets share one table: getSystemSQLCriteria() restricts to this definition.
        $criteria = ["$table.entities_id" => $entities] + $itemtype::getSystemSQLCriteria($table);
        foreach (['is_deleted', 'is_template'] as $flag) {
            if ($DB->fieldExists($table, $flag)) {
                $criteria["$table.$flag"] = 0;
            }
        }
        return $criteria;
    }
}
