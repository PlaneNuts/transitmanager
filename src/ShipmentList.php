<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use Dropdown;

/**
 * The single shipments list (SPEC.md §8.4–8.5): incoming and outgoing in one table, with filters.
 *
 * A custom query rather than GLPI's search engine: incoming shipments are addressed to entities
 * that may be outside the session's active entities (Receive is read from every profile, §4.3),
 * and the search engine only ever shows the active entities.
 *
 * Scope, matching Shipment::canViewItem():
 * - outgoing: source entity in the ship scope (ShipScope) or the active entities, with a
 *   sender-side right;
 * - incoming: destination among ReceiptManager::getIncomingEntities().
 * Every filter only narrows that scope. Filter values come from the request and are whitelisted.
 */
final class ShipmentList
{
    public const DIRECTION_ALL      = 'all';
    public const DIRECTION_INCOMING = 'incoming';
    public const DIRECTION_OUTGOING = 'outgoing';

    /** Status filter: not finished yet. */
    public const STATUS_OPEN = 'open';
    public const STATUS_ALL  = 'all';

    public const OPEN_STATUSES = [
        Shipment::STATUS_IN_TRANSIT,
        Shipment::STATUS_RECEIVING,
        Shipment::STATUS_PARTIALLY_RECEIVED,
        Shipment::STATUS_REFUSED,
    ];

    /** Sortable columns => SQL column. */
    public const SORTS = [
        'name'          => 'name',
        'status'        => 'status',
        'date_shipped'  => 'date_shipped',
        'expected_date' => 'expected_date',
    ];

    /** @var int[] */
    private array $outgoing_entities;
    /** @var int[] */
    private array $incoming_entities;

    public function __construct()
    {
        $this->outgoing_entities = Shipment::canViewOutgoing()
            ? array_values(array_unique(array_merge(
                ShipScope::getEntities(),
                array_map('intval', $_SESSION['glpiactiveentities'] ?? [])
            )))
            : [];
        $this->incoming_entities = Shipment::canViewIncoming()
            ? ReceiptManager::getIncomingEntities()
            : [];
    }

    public function canView(): bool
    {
        return $this->outgoing_entities !== [] || $this->incoming_entities !== [];
    }

    /**
     * Directions the user can see at all (the direction filter only offers these).
     *
     * @return array<string, string>
     */
    public function getDirectionChoices(): array
    {
        $choices = [];
        if ($this->outgoing_entities !== [] && $this->incoming_entities !== []) {
            $choices[self::DIRECTION_ALL] = __('Incoming and outgoing', 'transitmanager');
        }
        if ($this->incoming_entities !== []) {
            $choices[self::DIRECTION_INCOMING] = __('Incoming', 'transitmanager');
        }
        if ($this->outgoing_entities !== []) {
            $choices[self::DIRECTION_OUTGOING] = __('Outgoing', 'transitmanager');
        }
        return $choices;
    }

    /**
     * @return array<string, string>
     */
    public static function getStatusChoices(): array
    {
        return [
            self::STATUS_OPEN => __('Open (not finished)', 'transitmanager'),
            self::STATUS_ALL  => __('All statuses', 'transitmanager'),
        ] + Shipment::getStatuses();
    }

