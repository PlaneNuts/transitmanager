<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;
use DateTimeImmutable;
use Dropdown;
use Entity;
use Glpi\Asset\Asset_PeripheralAsset;
use Log;
use Session;
use Throwable;
use Toolbox;

/**
 * Ship (including re-ship of missing items) and cancel (SPEC.md §4.2, §4.5, §5.2, §6.1). All writes to shipments, lines, locks and
 * asset statuses go through here; every check runs on the server for every POST.
 */
final class ShipmentManager
{
    public const MAX_TEXT_LENGTH = 255;

    /* ------------------------------------------------------------------ */
    /* Checks                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Can the current user ship this asset (destination aside)? Returns null when shippable,
     * otherwise a translated reason.
     *
     * @param int $reship_line_id when re-shipping: the missing line whose lock may be taken over
     */
    public static function checkItemShippable(CommonDBTM $item, int $reship_line_id = 0): ?string
    {
        $config = Config::getInstance();

        if (!Shipment::canShip()) {
            return __('You do not have the right to ship items.', 'transitmanager');
        }
        if (!$config->isReadyForShipping()) {
            return __('Shipping is disabled until a transfer profile is configured.', 'transitmanager');
        }
        if (!in_array($item::class, $config->getItemtypes(), true)) {
            return __('This type of item cannot be shipped.', 'transitmanager');
        }
        if ($item->isNewItem()) {
            return __('Item not found.', 'transitmanager');
        }
        if ((int) ($item->fields['is_deleted'] ?? 0) === 1) {
            return __('Items in the trashbin cannot be shipped.', 'transitmanager');
        }
        if ((int) ($item->fields['is_template'] ?? 0) === 1) {
            return __('Templates cannot be shipped.', 'transitmanager');
        }
        if (!Session::haveAccessToEntity($item->getEntityID()) || !$item->canViewItem()) {
            return __('This item is not in your active entities.', 'transitmanager');
        }
        if ((int) $config->fields['require_item_update_right'] === 1 && !$item->canUpdateItem()) {
            return __('You need the right to update this item to ship it.', 'transitmanager');
        }
        $lock = TransitLock::get($item::class, (int) $item->getID());
        if (
            $lock !== null
            && ($reship_line_id === 0 || (int) $lock['plugin_transitmanager_shipments_items_id'] !== $reship_line_id)
        ) {
            return __('This item is already in transit.', 'transitmanager');
        }
        return null;
    }

