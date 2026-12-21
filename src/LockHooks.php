<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;
use Log;
use Session;
use Toolbox;

/**
 * Asset lock while in transit (SPEC.md §7.2). Registered in setup.php for every configured
 * itemtype, because Plugin::doHook() matches itemtypes exactly (SPEC F10).
 */
final class LockHooks
{
    /**
     * Fields inventory may never change on an in-transit asset.
     */
    public const INVENTORY_PROTECTED_FIELDS = [
        'entities_id',
        'is_recursive',
        'states_id',
        'is_deleted',
        'is_template',
        'locations_id',
        'users_id',
        'groups_id',
        'users_id_tech',
        'groups_id_tech',
        '_groups_id',
        '_groups_id_tech',
    ];

    /**
     * Hooks::PRE_ITEM_UPDATE
     */
    public static function preItemUpdate(CommonDBTM $item): void
    {
        if (!is_array($item->input)) {
            return; // already vetoed by someone else
        }

        $lock = TransitLock::get($item::class, (int) $item->getID());
        if ($lock === null || TransferGuard::allows($item)) {
            return;
        }

        $reference = self::getShipmentReference((int) $lock['plugin_transitmanager_shipments_items_id']);

        // 1. A foreign transfer (core Transfer, massive action, inventory transfers_strategy).
        //    Transfer moves linked data BEFORE updating the asset and ignores update()'s result
        //    (SPEC F6/F7): a plain veto would leave a half-done transfer. Throwing makes
        //    Transfer::moveItems() roll back its whole transaction (SPEC F3).
        if (isset($item->input['_transfer'])) {
            $message = sprintf(
                __('%1$s is in transit (shipment %2$s): transfer refused.', 'transitmanager'),
                $item->getNameID(['forceid' => true]),
                $reference
            );
            // No Log::history() here: it would be rolled back together with the transfer.
            Toolbox::logInFile('transitmanager', sprintf('[blocked transfer] %s (user: %s)', $message, self::getUserName()) . "\n");
            throw new \RuntimeException($message);
        }

        // 2. Inventory: keep hardware data, never entity / status / location / assignment.
        //    Session::isInventory() is set server-side by the inventory controller and cannot be
        //    forged from a form, unlike the `_auto` / `is_dynamic` input keys.
        if (Session::isInventory() && (int) (Config::getInstance()->fields['allow_inventory_updates'] ?? 0) === 1) {
            $stripped = array_intersect(array_keys($item->input), self::INVENTORY_PROTECTED_FIELDS);
            foreach ($stripped as $field) {
                unset($item->input[$field]);
            }
            if ($stripped !== []) {
                Toolbox::logInFile('transitmanager', sprintf(
                    "[inventory] %s %s (shipment %s): ignored fields %s\n",
                    $item::class,
                    $item->getID(),
                    $reference,
                    implode(', ', $stripped)
                ));
            }
            return;
        }

        // 3. Anything else: veto.
        $item->input = false;
        self::reportBlocked($item, $reference, __('Update blocked: this item is in transit (shipment %s).', 'transitmanager'));
    }

    /**
     * Hooks::PRE_ITEM_DELETE and Hooks::PRE_ITEM_PURGE. Setting input to a non-array cancels
     * cleanly: delete() returns false (SPEC F8).
     */
    public static function preItemDelete(CommonDBTM $item): void
    {
        if (!is_array($item->input)) {
            return;
        }

        $lock = TransitLock::get($item::class, (int) $item->getID());
        if ($lock === null || TransferGuard::allows($item)) {
            return;
        }

        $item->input = false;
        self::reportBlocked(
            $item,
            self::getShipmentReference((int) $lock['plugin_transitmanager_shipments_items_id']),
            __('Deletion blocked: this item is in transit (shipment %s).', 'transitmanager')
        );
    }

    /**
     * Hooks::PRE_ITEM_ADD / PRE_ITEM_UPDATE / PRE_ITEM_DELETE / PRE_ITEM_PURGE on
     * Asset_PeripheralAsset (direct connections). Connections are separate objects, so the asset
     * hooks don't see them; but Transfer reads them live at receipt and, with keep_dc_*, moves
     * connected items along. Connecting or disconnecting while either end is in transit is
     * therefore refused. Transfer itself (receipt, under TransferGuard) may change them.
     */
    public static function preConnectionChange(CommonDBTM $link): void
    {
        if (!is_array($link->input) || TransferGuard::isActive()) {
            return;
        }

        $ends = [];
        foreach ([['itemtype_asset', 'items_id_asset'], ['itemtype_peripheral', 'items_id_peripheral']] as [$type_field, $id_field]) {
            $itemtype = (string) ($link->input[$type_field] ?? $link->fields[$type_field] ?? '');
            $items_id = (int) ($link->input[$id_field] ?? $link->fields[$id_field] ?? 0);
            if ($itemtype !== '' && $items_id > 0) {
                $ends[] = [$itemtype, $items_id];
            }
            // An update may also move the link away from the end it had.
            $old_type = (string) ($link->fields[$type_field] ?? '');
            $old_id   = (int) ($link->fields[$id_field] ?? 0);
            if ($old_type !== '' && $old_id > 0) {
                $ends[] = [$old_type, $old_id];
            }
        }

        foreach ($ends as [$itemtype, $items_id]) {
            $lock = TransitLock::get($itemtype, $items_id);
            if ($lock === null) {
                continue;
            }
            $link->input = false;
            $item = getItemForItemtype($itemtype);
            if ($item && $item->getFromDB($items_id)) {
                self::reportBlocked(
                    $item,
                    self::getShipmentReference((int) $lock['plugin_transitmanager_shipments_items_id']),
                    __('Connection change blocked: this item is in transit (shipment %s).', 'transitmanager')
                );
            }
            return;
        }
    }

    private static function reportBlocked(CommonDBTM $item, string $reference, string $message_format): void
    {
        $message = sprintf($message_format, $reference);

        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);

        Log::history(
            (int) $item->getID(),
            $item::class,
            [0, '', $message],
            Shipment::class,
            Log::HISTORY_LOG_SIMPLE_MESSAGE
        );

        Toolbox::logInFile('transitmanager', sprintf(
            "[blocked] %s %s: %s (user: %s)\n",
            $item::class,
            $item->getID(),
            $message,
            self::getUserName()
        ));
    }

    private static function getShipmentReference(int $shipments_items_id): string
    {
        $line = new Shipment_Item();
        if ($line->getFromDB($shipments_items_id)) {
            $shipment = new Shipment();
            if ($shipment->getFromDB((int) $line->fields[Shipment::getForeignKeyField()])) {
                return (string) $shipment->fields['name'];
            }
        }
        return '#' . $shipments_items_id;
    }

    private static function getUserName(): string
    {
        return (string) ($_SESSION['glpiname'] ?? 'unknown');
    }
}