    /**
     * Whitelist the request into filters.
     *
     * @return array{direction: string, status: string, entity: int, q: string, overdue: bool, sort: string, order: string, start: int}
     */
    public function readFilters(array $request): array
    {
        $directions = $this->getDirectionChoices();
        $direction  = (string) ($request['direction'] ?? '');
        if (!isset($directions[$direction])) {
            $direction = (string) array_key_first($directions);
        }

        $status = (string) ($request['status'] ?? self::STATUS_OPEN);
        if (!isset(self::getStatusChoices()[$status])) {
            $status = self::STATUS_OPEN;
        }

        $sort = (string) ($request['sort'] ?? 'date_shipped');
        if (!isset(self::SORTS[$sort])) {
            $sort = 'date_shipped';
        }

        $entity = filter_var($request['entity'] ?? -1, FILTER_VALIDATE_INT);

        return [
            'direction' => $direction,
            'status'    => $status,
            'entity'    => $entity === false ? -1 : $entity,
            'q'         => mb_substr(trim((string) ($request['q'] ?? '')), 0, 255),
            'overdue'   => !empty($request['overdue']),
            'sort'      => $sort,
            'order'     => strtoupper((string) ($request['order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC',
            'start'     => max(0, (int) ($request['start'] ?? 0)),
        ];
    }

    /**
     * Visibility for one direction, or both. Never empty-IN: a side without entities is left out.
     */
    private function getScopeCriteria(string $direction): array
    {
        $or = [];
        if ($direction !== self::DIRECTION_INCOMING && $this->outgoing_entities !== []) {
            $or[] = ['entities_id' => $this->outgoing_entities];
        }
        if ($direction !== self::DIRECTION_OUTGOING && $this->incoming_entities !== []) {
            $or[] = ['destination_entities_id' => $this->incoming_entities];
        }
        // Nothing visible: a condition that matches no row.
        return $or === [] ? ['id' => 0] : ['OR' => $or];
    }

    /**
     * Entities found on either side of the shipments in scope, for the entity filter. Only
     * names already shown in the list, so nothing new is disclosed.
     *
     * @return array<int, string>
     */
    public function getEntityChoices(string $direction): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach (
            $DB->request([
                'SELECT'   => ['entities_id', 'destination_entities_id'],
                'DISTINCT' => true,
                'FROM'     => Shipment::getTable(),
                'WHERE'    => [$this->getScopeCriteria($direction)],
            ]) as $row
        ) {
            $ids[(int) $row['entities_id']]             = true;
            $ids[(int) $row['destination_entities_id']] = true;
        }

        $choices = [];
        foreach (array_keys($ids) as $id) {
            $choices[$id] = Dropdown::getDropdownName('glpi_entities', $id);
        }
        asort($choices, SORT_NATURAL | SORT_FLAG_CASE);
        return [-1 => __('All entities', 'transitmanager')] + $choices;
    }

    /**
     * @param array{direction: string, status: string, entity: int, q: string, overdue: bool} $filters
     */
    private function getCriteria(array $filters): array
    {
        $where = [$this->getScopeCriteria($filters['direction'])];

        if ($filters['status'] === self::STATUS_OPEN) {
            $where[] = ['status' => self::OPEN_STATUSES];
        } elseif ($filters['status'] !== self::STATUS_ALL) {
            $where[] = ['status' => $filters['status']];
        }

        if ($filters['entity'] >= 0) {
            $where[] = ['OR' => [
                ['entities_id' => $filters['entity']],
                ['destination_entities_id' => $filters['entity']],
            ]];
        }

        if ($filters['q'] !== '') {
            $like    = ['LIKE', '%' . addcslashes($filters['q'], '%_\\') . '%'];
            $where[] = ['OR' => [
                ['name' => $like],
                ['tracking_number' => $like],
                ['carrier' => $like],
            ]];
        }

        if ($filters['overdue']) {
            $where[] = ['is_overdue' => 1];
        }

        return $where;
    }

    /**
     * One page of rows.
     *
     * @return array{rows: array<int, array>, total: int, start: int, limit: int}
     */
    public function getPage(array $filters): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $where = $this->getCriteria($filters);
        $limit = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));
        $total = countElementsInTable(Shipment::getTable(), $where);
        $start = $filters['start'] < $total ? $filters['start'] : 0;

        $shipments = iterator_to_array($DB->request([
            'FROM'  => Shipment::getTable(),
            'WHERE' => $where,
            'ORDER' => [self::SORTS[$filters['sort']] . ' ' . $filters['order'], 'id ' . $filters['order']],
            'START' => $start,
            'LIMIT' => $limit,
        ]), false);

        // Item counts for the page: total, waiting to arrive, waiting for the sender.
        $counts = [];
        if ($shipments !== []) {
            $fk = Shipment_Item::$items_id;
            foreach (
                $DB->request([
                    'SELECT'  => [$fk, 'line_status'],
                    'COUNT'   => 'cpt',
                    'FROM'    => Shipment_Item::getTable(),
                    'WHERE'   => [$fk => array_column($shipments, 'id')],
                    'GROUPBY' => [$fk, 'line_status'],
                ]) as $row
            ) {
                $id = (int) $row[$fk];
                $counts[$id]['total'] = ($counts[$id]['total'] ?? 0) + (int) $row['cpt'];
                if (in_array($row['line_status'], ReceiptManager::RECEIVABLE_LINE_STATUSES, true)) {
                    $counts[$id]['awaiting'] = ($counts[$id]['awaiting'] ?? 0) + (int) $row['cpt'];
                }
                if ($row['line_status'] === Shipment_Item::STATUS_REFUSED) {
                    $counts[$id]['refused'] = ($counts[$id]['refused'] ?? 0) + (int) $row['cpt'];
                }
            }
        }

        $rows = [];
        foreach ($shipments as $shipment) {
            $id          = (int) $shipment['id'];
            $source      = (int) $shipment['entities_id'];
            $destination = (int) $shipment['destination_entities_id'];
            $rows[] = [
                'url'           => Shipment::getFormURLWithID($id),
                'reference'     => (string) $shipment['name'],
                'outgoing'      => in_array($source, $this->outgoing_entities, true),
                'incoming'      => in_array($destination, $this->incoming_entities, true),
                'status'        => (string) $shipment['status'],
                'status_label'  => Shipment::getStatusLabel((string) $shipment['status']),
                'is_overdue'    => (int) $shipment['is_overdue'] === 1,
                'source'        => Dropdown::getDropdownName('glpi_entities', $source),
                'destination'   => Dropdown::getDropdownName('glpi_entities', $destination),
                'sender'        => getUserName((int) $shipment['users_id_sender']),
                'carrier'       => (string) $shipment['carrier'],
                'tracking'      => (string) $shipment['tracking_number'],
                'date_shipped'  => $shipment['date_shipped'],
                'expected_date' => $shipment['expected_date'],
                'total'         => $counts[$id]['total'] ?? 0,
                'awaiting'      => $counts[$id]['awaiting'] ?? 0,
                'refused'       => $counts[$id]['refused'] ?? 0,
            ];
        }

        return ['rows' => $rows, 'total' => $total, 'start' => $start, 'limit' => $limit];
    }

    public static function getUrl(array $params = [], bool $full = true): string
    {
        $url = Shipment::getSearchURL($full);
        return $params === [] ? $url : $url . '?' . http_build_query($params);
    }
}
