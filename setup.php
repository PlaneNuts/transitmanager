<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Ship assets between entities: items stay "in transit" until a user with
 * the Receive right in the destination entity confirms receipt, then GLPI's
 * own Transfer moves them. See SPEC.md.
 *
 * -------------------------------------------------------------------------
 */

use Glpi\Asset\Asset_PeripheralAsset;
use Glpi\Plugin\Hooks;
use GlpiPlugin\Transitmanager\Config;
use GlpiPlugin\Transitmanager\LockHooks;
use GlpiPlugin\Transitmanager\Menu;
use GlpiPlugin\Transitmanager\Profile as TransitProfile;
use GlpiPlugin\Transitmanager\Shipment;
use GlpiPlugin\Transitmanager\Shipment_Item;

define('PLUGIN_TRANSITMANAGER_VERSION', '1.0.0');

// Minimal GLPI version, inclusive
define('PLUGIN_TRANSITMANAGER_MIN_GLPI_VERSION', '11.0.0');
// Maximum GLPI version, exclusive (see SPEC.md §11: internal Transfer behaviour must be re-checked on upgrade)
define('PLUGIN_TRANSITMANAGER_MAX_GLPI_VERSION', '11.0.99');

/**
 * Init hooks of the plugin.
 */
function plugin_init_transitmanager(): void
{
    /** @var array $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    // GLPI 11 enforces CSRF on every non-GET request through CheckCsrfListener and sets
    // the csrf_compliant hook itself (HookManager), so nothing to declare here.

    Plugin::registerClass(TransitProfile::class, ['addtabon' => Profile::class]);

    // Rights are checked where it matters (Menu::getMenuContent(), front/*.php).
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['transitmanager'] = 'front/config.form.php';
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['transitmanager']  = ['plugins' => Menu::class];

    if (!Plugin::isPluginActive('transitmanager')) {
        // Not installed / not active: the tables may not exist, don't touch the database.
        return;
    }

    // Lock hooks and the Transit tab, once per configured itemtype: Plugin::doHook() matches
    // itemtypes exactly, so custom asset classes need their own entries (SPEC.md F10, §11.1).
    $itemtypes = Config::getItemtypesForInit();

    Plugin::registerClass(Shipment_Item::class, ['addtabon' => $itemtypes]);

    // Notifications: the itemtype is the class name; GLPI finds NotificationTargetShipment from it.
    Plugin::registerClass(Shipment::class, ['notificationtemplates_types' => true]);

    foreach ($itemtypes as $itemtype) {
        $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['transitmanager'][$itemtype] = [LockHooks::class, 'preItemUpdate'];
        $PLUGIN_HOOKS[Hooks::PRE_ITEM_DELETE]['transitmanager'][$itemtype] = [LockHooks::class, 'preItemDelete'];
        $PLUGIN_HOOKS[Hooks::PRE_ITEM_PURGE]['transitmanager'][$itemtype]  = [LockHooks::class, 'preItemDelete'];
    }

    // Direct connections (monitor, phone, printer, peripheral to a computer): Transfer moves
    // connected items with their host, so they can't change while either end is in transit.
    foreach ([Hooks::PRE_ITEM_ADD, Hooks::PRE_ITEM_UPDATE, Hooks::PRE_ITEM_DELETE, Hooks::PRE_ITEM_PURGE] as $hook) {
        $PLUGIN_HOOKS[$hook]['transitmanager'][Asset_PeripheralAsset::class] = [LockHooks::class, 'preConnectionChange'];
    }

    // CSP-safe confirmation dialogs (public/js/transitmanager.js).
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['transitmanager'] = ['js/transitmanager.js'];

    // "Ship to another entity" on asset lists: see plugin_transitmanager_MassiveActions() in hook.php.
    $PLUGIN_HOOKS[Hooks::USE_MASSIVE_ACTION]['transitmanager'] = true;
}

/**
 * Get the name and the version of the plugin.
 */
function plugin_version_transitmanager(): array
{
    return [
        'name'         => __('Transit manager', 'transitmanager'),
        'version'      => PLUGIN_TRANSITMANAGER_VERSION,
        'author'       => 'Terrell Eaton',
        'license'      => 'GPLv3',
        'homepage'     => 'https://github.com/PlaneNuts/transitmanager',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_TRANSITMANAGER_MIN_GLPI_VERSION,
                'max' => PLUGIN_TRANSITMANAGER_MAX_GLPI_VERSION,
            ],
            'php' => [
                'min' => '8.2',
            ],
        ],
        // No inline scripts or event handlers in the plugin's pages (confirmations use
        // public/js/transitmanager.js). Ignored by GLPI 11.0.14, which has no CSP yet.
        'csp_compliant' => true,
    ];
}

/**
 * Check pre-requisites before install.
 */
function plugin_transitmanager_check_prerequisites(): bool
{
    return true;
}

/**
 * Check configuration process.
 *
 * The plugin is usable once installed; shipping itself is refused until a
 * transfer profile is chosen (see Config::isReadyForShipping()).
 *
 * @param bool $verbose Whether to display message on failure
 */
function plugin_transitmanager_check_config($verbose = false): bool
{
    return true;
}
