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
 *   POST receive                       receive the ticked lines of a shipment
 *   POST line_action=refuse|cancel|mark_lost|acknowledge
 *                                      line actions on a shipment (SPEC §5.2)
 *   POST open_reship                   open the ship form with the selected missing lines
 *   GET  ?ship=1&reship[]=line_id      ship form preloaded with missing items to re-ship
 *   GET  ?id=N                         shipment page
 *
 * CSRF is checked by GLPI 11 on every POST (CheckCsrfListener). Every right is rechecked in
 * ShipmentManager; nothing posted here is trusted.
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Transitmanager\Config;
use GlpiPlugin\Transitmanager\LineActionManager;
use GlpiPlugin\Transitmanager\Menu;
use GlpiPlugin\Transitmanager\ReceiptManager;
use GlpiPlugin\Transitmanager\RightResolver;
use GlpiPlugin\Transitmanager\Shipment;
use GlpiPlugin\Transitmanager\ShipmentDocument;
use GlpiPlugin\Transitmanager\ShipmentException;
use GlpiPlugin\Transitmanager\ShipmentList;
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

    $items  = ShipmentManager::normalizeItems($_POST['items'] ?? []);
    $reship = array_values(array_filter(
        array_map('intval', is_array($_POST['reship'] ?? null) ? $_POST['reship'] : []),
        static fn(int $id) => $id > 0
    ));
    try {
        $shipments = ShipmentManager::ship(
            $items,
            (int) ($_POST['destination_entities_id'] ?? -1),
            [
                'carrier'         => (string) ($_POST['carrier'] ?? ''),
                'tracking_number' => (string) ($_POST['tracking_number'] ?? ''),
                'expected_date'   => (string) ($_POST['expected_date'] ?? ''),
                'comment'         => (string) ($_POST['comment'] ?? ''),
            ],
            $reship
        );
        // Uploaded files (GLPI upload field), after the shipments are committed.
        $warning = ShipmentDocument::attachUploads($shipments, $_POST);
        if ($warning !== null) {
            Session::addMessageAfterRedirect(htmlescape($warning), false, WARNING);
        }
        if (count($shipments) === 1) {
            $shipment = reset($shipments);
            Session::addMessageAfterRedirect(htmlescape(sprintf(
                __('Shipment %s created. The items are now in transit.', 'transitmanager'),
                $shipment->fields['name']
            )));
            Html::redirect(Shipment::getFormURLWithID($shipment->getID()));
        } else {
            // One shipment per source entity (SPEC §6.1).
            $names = array_map(
                static fn(Shipment $s) => sprintf(
                    '%s (%s)',
                    $s->fields['name'],
                    Dropdown::getDropdownName('glpi_entities', (int) $s->fields['entities_id'])
                ),
                $shipments
            );
            Session::addMessageAfterRedirect(htmlescape(sprintf(
                __('%1$d shipments created, one per source entity: %2$s. The items are now in transit.', 'transitmanager'),
                count($shipments),
                implode(', ', $names)
            )));
            Html::redirect(ShipmentList::getUrl([
                'direction' => ShipmentList::DIRECTION_OUTGOING,
                'status'    => ShipmentList::STATUS_OPEN,
            ]));
        }
    } catch (ShipmentException $e) {
        $add_errors($e->getReasons());
        Html::redirect(Shipment::getShipFormUrl($items, false, $reship));
    }
    return;
}

// --------------------------------------- POST refuse / cancel / lost / return
if (isset($_POST['line_action'])) {
    $shipments_id = (int) ($_POST['id'] ?? 0);
    $action       = (string) $_POST['line_action'];
    try {
        $count = LineActionManager::apply(
            $shipments_id,
            $action,
            $_POST['lines'] ?? [],
            (string) ($_POST['status_reason'] ?? '')
        );
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('%1$s: %2$d item(s).', 'transitmanager'),
            LineActionManager::getActionLabel($action),
            $count
        )));
    } catch (ShipmentException $e) {
        $add_errors($e->getReasons());
    }
    Html::redirect(Shipment::getFormURLWithID($shipments_id));
    return;
}

