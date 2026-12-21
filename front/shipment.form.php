<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Shipment page (SPEC.md §8.3, §8.6):
 *   GET  ?ship=1&items[Itemtype][]=id  ship form preloaded with assets
 *   GET  ?ship=1&from_selection=1      ship form preloaded from the massive action
 *   POST ship                          create the shipment
 *   POST cancel                        cancel an in-transit shipment
 *   GET  ?id=N                         shipment page
 *
 * CSRF is checked by GLPI 11 on every POST (CheckCsrfListener). Every right is rechecked in
 * ShipmentManager; nothing posted here is trusted.
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Transitmanager\Config;
use GlpiPlugin\Transitmanager\Menu;
use GlpiPlugin\Transitmanager\Shipment;
use GlpiPlugin\Transitmanager\ShipmentException;
use GlpiPlugin\Transitmanager\ShipmentManager;

if (!Plugin::isPluginActive('transitmanager')) {
    throw new AccessDeniedHttpException();
}

/**
 * @param string[] $reasons
 */
$add_errors = static function (array $reasons): void {
    foreach ($reasons as $reason) {
        Session::addMessageAfterRedirect(htmlescape($reason), false, ERROR);
    }
};

// ---------------------------------------------------------------- POST ship
if (isset($_POST['ship'])) {
    if (!Shipment::canShip()) {
        throw new AccessDeniedHttpException();
    }

    $items = ShipmentManager::normalizeItems($_POST['items'] ?? []);
    try {
        $shipment = ShipmentManager::ship(
            $items,
            (int) ($_POST['destination_entities_id'] ?? -1),
            [
                'carrier'         => (string) ($_POST['carrier'] ?? ''),
                'tracking_number' => (string) ($_POST['tracking_number'] ?? ''),
                'expected_date'   => (string) ($_POST['expected_date'] ?? ''),
                'comment'         => (string) ($_POST['comment'] ?? ''),
            ]
        );
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('Shipment %s created. The items are now in transit.', 'transitmanager'),
            $shipment->fields['name']
        )));
        Html::redirect(Shipment::getFormURLWithID($shipment->getID()));
    } catch (ShipmentException $e) {
        $add_errors($e->getReasons());
        Html::redirect(Shipment::getShipFormUrl($items));
    }
    return;
}

// -------------------------------------------------------------- POST cancel
if (isset($_POST['cancel'])) {
    $shipments_id = (int) ($_POST['id'] ?? 0);
    try {
        ShipmentManager::cancel($shipments_id, (string) ($_POST['close_reason'] ?? ''));
        Session::addMessageAfterRedirect(__s('Shipment cancelled. The items are no longer in transit.', 'transitmanager'));
    } catch (ShipmentException $e) {
        $add_errors($e->getReasons());
    }
    Html::redirect(Shipment::getFormURLWithID($shipments_id));
    return;
}

// ----------------------------------------------------------- GET ship form
if (isset($_GET['ship'])) {
    if (!Shipment::canShip()) {
        throw new AccessDeniedHttpException();
    }

    if (isset($_GET['from_selection'])) {
        $requested = $_SESSION[Shipment::SELECTION_SESSION_KEY] ?? [];
        unset($_SESSION[Shipment::SELECTION_SESSION_KEY]);
    } else {
        $requested = $_GET['items'] ?? [];
    }

    $form = ShipmentManager::prepareShipForm(ShipmentManager::normalizeItems($requested));

    Html::header(__('Ship to another entity', 'transitmanager'), '', 'plugins', Menu::class, 'outgoing');
    TemplateRenderer::getInstance()->display('@transitmanager/ship_form.html.twig', [
        'ready'        => Config::getInstance()->isReadyForShipping(),
        'items'        => $form['items'],
        'connected'    => $form['connected'],
        'errors'       => $form['errors'],
        'source'       => $form['source'] !== null ? Dropdown::getDropdownName('glpi_entities', $form['source']) : '',
        // -1 placeholder: the root entity is id 0, so 0 cannot mean "nothing chosen".
        'destinations' => $form['source'] !== null ? [-1 => '-----'] + ShipmentManager::getDestinationChoices($form['source']) : [],
        'form_url'     => Shipment::getFormURL(),
        'list_url'     => Shipment::getSearchURL(),
        'today'        => date('Y-m-d', strtotime($_SESSION['glpi_currenttime'])),
    ]);
    Html::footer();
    return;
}

// ------------------------------------------------------- GET shipment page
$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    Html::redirect(Shipment::getSearchURL());
    return;
}

$shipment = new Shipment();
if (!$shipment->getFromDB($id)) {
    throw new NotFoundHttpException();
}
if (!$shipment->canViewItem()) {
    throw new AccessDeniedHttpException();
}

Html::header(Shipment::getTypeName(1), '', 'plugins', Menu::class, 'outgoing');
$shipment->display(['id' => $id]);
Html::footer();
