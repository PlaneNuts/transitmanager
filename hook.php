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
