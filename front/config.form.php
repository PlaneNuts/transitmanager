<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Configuration page (SPEC.md §8.8).
 *
 * GLPI 11: served through the Symfony router; inc/includes.php is no longer included,
 * the firewall already requires an authenticated session, and CSRF is checked on POST
 * by Glpi\Kernel\Listener\ControllerListener\CheckCsrfListener.
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Transitmanager\Config;
use GlpiPlugin\Transitmanager\Menu;

if (!Plugin::isPluginActive('transitmanager')) {
    throw new AccessDeniedHttpException();
}

Session::checkRight(Config::$rightname, READ);

$config = Config::getInstance();

if (isset($_POST['update'])) {
    Session::checkRight(Config::$rightname, UPDATE);

    $input = [
        'id'                        => Config::CONFIG_ID,
        'itemtypes'                 => $_POST['itemtypes'] ?? [],
        'transfers_id'              => $_POST['transfers_id'] ?? 0,
        'states_id_in_transit'      => $_POST['states_id_in_transit'] ?? 0,
        'states_id_received'        => $_POST['states_id_received'] ?? 0,
        'states_id_lost'            => $_POST['states_id_lost'] ?? 0,
        'overdue_days'              => $_POST['overdue_days'] ?? 0,
        'allow_inventory_updates'   => $_POST['allow_inventory_updates'] ?? 0,
        'require_item_update_right' => $_POST['require_item_update_right'] ?? 0,
    ];

    // update() returns true even when validation rejected the input (SPEC.md F7).
    if ($config->update($input) && !$config->hasValidationFailed()) {
        Session::addMessageAfterRedirect(__s('Configuration saved.', 'transitmanager'));
    }
    Html::redirect(Config::getConfigFormUrl());
    return;
}

Html::header(Config::getTypeName(), '', 'plugins', Menu::class, 'config');
$config->showConfigForm();
Html::footer();