// -------------------------------------------------------- POST open_reship
// Changes nothing: checks the selection, then opens the ship form, where the re-ship happens.
if (isset($_POST['open_reship'])) {
    $shipments_id = (int) ($_POST['id'] ?? 0);
    if (!Shipment::canShip()) {
        throw new AccessDeniedHttpException();
    }
    $errors = [];
    $lines  = ShipmentManager::loadReshipLines($_POST['lines'] ?? [], $errors);
    if ($errors !== [] || $lines === []) {
        $add_errors($errors !== [] ? $errors : [__('Select at least one missing item.', 'transitmanager')]);
        Html::redirect(Shipment::getFormURLWithID($shipments_id));
        return;
    }
    Html::redirect(Shipment::getShipFormUrl([], false, array_column($lines, 'id')));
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

// ------------------------------------------------------------- POST receive
if (isset($_POST['receive'])) {
    $shipments_id = (int) ($_POST['id'] ?? 0);
    $shipment     = new Shipment();
    if (!$shipment->getFromDB($shipments_id)) {
        throw new NotFoundHttpException();
    }
    // No Receive for the destination (any profile): 403. Other refusals are messages.
    if (!RightResolver::currentUserCanReceive((int) $shipment->fields['destination_entities_id'])) {
        throw new AccessDeniedHttpException();
    }

    try {
        $result = ReceiptManager::receive(
            $shipments_id,
            $_POST['lines'] ?? [],
            [
                'locations_id'  => $_POST['locations_id'] ?? 0,
                'users_id'      => $_POST['users_id'] ?? 0,
                'groups_id'     => $_POST['groups_id'] ?? 0,
                'users_id_tech' => $_POST['users_id_tech'] ?? 0,
            ]
        );
        $message = sprintf(__('%d item(s) received.', 'transitmanager'), $result['received']);
        if ($result['missing'] > 0) {
            $message .= ' ' . sprintf(__('%d item(s) marked missing.', 'transitmanager'), $result['missing']);
        }
        Session::addMessageAfterRedirect(htmlescape($message));
        if ($result['failed'] !== []) {
            Session::addMessageAfterRedirect(htmlescape(__('Some items could not be received and are still in transit:', 'transitmanager')), false, WARNING);
            foreach ($result['failed'] as $failure) {
                Session::addMessageAfterRedirect(htmlescape($failure), false, WARNING);
            }
        }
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

    $reship_errors = [];
    $reship        = ShipmentManager::loadReshipLines($_GET['reship'] ?? [], $reship_errors);

    /** @var array $CFG_GLPI */
    global $CFG_GLPI;

    $form = ShipmentManager::prepareShipForm(ShipmentManager::normalizeItems($requested), $reship);
    $form['errors'] = array_merge($reship_errors, $form['errors']);

    Html::header(__('Ship to another entity', 'transitmanager'), '', 'plugins', Menu::ENTRY_SHIPMENTS);
    TemplateRenderer::getInstance()->display('@transitmanager/ship_form.html.twig', [
        'ready'        => Config::getInstance()->isReadyForShipping(),
        'items'        => $form['items'],
        'connected'    => $form['connected'],
        'errors'       => $form['errors'],
        'lookup_url'   => $CFG_GLPI['root_doc'] . '/plugins/transitmanager/ajax/lookup.php',
        // Placeholder -1 is added in the template: the root entity is id 0.
        'destinations' => ShipmentManager::getDestinationChoices($form['sources']),
        'default_destination' => $form['default_destination'],
        'reship'       => $form['reship'],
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

Html::header(Shipment::getTypeName(1), '', 'plugins', Menu::ENTRY_SHIPMENTS);
$shipment->display(['id' => $id]);
Html::footer();
