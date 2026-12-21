<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Transitmanager\Install;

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
