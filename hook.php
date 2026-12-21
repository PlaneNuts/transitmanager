<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Transitmanager\Install;
use GlpiPlugin\Transitmanager\Shipment;

/**
 * Massive actions added to asset lists (Hooks::AUTO_MASSIVE_ACTIONS).
 *
 * @param string $itemtype
 * @return array<string, string>
 */
function plugin_transitmanager_MassiveActions($itemtype): array
{
    return Shipment::getMassiveActionsForAssetType((string) $itemtype);
}

/**
 * Plugin install / upgrade process. Idempotent: see Install.
 */
function plugin_transitmanager_install(): bool
{
    return Install::install(new Migration(PLUGIN_TRANSITMANAGER_VERSION));
}

/**
 * Plugin uninstall process: removes tables, rights and the plugin's history rows.
 */
function plugin_transitmanager_uninstall(): bool
{
    return Install::uninstall(new Migration(PLUGIN_TRANSITMANAGER_VERSION));
}

/**
 * Restriction of GLPI's search engine on shipments (Hooks::AUTO_ADD_DEFAULT_WHERE).
 *
 * The plugin's own list (front/shipment.php) does not use the search engine, but core search
 * endpoints (ajax/search.php, the APIs) are reachable for any itemtype whose canView() is
 * true, and Shipment::canView() is also true for receive-only users (so they can open the
 * shipments addressed to them). The search engine filters on the SOURCE entity only, so without
 * a sender-side right nothing may be listed there.
 *
 * @param string $itemtype
 * @return array<mixed> query-builder criteria
 */
function plugin_transitmanager_addDefaultWhere($itemtype): array
{
    if ($itemtype === Shipment::class && !Shipment::canViewOutgoing()) {
        return [Shipment::getTable() . '.id' => 0];
    }
    return [];
}
