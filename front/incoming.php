<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Incoming shipments (SPEC.md §8.5). A custom query, not the search engine: the destination
 * entity may be outside the session's active entities (SPEC F12), since Receive is read from
 * every profile the user holds (SPEC §4.3).
 *
 *   GET ?filter=open|all&start=N
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Transitmanager\Menu;
use GlpiPlugin\Transitmanager\ReceiptManager;
use GlpiPlugin\Transitmanager\Shipment;
use GlpiPlugin\Transitmanager\Shipment_Item;

if (!Plugin::isPluginActive('transitmanager')) {
    throw new AccessDeniedHttpException();
}

$entities = ReceiptManager::getIncomingEntities();
if ($entities === []) {
    throw new AccessDeniedHttpException();
}

/** @var \DBmysql $DB */
global $DB;

$filter = ($_GET['filter'] ?? 'open') === 'all' ? 'all' : 'open';
$start  = max(0, (int) ($_GET['start'] ?? 0));
$limit  = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));

$where = ['destination_entities_id' => $entities];
if ($filter === 'open') {
    $where['status'] = [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_RECEIVING, Shipment::STATUS_PARTIALLY_RECEIVED];
}

$total = countElementsInTable(Shipment::getTable(), $where);
if ($start >= $total) {
    $start = 0;
}

$shipments = iterator_to_array($DB->request([
    'FROM'  => Shipment::getTable(),
    'WHERE' => $where,
    'ORDER' => ['date_shipped DESC', 'id DESC'],
    'START' => $start,
    'LIMIT' => $limit,
]), false);

// Item counts for the page: total, and lines that can still arrive.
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
    }
}

$rows = [];
foreach ($shipments as $shipment) {
    $id     = (int) $shipment['id'];
    $rows[] = [
        'url'           => Shipment::getFormURLWithID($id),
        'reference'     => (string) $shipment['name'],
        'status'        => (string) $shipment['status'],
        'status_label'  => Shipment::getStatusLabel((string) $shipment['status']),
        'is_overdue'    => (int) $shipment['is_overdue'] === 1,
        'source'        => Dropdown::getDropdownName('glpi_entities', (int) $shipment['entities_id']),
        'destination'   => Dropdown::getDropdownName('glpi_entities', (int) $shipment['destination_entities_id']),
        'sender'        => getUserName((int) $shipment['users_id_sender']),
        'carrier'       => (string) $shipment['carrier'],
        'tracking'      => (string) $shipment['tracking_number'],
        'date_shipped'  => $shipment['date_shipped'],
        'expected_date' => $shipment['expected_date'],
        'total'         => $counts[$id]['total'] ?? 0,
        'awaiting'      => $counts[$id]['awaiting'] ?? 0,
    ];
}

$page_url = static fn(int $page_start) => Menu::getIncomingUrl() . '?' . http_build_query(['filter' => $filter, 'start' => $page_start]);

Html::header(__('Incoming shipments', 'transitmanager'), '', 'plugins', Menu::class, 'incoming');
TemplateRenderer::getInstance()->display('@transitmanager/incoming.html.twig', [
    'rows'       => $rows,
    'filter'     => $filter,
    'open_url'   => Menu::getIncomingUrl() . '?filter=open',
    'all_url'    => Menu::getIncomingUrl() . '?filter=all',
    'total'      => $total,
    'first'      => $total > 0 ? $start + 1 : 0,
    'last'       => min($start + $limit, $total),
    'prev_url'   => $start > 0 ? $page_url(max(0, $start - $limit)) : '',
    'next_url'   => $start + $limit < $total ? $page_url($start + $limit) : '',
]);
Html::footer();
