<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;
use Dropdown;
use Glpi\Features\AssignableItemInterface;
use Group;
use Location;
use Log;
use Profile_User;
use Session;
use Throwable;
use Toolbox;
use Transfer;
use User;

/**
 * Receive (SPEC.md §4.3, §5.2, §6.2). The receiver may have no rights at all in the source
 * entity: every check here works from the database and the shipment's fixed fields, never
 * from what was posted.
 *
 * The only thing a receiver controls is WHICH lines of THIS shipment arrived, and the
 * receipt fields (location, user, group, technician), each limited to values that exist in
 * the destination entity. The destination and the transfer options are fixed.
 */
final class ReceiptManager
{
    /** Shipment statuses a receipt can start from (the atomic claim in §6.2.2). */
    public const CLAIMABLE_STATUSES = Workflow::ACTIONABLE_SHIPMENT_STATUSES[Workflow::ACTION_RECEIVE];

    /**
     * Line statuses that can be ticked as received (missing = late arrival). Same as the
     * "from" statuses of Workflow::TRANSITIONS[receive].
     */
    public const RECEIVABLE_LINE_STATUSES = [Shipment_Item::STATUS_IN_TRANSIT, Shipment_Item::STATUS_MISSING];

    /** Receipt fields => key of getReceiptChoices() holding their allowed values. */
    public const RECEIPT_FIELDS = [
        'locations_id'  => 'locations',
        'users_id'      => 'users',
        'groups_id'     => 'groups',
        'users_id_tech' => 'users',
    ];

    /* ------------------------------------------------------------------ */
    /* Scope                                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Destination entities whose shipments the current user may list as incoming: those they
     * can receive for (any profile, SPEC §4.3) plus, for View all / Cancel any, the active
     * entities (SPEC §4.1).
     *
     * @return int[]
     */
    public static function getIncomingEntities(): array
    {
        $entities = RightResolver::getReceivableEntities((int) Session::getLoginUserID());
        if (Session::haveRightsOr(Shipment::$rightname, [Shipment::VIEW_ALL, Shipment::CANCEL_ANY])) {
            $entities = array_merge($entities, array_map('intval', $_SESSION['glpiactiveentities'] ?? []));
        }
        return array_values(array_unique($entities));
    }

    /* ------------------------------------------------------------------ */
    /* Receipt field choices                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Values the receiver may pick, built on the server for the destination entity (and
     * recursive items of its ancestors). GLPI's AJAX dropdowns can't be used: they intersect
     * the entity restriction with the session's active entities, which may not include the
     * destination when Receive comes from a non-active profile (SPEC §4.3, ⚠BP b).
     * The same lists validate the posted values.
     *
     * @return array{locations: array<int, string>, users: array<int, string>, groups: array<int, string>}
     */
    public static function getReceiptChoices(int $destination): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $empty = [0 => Dropdown::EMPTY_VALUE];

        $locations = $empty;
        foreach (
            $DB->request([
                'SELECT' => ['id', 'completename'],
                'FROM'   => Location::getTable(),
                'WHERE'  => getEntitiesRestrictCriteria(Location::getTable(), '', $destination, true),
                'ORDER'  => 'completename',
            ]) as $row
        ) {
            $locations[(int) $row['id']] = (string) $row['completename'];
        }

        $groups = $empty;
        foreach (
            $DB->request([
                'SELECT' => ['id', 'completename'],
                'FROM'   => Group::getTable(),
                'WHERE'  => ['is_itemgroup' => 1] + getEntitiesRestrictCriteria(Group::getTable(), '', $destination, true),
                'ORDER'  => 'completename',
            ]) as $row
        ) {
            $groups[(int) $row['id']] = (string) $row['completename'];
        }

        $users_table = User::getTable();
        $pu_table    = Profile_User::getTable();
        $users       = $empty;
        foreach (
            $DB->request([
                'SELECT'     => ["$users_table.id", "$users_table.name", "$users_table.realname", "$users_table.firstname"],
                'DISTINCT'   => true,
                'FROM'       => $users_table,
                'INNER JOIN' => [
                    $pu_table => ['ON' => [$pu_table => 'users_id', $users_table => 'id']],
                ],
                'WHERE'      => [
                    "$users_table.is_active"  => 1,
                    "$users_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($pu_table, '', $destination, true),
                'ORDER'      => ["$users_table.realname", "$users_table.firstname", "$users_table.name"],
            ]) as $row
        ) {
            $users[(int) $row['id']] = formatUserName($row['id'], $row['name'], $row['realname'], $row['firstname']);
        }

        return ['locations' => $locations, 'users' => $users, 'groups' => $groups];
    }

