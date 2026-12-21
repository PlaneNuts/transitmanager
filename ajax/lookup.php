<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Scan lookup for the ship form (SPEC.md §8.3). POST only, from the plugin's own JS; GLPI 11
 * checks the CSRF token of XHR requests from the X-Glpi-Csrf-Token header (CheckCsrfListener).
 * Read-only: nothing is locked or shipped here, and the Ship POST checks everything again.
 *
 *   action=scan          code=…, seen[]=Itemtype:id, sources[]=entity id
 *   action=pick          itemtype=…, items_id=…, seen[], sources[]   (after a choice between matches)
 *   action=destinations  sources[]                                     (after removing a row)
 *
 * Answers JSON:
 *   {status: "added", rows: [...], destinations: {id: name}}
 *   {status: "choose", matches: [...]}
 *   {status: "error", message: "..."}
 *   {status: "destinations", destinations: {...}}
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use GlpiPlugin\Transitmanager\Config;
use GlpiPlugin\Transitmanager\ItemLookup;
use GlpiPlugin\Transitmanager\Shipment;
use GlpiPlugin\Transitmanager\ShipScope;
use GlpiPlugin\Transitmanager\ShipmentManager;

if (!Plugin::isPluginActive('transitmanager') || !Shipment::canShip() || !Config::getInstance()->isReadyForShipping()) {
    throw new AccessDeniedHttpException();
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    throw new BadRequestHttpException();
}

/** @param array<string, mixed> $payload */
$respond = static function (array $payload): void {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
};

// Rows already in the form, and their source entities (only used to skip duplicates and to
// build the destination list; the Ship POST rechecks everything).
$seen = [];
foreach (is_array($_POST['seen'] ?? null) ? $_POST['seen'] : [] as $key) {
    if (is_string($key) && preg_match('/^[A-Za-z0-9_\\\\]+:\d+$/', $key)) {
        $seen[$key] = true;
    }
}
$sources = array_values(array_unique(array_filter(
    array_map('intval', is_array($_POST['sources'] ?? null) ? $_POST['sources'] : []),
    static fn(int $id) => $id >= 0
)));

$destinations = static function (array $sources): array {
    // JSON objects keep the order; lists of pairs avoid numeric-key reordering in JS.
    $list = [];
    foreach (ShipmentManager::getDestinationChoices($sources) as $id => $name) {
        $list[] = ['id' => $id, 'name' => $name];
    }
    return $list;
};

/**
 * Rows to add for one shippable item: the item and its connected peripherals.
 */
$add = static function (CommonDBTM $item) use ($seen, $sources, $respond, $destinations): void {
    $key = $item::class . ':' . $item->getID();
    if (isset($seen[$key])) {
        $respond(['status' => 'error', 'message' => sprintf(__('%s is already in the list.', 'transitmanager'), $item->getNameID())]);
        return;
    }
    $reason = ShipmentManager::checkItemShippable($item);
    if ($reason !== null) {
        $respond(['status' => 'error', 'message' => sprintf('%s: %s', $item->getNameID(), $reason)]);
        return;
    }

    $row = ShipmentManager::describeItem($item) + [
        'reshipped_from' => '',
        'reship_line'    => 0,
        'host'           => '',
        'host_key'       => '',
        'forced'         => false,
    ];
    $connected = ShipmentManager::getConnectedForForm($item::class, (int) $item->getID(), $item->getEntityID(), $row['name'], $seen + [$key => true]);
    if ($connected['error'] !== null) {
        $respond(['status' => 'error', 'message' => $connected['error']]);
        return;
    }

    $rows = array_merge([$row], $connected['rows']);
    $respond([
        'status'       => 'added',
        'rows'         => $rows,
        'destinations' => $destinations(array_merge($sources, array_column($rows, 'entities_id'))),
    ]);
};

switch ((string) ($_POST['action'] ?? '')) {
    case 'scan':
        $code = trim((string) ($_POST['code'] ?? ''));
        if ($code === '') {
            $respond(['status' => 'error', 'message' => __('Scan or type an identifier.', 'transitmanager')]);
            break;
        }
        $matches = ItemLookup::find($code);
        if ($matches === []) {
            $respond(['status' => 'error', 'message' => sprintf(__('No item found in your entities for "%s".', 'transitmanager'), $code)]);
        } elseif (count($matches) === 1) {
            $add($matches[0]);
        } else {
            $choices = [];
            foreach ($matches as $match) {
                $choices[] = ShipmentManager::describeItem($match) + [
                    'reason' => ShipmentManager::checkItemShippable($match)
                        ?? (isset($seen[$match::class . ':' . $match->getID()]) ? __('Already in the list.', 'transitmanager') : null),
                ];
            }
            $respond(['status' => 'choose', 'code' => $code, 'matches' => $choices]);
        }
        break;

    case 'pick':
        $itemtype = (string) ($_POST['itemtype'] ?? '');
        $items_id = (int) ($_POST['items_id'] ?? 0);
        $item     = in_array($itemtype, Config::getInstance()->getItemtypes(), true) ? getItemForItemtype($itemtype) : null;
        // Outside the ship scope looks exactly like "not found": no name is disclosed.
        if (!$item || $items_id <= 0 || !$item->getFromDB($items_id) || !ShipScope::covers($item->getEntityID())) {
            $respond(['status' => 'error', 'message' => __('Item not found.', 'transitmanager')]);
            break;
        }
        $add($item);
        break;

    case 'destinations':
        $respond(['status' => 'destinations', 'destinations' => $destinations($sources)]);
        break;

    default:
        throw new BadRequestHttpException();
}
