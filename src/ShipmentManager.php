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

    /** glpi_entities.level of direct children of the root entity (the root is level 1). */
    public const TOP_LEVEL = 2;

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
        // Scope first: nothing else (trashbin, template, in transit) is revealed about an item
        // outside the user's entities. Callers must not name it either (isInShipScope()).
        if (!self::isInShipScope($item)) {
            return __('Item not found.', 'transitmanager');
        }
        if ((int) ($item->fields['is_deleted'] ?? 0) === 1) {
            return __('Items in the trashbin cannot be shipped.', 'transitmanager');
        }
        if ((int) ($item->fields['is_template'] ?? 0) === 1) {
            return __('Templates cannot be shipped.', 'transitmanager');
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
     * Is the item one the current user may know about for shipping: it exists, its entity is in
     * the ship scope (active entity + the sub-entities the profile covers, SPEC §4.2; not GLPI's
     * active entities, which depend on the "+" toggle) and the user has READ on its type.
     * Outside it, messages must not contain the item's name.
     */
    public static function isInShipScope(CommonDBTM $item): bool
    {
        return !$item->isNewItem()
            && ShipScope::covers($item->getEntityID())
            && $item::canView();
    }

    /**
     * Error for an item that can't be shipped: named only when the user may see it.
     */
    private static function describeRefusal(CommonDBTM $item, string $itemtype, int $id, string $reason): string
    {
        return self::isInShipScope($item)
            ? sprintf('%s: %s', $item->getNameID(), $reason)
            : sprintf(__('%1$s #%2$d not found.', 'transitmanager'), $itemtype, $id);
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

        if (Config::getInstance()->getDestinationMode() === Config::DESTINATION_TOP_LEVEL) {
            if ((int) $entity->fields['level'] !== self::TOP_LEVEL) {
                return __('Items can only be shipped to a top-level entity.', 'transitmanager');
            }
            if (self::getTopLevelOf($source) === $destination) {
                return __('The destination is the office the item is already in.', 'transitmanager');
            }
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
     * Top-level entity (direct child of the root entity, level 2) that contains $entities_id,
     * or null for the root entity itself.
     */
    public static function getTopLevelOf(int $entities_id): ?int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($entities_id <= 0) {
            return null;
        }
        $candidates   = array_map('intval', array_values(getAncestorsOf('glpi_entities', $entities_id)));
        $candidates[] = $entities_id;
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => Entity::getTable(),
            'WHERE'  => ['id' => $candidates, 'level' => self::TOP_LEVEL],
            'LIMIT'  => 1,
        ])->current();
        return $row ? (int) $row['id'] : null;
    }

    /**
     * Possible destinations for items from the given source entities, as entity id => complete
     * name (names only, SPEC §12.4). Never a source; with the "top level" setting, only direct
     * children of the root entity, without the offices the items are in.
     *
     * @param int[] $sources
     * @return array<int, string>
     */
    public static function getDestinationChoices(array $sources): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $exclude = array_map('intval', $sources);
        $where   = [];
        if (Config::getInstance()->getDestinationMode() === Config::DESTINATION_TOP_LEVEL) {
            $where['level'] = self::TOP_LEVEL;
            foreach ($sources as $source) {
                $office = self::getTopLevelOf((int) $source);
                if ($office !== null) {
                    $exclude[] = $office;
                }
            }
        }
        if ($exclude !== []) {
            $where['NOT'] = ['id' => array_values(array_unique($exclude))];
        }

        $choices = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'completename'],
                'FROM'   => Entity::getTable(),
                'WHERE'  => $where,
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
     * @return array{items: array, connected: array, errors: string[], sources: int[], reship: int[], default_destination: int}
     */
    public static function prepareShipForm(array $requested, array $reship = []): array
    {
        $result = ['items' => [], 'connected' => [], 'errors' => [], 'sources' => [], 'reship' => [], 'default_destination' => -1];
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
                    $result['errors'][] = self::describeRefusal($item, $itemtype, $id, $reason);
                    continue;
                }
                $seen[$itemtype . ':' . $id] = true;
                $result['items'][] = self::describeItem($item) + [
                    'reshipped_from' => $old_line !== null ? $old_line['shipment_name'] : '',
                    'reship_line'    => $old_line !== null ? (int) $old_line['id'] : 0,
                    'host'           => '',
                    'host_key'       => '',
                    'forced'         => false,
                ];
            }
        }

        // Connected peripherals of shipped hosts, offered pre-ticked (SPEC decision "connected
        // items"). Types the transfer profile moves with their host are mandatory ("forced").
        foreach ($result['items'] as $index => $host) {
            $connected = self::getConnectedForForm($host['itemtype'], $host['items_id'], $host['entities_id'], $host['name'], $seen);
            if ($connected['error'] !== null) {
                $result['errors'][] = $connected['error'];
                unset($result['items'][$index]);
                continue;
            }
            foreach ($connected['rows'] as $row) {
                $seen[$row['itemtype'] . ':' . $row['items_id']] = true;
                $result['connected'][] = $row;
            }
        }
        $result['items'] = array_values($result['items']);
        if ($result['items'] === []) {
            $result['connected'] = [];
            return $result;
        }

        foreach ($result['items'] as $row) {
            if ($row['reship_line'] > 0) {
                $result['reship'][] = $row['reship_line'];
            }
        }
        $result['sources'] = array_values(array_unique(array_merge(
            array_column($result['items'], 'entities_id'),
            array_column($result['connected'], 'entities_id')
        )));

        // Re-shipping from one shipment: offer its destination again, if still allowed.
        $old_shipments = array_unique(array_map(static fn($line) => (int) $line[Shipment_Item::$items_id], $reship));
        if (count($old_shipments) === 1) {
            $old = new Shipment();
            if (
                $old->getFromDB(reset($old_shipments))
                && isset(self::getDestinationChoices($result['sources'])[(int) $old->fields['destination_entities_id']])
            ) {
                $result['default_destination'] = (int) $old->fields['destination_entities_id'];
            }
        }

        return $result;
    }

    /**
     * Connected peripherals of a host, as form rows. A peripheral the transfer profile moves with
     * its host (keep_dc_*) is "forced": it must be shippable and in the host's entity (it goes in
     * the same shipment, because receiving the host moves it too), otherwise the host can't be
     * shipped and `error` says why.
     *
     * @param array<string, true> $seen "itemtype:id" already in the form (skipped)
     * @return array{rows: array<int, array>, error: string|null}
     */
    public static function getConnectedForForm(string $itemtype, int $items_id, int $host_entity, string $host_name, array $seen): array
    {
        $moved_types = Config::getInstance()->getConnectedTypesMovedWithHost();
        $rows        = [];
        foreach (self::getConnectedItems($itemtype, $items_id) as $peripheral) {
            $key = $peripheral::class . ':' . $peripheral->getID();
            if (isset($seen[$key])) {
                continue;
            }
            $forced = in_array($peripheral::class, $moved_types, true);
            $reason = self::checkItemShippable($peripheral);
            if ($reason === null && $forced && $peripheral->getEntityID() !== $host_entity) {
                $reason = __('it is in another entity than its host.', 'transitmanager');
            }
            if ($reason !== null) {
                if ($forced) {
                    return ['rows' => [], 'error' => self::isInShipScope($peripheral)
                        ? sprintf(
                            __('%1$s cannot be shipped: the transfer profile moves its connected item %2$s with it, which cannot be shipped (%3$s)', 'transitmanager'),
                            $host_name,
                            $peripheral->getNameID(),
                            $reason
                        )
                        : sprintf(
                            __('%s cannot be shipped: it is connected to an item outside your entities, which the transfer profile would move with it. Ask for it to be disconnected.', 'transitmanager'),
                            $host_name
                        ),
                    ];
                }
                continue;
            }
            $rows[] = self::describeItem($peripheral) + [
                'reshipped_from' => '',
                'reship_line'    => 0,
                'host'           => $host_name,
                'host_key'       => $itemtype . ':' . $items_id,
                'forced'         => $forced,
            ];
        }
        return ['rows' => $rows, 'error' => null];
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
            'entities_id'   => $item->getEntityID(),
            'source_entity' => Dropdown::getDropdownName('glpi_entities', $item->getEntityID()),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Ship                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Create shipments: one per source entity of the selected items (a scan can mix the
     * departments of an office), all with the same destination and details, in one transaction:
     * either every shipment is created or none is. Every input is untrusted and rechecked.
     *
     * @param array<string, int[]> $requested itemtype => ids
     * @param array{carrier?: string, tracking_number?: string, expected_date?: string, comment?: string} $details
     * @param mixed $reship_line_ids missing lines whose items go out again (untrusted)
     *
     * @return Shipment[] the new shipments, ordered by source entity name
     *
     * @throws ShipmentException with every reason nothing was shipped
     */
    public static function ship(array $requested, int $destination, array $details, mixed $reship_line_ids = []): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $errors = [];
        $items  = [];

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
                    $errors[] = self::describeRefusal($item, $itemtype, $id, $reason);
                    continue;
                }
                $items[] = $item;
            }
        }

        if ($items === [] && $errors === []) {
            $errors[] = __('Select at least one item to ship.', 'transitmanager');
        }

        // A re-shipped line is only released if its item really goes into a new shipment.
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
        $dest_name   = Dropdown::getDropdownName('glpi_entities', $destination);

        // One shipment per source entity.
        $groups = [];
        foreach ($items as $item) {
            $groups[$item->getEntityID()][] = $item;
        }

        // Which shipped hosts are peripherals connected to (for is_connected_to).
        $hosts = [];
        foreach ($items as $item) {
            foreach (self::getConnectedItems($item::class, (int) $item->getID()) as $peripheral) {
                $hosts[$peripheral::class . ':' . $peripheral->getID()] = $item;
            }
        }

        $DB->beginTransaction();
        try {
            /** @var array<int, Shipment> $shipments source entity => shipment */
            $shipments   = [];
            /** @var array<string, Shipment> $shipment_of "itemtype:id" => shipment */
            $shipment_of = [];
            foreach ($groups as $source => $group_items) {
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
                $shipments[$source] = $shipment;
                foreach ($group_items as $item) {
                    $shipment_of[$item::class . ':' . $item->getID()] = $shipment;
                }
            }

            // Re-ship: the old missing lines become "reshipped" and hand their lock over. The old
            // shipments are claimed first, like any other line action (SPEC §5.2).
            $claimed      = [];  // old shipment id => [new shipment name => [item names]]
            $reshipped_in = [];  // new shipment id => [old shipment names]
            foreach ($reship as $key => $old_line) {
                $old_sid = (int) $old_line[Shipment_Item::$items_id];
                $new     = $shipment_of[$key];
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
                    'reshipped_to'    => $new->getID(),
                    'error_message'   => null,
                    'date_mod'        => $_SESSION['glpi_currenttime'],
                ], ['id' => (int) $old_line['id'], 'line_status' => Workflow::fromStatuses(Workflow::ACTION_RESHIP)]);
                if ($DB->affectedRows() !== 1) {
                    throw new ShipmentException([__('One of the items to re-ship changed in the meantime. Reload the page and try again.', 'transitmanager')]);
                }
                TransitLock::unlock((string) $old_line['itemtype'], (int) $old_line['items_id'], (int) $old_line['id']);
                $claimed[$old_sid][(string) $new->fields['name']][] = (string) (json_decode((string) $old_line['snapshot'], true)['name'] ?? ('#' . $old_line['items_id']));
                $reshipped_in[$new->getID()][$old_line['shipment_name']] = true;
            }

            $line_ids = [];
            foreach ($items as $item) {
                $key = $item::class . ':' . $item->getID();
                // A re-shipped item keeps the status it had before the FIRST shipment, so a
                // later cancel or return restores that one, not the in-transit status.
                $old_line = $reship[$key] ?? null;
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
                    Shipment_Item::$items_id => $shipment_of[$key]->getID(),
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
                $line_ids[$key] = $line_id;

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
                    $dest_name,
                    $shipment_of[$item::class . ':' . $item->getID()]->fields['name']
                ));
            }

            foreach ($claimed as $old_sid => $by_new) {
                foreach ($by_new as $new_name => $names) {
                    Log::history($old_sid, Shipment::class, [0, '', sprintf(
                        __('Re-shipped in %1$s: %2$s', 'transitmanager'),
                        $new_name,
                        implode(', ', $names)
                    )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
                }
                Workflow::finish($old_sid);
            }
            foreach ($reshipped_in as $new_id => $old_names) {
                Log::history($new_id, Shipment::class, [0, '', sprintf(
                    __('Re-shipment of missing items from %s', 'transitmanager'),
                    implode(', ', array_keys($old_names))
                )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            }

            // Shipments created together: each one names the others.
            if (count($shipments) > 1) {
                $all = array_map(static fn(Shipment $s) => (string) $s->fields['name'], $shipments);
                foreach ($shipments as $shipment) {
                    Log::history($shipment->getID(), Shipment::class, [0, '', sprintf(
                        __('Shipped together with %s (one shipment per source entity)', 'transitmanager'),
                        implode(', ', array_diff($all, [(string) $shipment->fields['name']]))
                    )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
                }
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

        // After commit: one "shipped" notification per shipment.
        foreach ($shipments as $shipment) {
            Notifier::raise(NotificationTargetShipment::EVENT_SHIPPED, $shipment->getID());
        }

        uasort($shipments, static fn(Shipment $a, Shipment $b) => strnatcasecmp(
            Dropdown::getDropdownName('glpi_entities', (int) $a->fields['entities_id']),
            Dropdown::getDropdownName('glpi_entities', (int) $b->fields['entities_id'])
        ));
        return array_values($shipments);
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
        $reason          = mb_substr(trim($reason), 0, 65535);
        $cancelled_lines = [];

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
                $cancelled_lines[] = (int) $line['id'];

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

        Notifier::raise(NotificationTargetShipment::EVENT_CANCELLED, $shipments_id, $cancelled_lines, $reason);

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
                if (!in_array($peripheral::class, $moved_types, true)) {
                    continue;
                }
                if (!self::isInShipScope($peripheral)) {
                    $errors[] = sprintf(
                        __('%s is connected to an item outside your entities, which the transfer profile would move with it. Ask for it to be disconnected.', 'transitmanager'),
                        $item->getNameID()
                    );
                } elseif (!isset($selected[$peripheral::class . ':' . $peripheral->getID()])) {
                    $errors[] = sprintf(
                        __('%1$s is connected to %2$s, and the transfer profile moves connected items with their host: ship them together, or disconnect %1$s first.', 'transitmanager'),
                        $peripheral->getNameID(),
                        $item->getNameID()
                    );
                } elseif ($peripheral->getEntityID() !== $item->getEntityID()) {
                    // Different source entity = different shipment, but receiving the host moves
                    // the peripheral too: they must travel in the same shipment.
                    $errors[] = sprintf(
                        __('%1$s is connected to %2$s but is in another entity, and the transfer profile moves connected items with their host. Move it to the same entity, or disconnect it first.', 'transitmanager'),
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