    /**
     * @return array{locations_id: int, users_id: int, groups_id: int, users_id_tech: int}
     *
     * @throws ShipmentException
     */
    private static function validateReceiptFields(int $destination, array $posted): array
    {
        $choices = self::getReceiptChoices($destination);
        $labels  = [
            'locations_id'  => Location::getTypeName(1),
            'users_id'      => User::getTypeName(1),
            'groups_id'     => Group::getTypeName(1),
            'users_id_tech' => __('Technician in charge'),
        ];

        $clean  = [];
        $errors = [];
        foreach (self::RECEIPT_FIELDS as $field => $list) {
            $value = filter_var($posted[$field] ?? 0, FILTER_VALIDATE_INT);
            $value = $value === false ? -1 : $value;
            if ($value !== 0 && !isset($choices[$list][$value])) {
                $errors[] = sprintf(__('%s: this value is not available in the destination entity.', 'transitmanager'), $labels[$field]);
                continue;
            }
            $clean[$field] = $value;
        }
        if ($errors !== []) {
            throw new ShipmentException($errors);
        }
        return $clean;
    }

    /* ------------------------------------------------------------------ */
    /* Receive                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Receive the ticked lines of a shipment (SPEC §6.2). Unticked in-transit lines become
     * missing. Every posted value is untrusted.
     *
     * @param mixed $posted_lines   line ids ticked as arrived
     * @param array $posted_fields  receipt fields (see RECEIPT_FIELDS)
     *
     * @return array{received: int, failed: string[], missing: int}
     *
     * @throws ShipmentException
     */
    public static function receive(int $shipments_id, mixed $posted_lines, array $posted_fields): array
    {
        /**
         * @var \DBmysql $DB
         * @var array $CFG_GLPI
         */
        global $DB, $CFG_GLPI;

        // 1. Shipment, rights, transfer profile, receipt fields, lines: all before the claim.
        $shipment = new Shipment();
        if (!$shipment->getFromDB($shipments_id)) {
            throw new ShipmentException([__('Shipment not found.', 'transitmanager')]);
        }
        if (!$shipment->canReceive()) {
            throw new ShipmentException([__('This shipment cannot be received.', 'transitmanager')]);
        }

        $source      = (int) $shipment->fields['entities_id'];
        $destination = (int) $shipment->fields['destination_entities_id'];
        $config      = Config::getInstance();

        $transfer = $config->getTransferProfile();
        if ($transfer === null) {
            throw new ShipmentException([__('No transfer profile is configured: ask an administrator to set one in the plugin configuration.', 'transitmanager')]);
        }

        $fields = self::validateReceiptFields($destination, $posted_fields);

        $lines = [];
        foreach (Shipment_Item::getLinesForShipment($shipments_id) as $line) {
            $lines[(int) $line['id']] = $line;
        }

        $ticked = [];
        foreach (is_array($posted_lines) ? $posted_lines : [] as $line_id) {
            $line_id = filter_var($line_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($line_id === false) {
                continue;
            }
            if (!isset($lines[$line_id]) || !in_array($lines[$line_id]['line_status'], self::RECEIVABLE_LINE_STATUSES, true)) {
                // Forged, or another line status: never silently ignore.
                throw new ShipmentException([__('One of the selected items cannot be received. Reload the page and try again.', 'transitmanager')]);
            }
            $ticked[$line_id] = $line_id;
        }
        if ($ticked === []) {
            throw new ShipmentException([__('Tick at least one item that arrived.', 'transitmanager')]);
        }

        // 2. Pre-flight per ticked line: the item must still be where it was shipped from,
        //    and locked by this very line.
        $accepted = [];   // line id => item
        $failed   = [];   // line id => reason
        foreach ($ticked as $line_id) {
            $line   = $lines[$line_id];
            $reason = null;
            $item   = getItemForItemtype((string) $line['itemtype']);
            $lock   = TransitLock::get((string) $line['itemtype'], (int) $line['items_id']);

            if (!$item || !$item->getFromDB((int) $line['items_id'])) {
                $reason = __('The item no longer exists.', 'transitmanager');
            } elseif ((int) ($item->fields['is_deleted'] ?? 0) === 1) {
                $reason = __('The item is in the trashbin.', 'transitmanager');
            } elseif ($item->getEntityID() !== $source) {
                $reason = __('The item is no longer in the source entity.', 'transitmanager');
            } elseif ($lock === null || (int) $lock['plugin_transitmanager_shipments_items_id'] !== $line_id) {
                $reason = __('The item is not locked by this shipment.', 'transitmanager');
            }

            if ($reason !== null) {
                $failed[$line_id] = $reason;
            } else {
                $accepted[$line_id] = $item;
            }
        }

        // 3. Connected items the transfer profile would move along with a host (keep_dc_*): each
        //    must be received now. A locked one would make Transfer roll everything back; an
        //    unlocked one (connected after shipping) would move without being shipped.
        $errors = self::checkConnectedItems($accepted, $lines, $config->getConnectedTypesMovedWithHost());
        if ($errors !== []) {
            throw new ShipmentException($errors);
        }

        if ($accepted === []) {
            self::recordLineErrors($failed);
            throw new ShipmentException(array_merge(
                [__('Nothing could be received:', 'transitmanager')],
                self::describeFailures($failed, $lines)
            ));
        }

        // 4. Atomic claim: only one request can change a shipment at a time.
        if (!Workflow::claim($shipments_id, self::CLAIMABLE_STATUSES)) {
            throw new ShipmentException([__('This shipment is already being processed by someone else.', 'transitmanager')]);
        }

        // The lines may have changed between the checks above and the claim (for example the
        // sender cancelled one): re-read them under the claim, and stop if a ticked line moved
        // on or lost its lock. From here on, $lines is the state under the claim.
        TransitLock::clearCache();
        $fresh_lines = [];
        foreach (Shipment_Item::getLinesForShipment($shipments_id) as $line) {
            $fresh_lines[(int) $line['id']] = $line;
        }
        foreach ($ticked as $line_id) {
            $changed = ($fresh_lines[$line_id]['line_status'] ?? null) !== $lines[$line_id]['line_status'];
            if (!$changed && isset($accepted[$line_id])) {
                $lock    = TransitLock::get((string) $lines[$line_id]['itemtype'], (int) $lines[$line_id]['items_id']);
                $changed = $lock === null || (int) $lock['plugin_transitmanager_shipments_items_id'] !== $line_id;
            }
            if ($changed) {
                Workflow::release($shipments_id);
                throw new ShipmentException([__('This shipment changed while you were working on it. Reload the page and try again.', 'transitmanager')]);
            }
        }
        $lines = $fresh_lines;

        $to_move = [];
        foreach ($accepted as $item) {
            $to_move[$item::class][] = (int) $item->getID();
        }

        $received = [];
        $missing  = 0;
        $final_status = Shipment::STATUS_PARTIALLY_RECEIVED;
        $DB->beginTransaction();
        try {
            // 5-7. Transfer once for every accepted line (connected items handled together by
            //      the profile), under the guard; moveItems() switches notifications off for
            //      the rest of the request (SPEC F4), so the exact keys are put back after.
            $saved_notification_config = array_filter(
                $CFG_GLPI,
                static fn($key) => $key === 'use_notifications' || str_starts_with((string) $key, 'notifications_'),
                ARRAY_FILTER_USE_KEY
            );
            try {
                TransferGuard::run($to_move, static function () use ($to_move, $destination, $transfer): void {
                    (new Transfer())->moveItems($to_move, $destination, $transfer->fields);
                });
            } finally {
                foreach ($saved_notification_config as $key => $value) {
                    $CFG_GLPI[$key] = $value;
                }
            }

            // 8. moveItems() swallows its own errors (SPEC F3): check the result ourselves.
            foreach ($accepted as $line_id => $item) {
                $fresh = getItemForItemtype($item::class);
                if ($fresh && $fresh->getFromDB((int) $item->getID()) && $fresh->getEntityID() === $destination) {
                    $received[$line_id] = $fresh;
                } else {
                    $failed[$line_id] = __('The transfer did not complete. See the GLPI error log.', 'transitmanager');
                }
            }
            if ($received === []) {
                throw new \RuntimeException('Transfer did not move any item.');
            }

            // 9. Receipt fields and received status, under the guard.
            self::applyReceiptFields($received, $lines, $fields, (int) $config->fields['states_id_received']);

            // 10. Lines, locks, history.
            $now     = $_SESSION['glpi_currenttime'];
            $me      = (int) Session::getLoginUserID();
            $dest    = Dropdown::getDropdownName('glpi_entities', $destination);
            foreach ($received as $line_id => $item) {
                $DB->update(Shipment_Item::getTable(), [
                    'line_status'           => Shipment_Item::STATUS_RECEIVED,
                    'users_id_receiver'     => $me,
                    'date_received'         => $now,
                    'receipt_locations_id'  => $fields['locations_id'],
                    'receipt_users_id'      => $fields['users_id'],
                    'receipt_groups_id'     => $fields['groups_id'],
                    'receipt_users_id_tech' => $fields['users_id_tech'],
                    'error_message'         => null,
                    'date_mod'              => $now,
                ], ['id' => $line_id, 'line_status' => $lines[$line_id]['line_status']]);
                // Only from the status read under the claim: if the claim was released meanwhile
                // (stale-claim cron) and someone else processed this line, roll everything back.
                if ($DB->affectedRows() !== 1) {
                    throw new \RuntimeException(sprintf('Line %d changed during the receipt.', $line_id));
                }

                TransitLock::unlock($item::class, (int) $item->getID(), $line_id);

                self::assetHistory($item, sprintf(
                    __('Received in %1$s (shipment %2$s)', 'transitmanager'),
                    $dest,
                    $shipment->fields['name']
                ));
                $lines[$line_id]['line_status'] = Shipment_Item::STATUS_RECEIVED;
            }

            self::recordLineErrors($failed);

            // Unticked in-transit lines did not arrive.
            foreach ($lines as $line_id => $line) {
                if (!isset($ticked[$line_id]) && $line['line_status'] === Shipment_Item::STATUS_IN_TRANSIT) {
                    $DB->update(Shipment_Item::getTable(), [
                        'line_status' => Shipment_Item::STATUS_MISSING,
                        'date_mod'    => $now,
                    ], ['id' => $line_id, 'line_status' => Shipment_Item::STATUS_IN_TRANSIT]);
                    $lines[$line_id]['line_status'] = Shipment_Item::STATUS_MISSING;
                    $missing++;
                }
            }

            // Status from the lines as written above (same transaction).
            $final_status = Workflow::finish($shipments_id);

            $message = sprintf(__('%d item(s) received', 'transitmanager'), count($received));
            if ($missing > 0) {
                $message .= ', ' . sprintf(__('%d item(s) marked missing', 'transitmanager'), $missing);
            }
            if ($failed !== []) {
                $message .= ', ' . sprintf(__('%d item(s) could not be received', 'transitmanager'), count($failed));
            }
            Log::history($shipments_id, Shipment::class, [0, '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);

            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            TransitLock::clearCache();
            Workflow::release($shipments_id);

            // Keep the reason on every ticked line so the receiver and the sender see it.
            foreach ($accepted as $line_id => $item) {
                $failed[$line_id] ??= __('The transfer did not complete. See the GLPI error log.', 'transitmanager');
            }
            self::recordLineErrors($failed);

            Toolbox::logInFile('transitmanager', sprintf(
                "[receive failed] %s: %s (user: %s)\n",
                $shipment->fields['name'],
                $e->getMessage(),
                $_SESSION['glpiname'] ?? 'unknown'
            ));
            throw new ShipmentException(array_merge(
                [__('Nothing was received: the items are still in transit and unchanged.', 'transitmanager')],
                self::describeFailures($failed, $lines)
            ));
        }

        // After commit, and after the notification settings switched off by moveItems() were
        // restored (finally block above): SPEC §6.3, F4.
        Notifier::raise(
            $final_status === Shipment::STATUS_RECEIVED
                ? NotificationTargetShipment::EVENT_RECEIVED
                : NotificationTargetShipment::EVENT_PARTIALLY_RECEIVED,
            $shipments_id,
            array_keys($received)
        );

        return [
            'received' => count($received),
            'failed'   => self::describeFailures($failed, $lines),
            'missing'  => $missing,
        ];
    }


    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * @param array<int, CommonDBTM> $accepted line id => item being received
     * @param array<int, array> $lines all lines of the shipment, by id
     * @param class-string[] $moved_types peripheral types the profile moves with their host
     * @return string[] errors
     */
    private static function checkConnectedItems(array $accepted, array $lines, array $moved_types): array
    {
        if ($moved_types === []) {
            return [];
        }

        $moving = [];
        foreach ($accepted as $item) {
            $moving[$item::class . ':' . $item->getID()] = true;
        }
        $line_by_item = [];
        foreach ($lines as $line) {
            $line_by_item[$line['itemtype'] . ':' . $line['items_id']] = $line;
        }

        $errors = [];
        foreach ($accepted as $line_id => $host) {
            foreach (ShipmentManager::getConnectedItems($host::class, (int) $host->getID()) as $peripheral) {
                $key = $peripheral::class . ':' . $peripheral->getID();
                // Any connected item the profile moves along must be received now, locked or
                // not: Transfer reads connections live, so an item connected after shipping
                // (never shipped, never locked) would otherwise move with its host, untracked.
                if (isset($moving[$key]) || !in_array($peripheral::class, $moved_types, true)) {
                    continue;
                }
                $host_name = $lines[$line_id]['snapshot']['name'] ?? ('#' . $host->getID());
                // Only name items of this shipment: the receiver must not learn about others.
                $errors[] = isset($line_by_item[$key])
                    ? sprintf(
                        __('%1$s is connected to %2$s, and the transfer profile moves connected items with their host. Tick both, or neither.', 'transitmanager'),
                        $line_by_item[$key]['snapshot']['name'] ?? ('#' . $peripheral->getID()),
                        $host_name
                    )
                    : sprintf(
                        __('%s is connected to an item that is not part of this receipt, and the transfer profile moves connected items with their host. Ask the sender to disconnect it.', 'transitmanager'),
                        $host_name
                    );
            }
        }
        return $errors;
    }

    /**
     * Location, user, group, technician and status of the received items, under the guard.
     * User and group are cleared when left empty; location and technician are only set when
     * chosen (SPEC §6.2.9). Status: the configured "received" status, otherwise the status the
     * item had before shipping, if the plugin set the in-transit one and nobody changed it.
     *
     * @param array<int, CommonDBTM> $received line id => item (already in the destination)
     */
    private static function applyReceiptFields(array $received, array $lines, array $fields, int $received_states_id): void
    {
        $guarded = [];
        foreach ($received as $item) {
            $guarded[$item::class][] = (int) $item->getID();
        }

        TransferGuard::run($guarded, static function () use ($received, $lines, $fields, $received_states_id): void {
            foreach ($received as $line_id => $item) {
                $input = ['id' => (int) $item->getID()];

                if ($fields['locations_id'] > 0 && array_key_exists('locations_id', $item->fields)) {
                    $input['locations_id'] = $fields['locations_id'];
                }
                if (array_key_exists('users_id', $item->fields)) {
                    $input['users_id'] = $fields['users_id'];
                }
                if ($item instanceof AssignableItemInterface) {
                    // ⚠11: asset groups are multi-valued (Group_Item); the list replaces them.
                    $input['groups_id'] = $fields['groups_id'] > 0 ? [$fields['groups_id']] : [];
                } elseif (array_key_exists('groups_id', $item->fields)) {
                    $input['groups_id'] = $fields['groups_id'];
                }
                if ($fields['users_id_tech'] > 0 && array_key_exists('users_id_tech', $item->fields)) {
                    $input['users_id_tech'] = $fields['users_id_tech'];
                }

                if (array_key_exists('states_id', $item->fields)) {
                    $applied = (int) ($lines[$line_id]['applied_states_id'] ?? 0);
                    if ($received_states_id > 0) {
                        $input['states_id'] = $received_states_id;
                    } elseif ($applied > 0 && (int) $item->fields['states_id'] === $applied) {
                        $input['states_id'] = (int) $lines[$line_id]['previous_states_id'];
                    }
                }

                if (count($input) > 1 && !$item->update($input)) {
                    throw new \RuntimeException(sprintf('Receipt fields of %s could not be saved.', $item->getNameID()));
                }
            }
        });
    }


    /**
     * @param array<int, string> $failed line id => reason
     */
    private static function recordLineErrors(array $failed): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach ($failed as $line_id => $reason) {
            $DB->update(
                Shipment_Item::getTable(),
                ['error_message' => $reason, 'date_mod' => $_SESSION['glpi_currenttime']],
                ['id' => $line_id]
            );
        }
    }

    /**
     * @param array<int, string> $failed line id => reason
     * @return string[] "name: reason", from the snapshot only
     */
    private static function describeFailures(array $failed, array $lines): array
    {
        $messages = [];
        foreach ($failed as $line_id => $reason) {
            $messages[] = sprintf('%s: %s', $lines[$line_id]['snapshot']['name'] ?? ('#' . $line_id), $reason);
        }
        return $messages;
    }

    private static function assetHistory(CommonDBTM $item, string $message): void
    {
        Log::history(
            (int) $item->getID(),
            $item::class,
            [0, '', $message],
            Shipment::class,
            Log::HISTORY_LOG_SIMPLE_MESSAGE
        );
    }
}
