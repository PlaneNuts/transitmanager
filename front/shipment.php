<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Outgoing shipments (SPEC.md §8.4): the search engine restricts results to shipments whose
 * source entity is among the active entities.
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Transitmanager\Menu;
use GlpiPlugin\Transitmanager\Shipment;

if (!Plugin::isPluginActive('transitmanager')) {
    throw new AccessDeniedHttpException();
}

// Sender-side rights only: Receive alone gives the Incoming list (front/incoming.php).
if (!Shipment::canViewOutgoing()) {
    throw new AccessDeniedHttpException();
}

Html::header(Shipment::getTypeName(Session::getPluralNumber()), '', 'plugins', Menu::class, 'outgoing');
Search::show(Shipment::class);
Html::footer();
