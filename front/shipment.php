<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Shipments: incoming and outgoing in one filterable table (SPEC.md §8.4–8.5, ShipmentList).
 *
 *   GET ?direction=all|incoming|outgoing&status=open|all|<status>&entity=N&q=text&overdue=1
 *       &sort=name|status|date_shipped|expected_date&order=ASC|DESC&start=N
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Transitmanager\Menu;
use GlpiPlugin\Transitmanager\Shipment;
use GlpiPlugin\Transitmanager\ShipmentList;

if (!Plugin::isPluginActive('transitmanager')) {
    throw new AccessDeniedHttpException();
}

$list = new ShipmentList();
if (!$list->canView()) {
    throw new AccessDeniedHttpException();
}

$filters = $list->readFilters($_GET);
$page    = $list->getPage($filters);

// Filters without paging and sorting, to build links that keep them.
$base = [
    'direction' => $filters['direction'],
    'status'    => $filters['status'],
    'entity'    => $filters['entity'],
    'q'         => $filters['q'],
] + ($filters['overdue'] ? ['overdue' => 1] : []);
$sorted = $base + ['sort' => $filters['sort'], 'order' => $filters['order']];

$sort_urls = [];
foreach (array_keys(ShipmentList::SORTS) as $column) {
    $order = $filters['sort'] === $column && $filters['order'] === 'DESC' ? 'ASC' : 'DESC';
    $sort_urls[$column] = ShipmentList::getUrl($base + ['sort' => $column, 'order' => $order]);
}

$start = $page['start'];
$limit = $page['limit'];
$total = $page['total'];

Html::header(Shipment::getTypeName(Session::getPluralNumber()), '', 'plugins', Menu::ENTRY_SHIPMENTS);
TemplateRenderer::getInstance()->display('@transitmanager/shipments.html.twig', [
    'title'         => Shipment::getTypeName(Session::getPluralNumber()),
    'rows'          => $page['rows'],
    'filters'       => $filters,
    'directions'    => $list->getDirectionChoices(),
    'statuses'      => ShipmentList::getStatusChoices(),
    'entities'      => $list->getEntityChoices($filters['direction']),
    'action_url'    => ShipmentList::getUrl(),
    'sort_urls'     => $sort_urls,
    'ship_url'      => Shipment::canShip() ? Shipment::getShipFormUrl() : '',
    'total'         => $total,
    'first'         => $total > 0 ? $start + 1 : 0,
    'last'          => min($start + $limit, $total),
    'prev_url'      => $start > 0 ? ShipmentList::getUrl($sorted + ['start' => max(0, $start - $limit)]) : '',
    'next_url'      => $start + $limit < $total ? ShipmentList::getUrl($sorted + ['start' => $start + $limit]) : '',
]);
Html::footer();