    /**
     * Missing lines to re-ship (SPEC §5.2), checked for the current user: the line can be
     * re-shipped, the old shipment allows it, the user has the cancel check on it (§4.5), and
     * the line still holds the item's lock.
     *
     * @param mixed $posted line ids (untrusted)
     * @param string[] $errors
     * @return array<string, array> "itemtype:id" => line row (with 'shipment_name')
     */
    public static function loadReshipLines(mixed $posted, array &$errors): array
    {
        $lines = [];
        foreach (is_array($posted) ? $posted : [] as $line_id) {
            $line_id = filter_var($line_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($line_id === false) {
                continue;
            }
            $line     = new Shipment_Item();
            $shipment = new Shipment();
            if (
                !$line->getFromDB($line_id)
                || !$shipment->getFromDB((int) $line->fields[Shipment_Item::$items_id])
                || !$shipment->isSenderAuthority()
            ) {
                $errors[] = __('One of the items to re-ship was not found, or you cannot re-ship it.', 'transitmanager');
                continue;
            }
            $name = (string) ($line->getSnapshot()['name'] ?? ('#' . $line->fields['items_id']));
            if (!Workflow::allows(Workflow::ACTION_RESHIP, (string) $line->fields['line_status'])) {
                $errors[] = sprintf(__('%s: only missing items can be re-shipped.', 'transitmanager'), $name);
                continue;
            }
            if (!in_array($shipment->fields['status'], Workflow::ACTIONABLE_SHIPMENT_STATUSES[Workflow::ACTION_RESHIP], true)) {
                $errors[] = sprintf(__('%1$s: shipment %2$s is being processed. Try again in a moment.', 'transitmanager'), $name, $shipment->fields['name']);
                continue;
            }
            $lines[$line->fields['itemtype'] . ':' . $line->fields['items_id']] = $line->fields + [
                'shipment_name' => (string) $shipment->fields['name'],
            ];
        }
        return $lines;
    }

    /**
     * @param array<string, array> $reship as returned by loadReshipLines()
     * @return array<string, int[]> itemtype => ids
     */
    private static function reshipItems(array $reship): array
    {
        $items = [];
        foreach ($reship as $line) {
            $items[(string) $line['itemtype']][] = (int) $line['items_id'];
        }
        return $items;
    }

    /**
     * Destination rules for one item (SPEC §4.2.5). Returns null when valid.
     */
    public static function checkDestination(CommonDBTM $item, int $destination): ?string
    {
        if ($destination < 0) {
            return __('Choose a destination entity.', 'transitmanager');
        }
        $entity = new Entity();
        if (!$entity->getFromDB($destination)) {
            return __('The destination entity does not exist.', 'transitmanager');
        }

        $source = $item->getEntityID();
        if ($destination === $source) {
            return __('The destination must be different from the source entity.', 'transitmanager');
        }

        // A recursive item is already visible in its entity's children: nothing to ship.
        if (
            (int) ($item->fields['is_recursive'] ?? 0) === 1
            && in_array($destination, getSonsOf('glpi_entities', $source), false)
        ) {
            return sprintf(
                __('%s is shared with child entities and is already visible in the destination.', 'transitmanager'),
                $item->getNameID()
            );
        }

        return null;
    }

    /**
     * Possible destinations, as entity id => complete name. Lists every entity (names only,
     * SPEC §12.4) except the source.
     *
     * @return array<int, string>
     */
    public static function getDestinationChoices(int $source): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $choices = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'completename'],
                'FROM'   => Entity::getTable(),
                'WHERE'  => ['NOT' => ['id' => $source]],
                'ORDER'  => 'completename',
            ]) as $row
        ) {
            $choices[(int) $row['id']] = (string) $row['completename'];
        }
        return $choices;
    }

    /* ------------------------------------------------------------------ */
    /* Ship form data                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Load the requested items for the ship form and add their connected peripherals.
     *
     * @param array<string, int[]> $requested itemtype => ids (untrusted)
     * @param array<string, array> $reship missing lines being re-shipped (loadReshipLines())
     * @return array{items: array, connected: array, errors: string[], source: int|null, reship: int[], default_destination: int}
     */
    public static function prepareShipForm(array $requested, array $reship = []): array
    {
        $result = ['items' => [], 'connected' => [], 'errors' => [], 'source' => null, 'reship' => [], 'default_destination' => -1];
        $seen   = [];

        $requested = array_merge_recursive(self::normalizeItems($requested), self::reshipItems($reship));
        foreach (self::normalizeItems($requested) as $itemtype => $ids) {
            foreach ($ids as $id) {
                $item = getItemForItemtype($itemtype);
                if (!$item || !$item->getFromDB($id)) {
                    $result['errors'][] = sprintf(__('%1$s #%2$d not found.', 'transitmanager'), $itemtype, $id);
                    continue;
                }
                $old_line = $reship[$itemtype . ':' . $id] ?? null;
                $reason   = self::checkItemShippable($item, $old_line !== null ? (int) $old_line['id'] : 0);
                if ($reason !== null) {
                    $result['errors'][] = sprintf('%s: %s', $item->getNameID(), $reason);
                    continue;
                }
                $result['source'] ??= $item->getEntityID();
                if ($item->getEntityID() !== $result['source']) {
                    $result['errors'][] = sprintf(
                        __('%s is in another entity: items from different entities must be shipped separately.', 'transitmanager'),
                        $item->getNameID()
                    );
                    continue;
                }
                $seen[$itemtype . ':' . $id] = true;
                $result['items'][] = self::describeItem($item) + [
                    'reshipped_from' => $old_line !== null ? $old_line['shipment_name'] : '',
                ];
                if ($old_line !== null) {
                    $result['reship'][] = (int) $old_line['id'];
                }
            }
        }

        // Re-shipping from one shipment: offer its destination again.
        $old_shipments = array_unique(array_map(static fn($line) => (int) $line[Shipment_Item::$items_id], $reship));
        if (count($old_shipments) === 1) {
            $old = new Shipment();
            if ($old->getFromDB(reset($old_shipments))) {
                $result['default_destination'] = (int) $old->fields['destination_entities_id'];
            }
        }

        // Connected peripherals of shipped hosts, offered pre-ticked (SPEC decision "connected items").
        // Types the transfer profile moves with their host are mandatory ("forced"): the host
        // can't be shipped without them (see checkConnectedItems()).
        $moved_types = Config::getInstance()->getConnectedTypesMovedWithHost();
        foreach ($result['items'] as $index => $host) {
            $host_connected = [];
            $blocked        = null;
            foreach (self::getConnectedItems($host['itemtype'], $host['items_id']) as $peripheral) {
                $key = $peripheral::class . ':' . $peripheral->getID();
                if (isset($seen[$key])) {
                    continue;
                }
                $forced = in_array($peripheral::class, $moved_types, true);
                $reason = self::checkItemShippable($peripheral);
                if ($reason === null && $peripheral->getEntityID() !== $result['source']) {
                    $reason = __('it is in another entity.', 'transitmanager');
                }
                if ($reason !== null) {
                    if ($forced) {
                        $blocked = sprintf(
                            __('%1$s cannot be shipped: the transfer profile moves its connected item %2$s with it, which cannot be shipped (%3$s)', 'transitmanager'),
                            $host['name'],
                            $peripheral->getNameID(),
                            $reason
                        );
                        break;
                    }
                    continue;
                }
                $host_connected[$key] = self::describeItem($peripheral) + [
                    'host'   => $host['name'],
                    'forced' => $forced,
                ];
            }

            if ($blocked !== null) {
                $result['errors'][] = $blocked;
                unset($result['items'][$index]);
                continue;
            }
            foreach ($host_connected as $key => $connected) {
                $seen[$key] = true;
                $result['connected'][] = $connected;
            }
        }
        $result['items'] = array_values($result['items']);
        if ($result['items'] === []) {
            $result['connected'] = [];
            $result['source']    = null;
            $result['reship']    = [];
        }

        return $result;
    }

    /**
     * @return CommonDBTM[] peripherals currently connected to the given host
     */
    public static function getConnectedItems(string $itemtype, int $items_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!in_array($itemtype, Asset_PeripheralAsset::getPeripheralHostItemtypes(), true)) {
            return [];
        }

        $items = [];
        foreach (
            $DB->request([
                'SELECT' => ['itemtype_peripheral', 'items_id_peripheral'],
                'FROM'   => Asset_PeripheralAsset::getTable(),
                'WHERE'  => [
                    'itemtype_asset' => $itemtype,
                    'items_id_asset' => $items_id,
                ],
            ]) as $row
        ) {
            $peripheral = getItemForItemtype($row['itemtype_peripheral']);
            if ($peripheral && $peripheral->getFromDB((int) $row['items_id_peripheral'])) {
                $items[] = $peripheral;
            }
        }
        return $items;
    }

    /**
     * Fields shown in forms and stored as the line snapshot (SPEC §4.4).
     *
     * @return array<string, mixed>
     */
    public static function describeItem(CommonDBTM $item): array
    {
        $model_field = $item->getModelForeignKeyField();
        $type_field  = $item->getTypeForeignKeyField();
        $model_class = $item->getModelClass();
        $type_class  = $item->getTypeClass();

        return [
            'itemtype'      => $item::class,
            'items_id'      => (int) $item->getID(),
            'type_label'    => $item::getTypeName(1),
            'name'          => (string) ($item->fields['name'] ?? ''),
            'serial'        => (string) ($item->fields['serial'] ?? ''),
            'otherserial'   => (string) ($item->fields['otherserial'] ?? ''),
            'model'         => $model_field !== null && $model_class !== null && !empty($item->fields[$model_field])
                ? Dropdown::getDropdownName($model_class::getTable(), (int) $item->fields[$model_field])
                : '',
            'type'          => $type_field !== null && $type_class !== null && !empty($item->fields[$type_field])
                ? Dropdown::getDropdownName($type_class::getTable(), (int) $item->fields[$type_field])
                : '',
            'manufacturer'  => !empty($item->fields['manufacturers_id'])
                ? Dropdown::getDropdownName('glpi_manufacturers', (int) $item->fields['manufacturers_id'])
                : '',
            'status'        => !empty($item->fields['states_id'])
                ? Dropdown::getDropdownName('glpi_states', (int) $item->fields['states_id'])
                : '',
            'source_entity' => Dropdown::getDropdownName('glpi_entities', $item->getEntityID()),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Ship                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Create a shipment. Every input is untrusted and rechecked.
     *
     * @param array<string, int[]> $requested itemtype => ids
     * @param array{carrier?: string, tracking_number?: string, expected_date?: string, comment?: string} $details
     * @param mixed $reship_line_ids missing lines whose items go out again in this shipment (untrusted)
     *
     * @throws ShipmentException with every reason the shipment was refused
     */
    public static function ship(array $requested, int $destination, array $details, mixed $reship_line_ids = []): Shipment
    {
        /** @var \DBmysql $DB */
        global $DB;

        $errors = [];
        $items  = [];
        $source = null;

        if (!Shipment::canShip()) {
            throw new ShipmentException([__('You do not have the right to ship items.', 'transitmanager')]);
        }

        $reship    = self::loadReshipLines($reship_line_ids, $errors);
        $requested = array_merge_recursive(self::normalizeItems($requested), self::reshipItems($reship));

        foreach (self::normalizeItems($requested) as $itemtype => $ids) {
            foreach ($ids as $id) {
                $item = getItemForItemtype($itemtype);
                if (!$item || !$item->getFromDB($id)) {
                    $errors[] = sprintf(__('%1$s #%2$d not found.', 'transitmanager'), $itemtype, $id);
                    continue;
                }
                $old_line = $reship[$itemtype . ':' . $id] ?? null;
                $reason   = self::checkItemShippable($item, $old_line !== null ? (int) $old_line['id'] : 0)
                    ?? self::checkDestination($item, $destination);
                if ($reason !== null) {
                    $errors[] = sprintf('%s: %s', $item->getNameID(), $reason);
                    continue;
                }
                $source ??= $item->getEntityID();
                if ($item->getEntityID() !== $source) {
                    $errors[] = sprintf(
                        __('%s is in another entity: items from different entities must be shipped separately.', 'transitmanager'),
                        $item->getNameID()
                    );
                    continue;
                }
                $items[] = $item;
            }
        }

        if ($items === [] && $errors === []) {
            $errors[] = __('Select at least one item to ship.', 'transitmanager');
        }

        // A re-shipped line is only released if its item really goes into this shipment.
        $shipping = [];
        foreach ($items as $item) {
            $shipping[$item::class . ':' . $item->getID()] = true;
        }
        foreach ($reship as $key => $old_line) {
            // Items that failed a check above already have their error; this catches the ones
            // normalizeItems() dropped silently (itemtype no longer configured).
            if (!isset($shipping[$key]) && !in_array($old_line['itemtype'], Config::getInstance()->getItemtypes(), true)) {
                $errors[] = sprintf(
                    __('%s cannot be re-shipped: this type of item can no longer be shipped.', 'transitmanager'),
                    (string) (json_decode((string) $old_line['snapshot'], true)['name'] ?? ('#' . $old_line['items_id']))
                );
            }
        }

        array_push($errors, ...self::checkConnectedItems($items));

        $clean_details = self::validateDetails($details, $errors);

        if ($errors !== []) {
            throw new ShipmentException($errors);
        }

        $config      = Config::getInstance();
        $transit_sid = (int) $config->fields['states_id_in_transit'];

        // Which shipped hosts are peripherals connected to (for is_connected_to).
        $hosts = [];
        foreach ($items as $item) {
            foreach (self::getConnectedItems($item::class, (int) $item->getID()) as $peripheral) {
                $hosts[$peripheral::class . ':' . $peripheral->getID()] = $item;
            }
        }

        $DB->beginTransaction();
        try {
            $shipment = new Shipment();
            $shipments_id = $shipment->add([
                'entities_id'             => $source,
                'is_recursive'            => 0,
                'destination_entities_id' => $destination,
                'status'                  => Shipment::STATUS_IN_TRANSIT,
                'users_id_sender'         => Session::getLoginUserID(),
                'date_shipped'            => $_SESSION['glpi_currenttime'],
            ] + $clean_details);
            if (!$shipments_id) {
                throw new \RuntimeException('Shipment could not be created.');
            }

            // Re-ship: the old missing lines become "reshipped" and hand their lock over. The old
            // shipments are claimed first, like any other line action (SPEC §5.2).
            $claimed = [];
            foreach ($reship as $old_line) {
                $old_sid = (int) $old_line[Shipment_Item::$items_id];
                if (!isset($claimed[$old_sid])) {
                    if (!Workflow::claim($old_sid, Workflow::ACTIONABLE_SHIPMENT_STATUSES[Workflow::ACTION_RESHIP])) {
                        throw new ShipmentException([sprintf(__('Shipment %s is being processed by someone else. Try again in a moment.', 'transitmanager'), $old_line['shipment_name'])]);
                    }
                    $claimed[$old_sid] = [];
                }
                $DB->update(Shipment_Item::getTable(), [
                    'line_status'     => Shipment_Item::STATUS_RESHIPPED,
                    'users_id_status' => (int) Session::getLoginUserID(),
                    'date_status'     => $_SESSION['glpi_currenttime'],
                    'reshipped_to'    => $shipments_id,
                    'error_message'   => null,
                    'date_mod'        => $_SESSION['glpi_currenttime'],
                ], ['id' => (int) $old_line['id'], 'line_status' => Workflow::fromStatuses(Workflow::ACTION_RESHIP)]);
                if ($DB->affectedRows() !== 1) {
                    throw new ShipmentException([__('One of the items to re-ship changed in the meantime. Reload the page and try again.', 'transitmanager')]);
                }
                TransitLock::unlock((string) $old_line['itemtype'], (int) $old_line['items_id'], (int) $old_line['id']);
                $claimed[$old_sid][] = (string) (json_decode((string) $old_line['snapshot'], true)['name'] ?? ('#' . $old_line['items_id']));
            }

            $line_ids = [];
            foreach ($items as $item) {
                // A re-shipped item keeps the status it had before the FIRST shipment, so a
                // later cancel or return restores that one, not the in-transit status.
                $old_line = $reship[$item::class . ':' . $item->getID()] ?? null;
                $previous = (int) ($item->fields['states_id'] ?? 0);
                $applied  = 0;
                if (
                    $old_line !== null
                    && (int) $old_line['applied_states_id'] > 0
                    && (int) $old_line['applied_states_id'] === $previous
                ) {
                    $previous = (int) $old_line['previous_states_id'];
                    $applied  = (int) $old_line['applied_states_id'];
                }

                $line = new Shipment_Item();
                $line_id = $line->add([
                    Shipment_Item::$items_id => $shipments_id,
                    'itemtype'               => $item::class,
                    'items_id'               => (int) $item->getID(),
                    'line_status'            => Shipment_Item::STATUS_IN_TRANSIT,
                    'previous_states_id'     => $previous,
                    'applied_states_id'      => $applied,
                    'snapshot'               => json_encode(self::describeItem($item)),
                    'is_connected_to'        => 0,
                ]);
                if (!$line_id) {
                    throw new \RuntimeException(sprintf('Shipment line for %s could not be created.', $item->getNameID()));
                }
                $line_ids[$item::class . ':' . $item->getID()] = $line_id;

                // Throws on duplicate (UNIQUE key): concurrent shipment of the same item.
                TransitLock::lock($item::class, (int) $item->getID(), $line_id);
            }

            // Record which line each connected peripheral belongs to.
            foreach ($hosts as $key => $host) {
                $host_key = $host::class . ':' . $host->getID();
                if (isset($line_ids[$key], $line_ids[$host_key])) {
                    $DB->update(Shipment_Item::getTable(), ['is_connected_to' => $line_ids[$host_key]], ['id' => $line_ids[$key]]);
                }
            }

            // In-transit status, under the guard (the items are locked now).
            if ($transit_sid > 0) {
                self::applyStatus($items, $transit_sid, $line_ids);
            }

            foreach ($items as $item) {
                self::assetHistory($item, sprintf(
                    __('Shipped to %1$s (shipment %2$s)', 'transitmanager'),
                    Dropdown::getDropdownName('glpi_entities', $destination),
                    $shipment->fields['name']
                ));
            }

            foreach ($claimed as $old_sid => $names) {
                Log::history($old_sid, Shipment::class, [0, '', sprintf(
                    __('Re-shipped in %1$s: %2$s', 'transitmanager'),
                    $shipment->fields['name'],
                    implode(', ', $names)
                )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
                Workflow::finish($old_sid);
            }
            if ($reship !== []) {
                Log::history($shipments_id, Shipment::class, [0, '', sprintf(
                    __('Re-shipment of missing items from %s', 'transitmanager'),
                    implode(', ', array_unique(array_column($reship, 'shipment_name')))
                )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            }

            $DB->commit();
        } catch (ShipmentException $e) {
            $DB->rollBack();
            TransitLock::clearCache();
            throw $e;
        } catch (Throwable $e) {
            $DB->rollBack();
            TransitLock::clearCache();
            Toolbox::logInFile('transitmanager', sprintf("[ship failed] %s\n", $e->getMessage()));

            if (str_contains($e->getMessage(), 'Duplicate')) {
                throw new ShipmentException([__('One of the items was shipped by someone else in the meantime. Please try again.', 'transitmanager')]);
            }
            throw new ShipmentException([__('The shipment could not be created. Nothing was changed.', 'transitmanager')]);
        }

        // P4: raise the "shipped" notification here, after commit.

        return $shipment;
    }

    /* ------------------------------------------------------------------ */
    /* Cancel                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Cancel an in-transit shipment (SPEC §5.2): restore statuses we changed, unlock, log.
     * In-transit (and missing) lines become cancelled; refused lines are returned, which is
     * the same for the asset.
     *
     * @throws ShipmentException
     */
    public static function cancel(int $shipments_id, string $reason): Shipment
    {
        /** @var \DBmysql $DB */
        global $DB;

        $shipment = new Shipment();
        if (!$shipment->getFromDB($shipments_id)) {
            throw new ShipmentException([__('Shipment not found.', 'transitmanager')]);
        }
        if (!$shipment->canCancel()) {
            throw new ShipmentException([__('You cannot cancel this shipment.', 'transitmanager')]);
        }
        $reason = mb_substr(trim($reason), 0, 65535);

        $DB->beginTransaction();
        try {
            // Atomic claim: only one request can move the shipment out of in_transit.
            $DB->update(
                Shipment::getTable(),
                [
                    'status'          => Shipment::STATUS_CANCELLED,
                    'date_closed'     => $_SESSION['glpi_currenttime'],
                    'users_id_closer' => Session::getLoginUserID(),
                    'close_reason'    => $reason,
                    'date_mod'        => $_SESSION['glpi_currenttime'],
                ],
                ['id' => $shipments_id, 'status' => Shipment::STATUS_IN_TRANSIT]
            );
            if ($DB->affectedRows() !== 1) {
                throw new ShipmentException([__('This shipment has already been processed by someone else.', 'transitmanager')]);
            }

            foreach (Shipment_Item::getLinesForShipment($shipments_id) as $line) {
                $to = Workflow::targetStatus(Workflow::ACTION_CANCEL, (string) $line['line_status'])
                    ?? Workflow::targetStatus(Workflow::ACTION_ACKNOWLEDGE, (string) $line['line_status']);
                if ($to === null) {
                    continue;
                }

                $DB->update(
                    Shipment_Item::getTable(),
                    [
                        'line_status'     => $to,
                        'users_id_status' => (int) Session::getLoginUserID(),
                        'date_status'     => $_SESSION['glpi_currenttime'],
                        'date_mod'        => $_SESSION['glpi_currenttime'],
                    ],
                    ['id' => $line['id']]
                );

                $item = getItemForItemtype($line['itemtype']);
                if ($item && $item->getFromDB((int) $line['items_id'])) {
                    self::restoreStatus($item, $line);
                    self::assetHistory($item, sprintf(
                        __('Shipment %s cancelled', 'transitmanager'),
                        $shipment->fields['name']
                    ));
                }

                TransitLock::unlock((string) $line['itemtype'], (int) $line['items_id'], (int) $line['id']);
            }

            Log::history(
                $shipments_id,
                Shipment::class,
                [0, '', $reason === ''
                    ? __('Shipment cancelled', 'transitmanager')
                    : sprintf(__('Shipment cancelled: %s', 'transitmanager'), $reason)],
                '',
                Log::HISTORY_LOG_SIMPLE_MESSAGE
            );

            $DB->commit();
        } catch (ShipmentException $e) {
            $DB->rollBack();
            TransitLock::clearCache();
            throw $e;
        } catch (Throwable $e) {
            $DB->rollBack();
            TransitLock::clearCache();
            Toolbox::logInFile('transitmanager', sprintf("[cancel failed] %s: %s\n", $shipment->fields['name'], $e->getMessage()));
            throw new ShipmentException([__('The shipment could not be cancelled. Nothing was changed.', 'transitmanager')]);
        }

        // P4: raise the "cancelled" notification here, after commit.

        $shipment->getFromDB($shipments_id);
        return $shipment;
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Normalise untrusted [itemtype => ids] input: configured itemtypes only, positive ints,
     * no duplicates.
     *
     * @return array<class-string<CommonDBTM>, int[]>
     */
    public static function normalizeItems(mixed $requested): array
    {
        if (!is_array($requested)) {
            return [];
        }
        $allowed = Config::getInstance()->getItemtypes();
        $clean   = [];
        foreach ($requested as $itemtype => $ids) {
            if (!is_string($itemtype) || !in_array($itemtype, $allowed, true) || !is_array($ids)) {
                continue;
            }
            foreach ($ids as $id) {
                $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id !== false) {
                    $clean[$itemtype][$id] = $id;
                }
            }
        }
        return array_map('array_values', $clean);
    }

    /**
     * A host can't be shipped without the connected items the transfer profile moves along
     * with it (keep_dc_*): at receipt, Transfer would either move an item nobody shipped, or
     * hit its lock and roll back (SPEC §6.2).
     *
     * @param CommonDBTM[] $items
     * @return string[] errors
     */
    private static function checkConnectedItems(array $items): array
    {
        $moved_types = Config::getInstance()->getConnectedTypesMovedWithHost();
        if ($moved_types === []) {
            return [];
        }

        $selected = [];
        foreach ($items as $item) {
            $selected[$item::class . ':' . $item->getID()] = true;
        }

        $errors = [];
        foreach ($items as $item) {
            foreach (self::getConnectedItems($item::class, (int) $item->getID()) as $peripheral) {
                if (
                    in_array($peripheral::class, $moved_types, true)
                    && !isset($selected[$peripheral::class . ':' . $peripheral->getID()])
                ) {
                    $errors[] = sprintf(
                        __('%1$s is connected to %2$s, and the transfer profile moves connected items with their host: ship them together, or disconnect %1$s first.', 'transitmanager'),
                        $peripheral->getNameID(),
                        $item->getNameID()
                    );
                }
            }
        }
        return $errors;
    }

    /**
     * @param string[] $errors
     * @return array{carrier: string, tracking_number: string, expected_date: string|null, comment: string}
     */
    private static function validateDetails(array $details, array &$errors): array
    {
        $carrier  = trim((string) ($details['carrier'] ?? ''));
        $tracking = trim((string) ($details['tracking_number'] ?? ''));
        $comment  = trim((string) ($details['comment'] ?? ''));
        $expected = trim((string) ($details['expected_date'] ?? ''));

        if (mb_strlen($carrier) > self::MAX_TEXT_LENGTH || mb_strlen($tracking) > self::MAX_TEXT_LENGTH) {
            $errors[] = sprintf(__('Carrier and tracking number are limited to %d characters.', 'transitmanager'), self::MAX_TEXT_LENGTH);
        }

        $expected_date = null;
        if ($expected !== '' && $expected !== 'NULL') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $expected);
            if ($date === false || $date->format('Y-m-d') !== $expected) {
                $errors[] = __('The expected arrival date is not valid.', 'transitmanager');
            } elseif ($expected < date('Y-m-d', strtotime($_SESSION['glpi_currenttime']))) {
                $errors[] = __('The expected arrival date cannot be in the past.', 'transitmanager');
            } else {
                $expected_date = $expected;
            }
        }

        return [
            'carrier'         => $carrier,
            'tracking_number' => $tracking,
            'expected_date'   => $expected_date,
            'comment'         => $comment,
        ];
    }

    /**
     * Set a GLPI status on locked items, under the guard, and remember it on each line so a
     * cancel only restores what the plugin changed.
     *
     * @param CommonDBTM[] $items
     * @param array<string, int> $line_ids "itemtype:id" => line id
     */
    private static function applyStatus(array $items, int $states_id, array $line_ids): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $guarded = [];
        foreach ($items as $item) {
            if (array_key_exists('states_id', $item->fields)) {
                $guarded[$item::class][] = (int) $item->getID();
            }
        }

        TransferGuard::run($guarded, static function () use ($items, $states_id, $line_ids, $DB): void {
            foreach ($items as $item) {
                if (!array_key_exists('states_id', $item->fields) || (int) $item->fields['states_id'] === $states_id) {
                    continue;
                }
                if (!$item->update(['id' => $item->getID(), 'states_id' => $states_id])) {
                    throw new \RuntimeException(sprintf('Status of %s could not be changed.', $item->getNameID()));
                }
                $DB->update(
                    Shipment_Item::getTable(),
                    ['applied_states_id' => $states_id],
                    ['id' => $line_ids[$item::class . ':' . $item->getID()]]
                );
            }
        });
    }

    /**
     * Put back the status the item had before shipping, but only if the plugin changed it and
     * nobody changed it since.
     */
    public static function restoreStatus(CommonDBTM $item, array $line): void
    {
        $applied = (int) ($line['applied_states_id'] ?? 0);
        if ($applied === 0 || (int) ($item->fields['states_id'] ?? 0) !== $applied) {
            return;
        }

        TransferGuard::run([$item::class => [(int) $item->getID()]], static function () use ($item, $line): void {
            if (!$item->update(['id' => $item->getID(), 'states_id' => (int) $line['previous_states_id']])) {
                throw new \RuntimeException(sprintf('Status of %s could not be restored.', $item->getNameID()));
            }
        });
    }

    public static function assetHistory(CommonDBTM $item, string $message): void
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
