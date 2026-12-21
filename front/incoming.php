<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Former Incoming shipments page (0.3.0): kept so bookmarks keep working. The single
 * Shipments list (front/shipment.php) replaces it.
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Transitmanager\ShipmentList;

if (!Plugin::isPluginActive('transitmanager')) {
    throw new AccessDeniedHttpException();
}

Html::redirect(ShipmentList::getUrl([
    'direction' => ShipmentList::DIRECTION_INCOMING,
    'status'    => ($_GET['filter'] ?? 'open') === 'all' ? ShipmentList::STATUS_ALL : ShipmentList::STATUS_OPEN,
]));
