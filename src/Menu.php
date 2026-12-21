<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonGLPI;
use Session;

/**
 * Plugins > Transit menu entry (SPEC.md §8.10): Outgoing, Incoming, Configuration.
 */
class Menu extends CommonGLPI
{
    public static function getMenuName()
    {
        return __('Transit', 'transitmanager');
    }

    public static function getIcon()
    {
        return Shipment::getIcon();
    }

    public static function canView(): bool
    {
        return Shipment::canView() || Session::haveRight(Config::$rightname, READ);
    }

    public static function getIncomingUrl(bool $full = true): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return ($full ? $CFG_GLPI['root_doc'] : '') . '/plugins/transitmanager/front/incoming.php';
    }

    /**
     * Sidebar entries under Plugins (SPEC §8.10). GLPI's sidebar shows one item per entry of
     * the menu content, and a menu class normally contributes a single entry; with
     * `is_multi_entries` each key below becomes its own sidebar item (Html::generateMenuSession()).
     * Pages pass the same key to Html::header() as their `$item`, which drives the active state
     * and the breadcrumb.
     */
    public const ENTRY_OUTGOING = 'transitmanager_outgoing';
    public const ENTRY_INCOMING = 'transitmanager_incoming';
    public const ENTRY_CONFIG   = 'transitmanager_config';

    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }

        $entries = [];

        if (Shipment::canViewOutgoing()) {
            $entries[self::ENTRY_OUTGOING] = [
                'title' => __('Outgoing shipments', 'transitmanager'),
                'page'  => Shipment::getSearchURL(false),
                'icon'  => Shipment::getIcon(),
                'links' => ['search' => Shipment::getSearchURL(false)],
            ];
            if (Shipment::canShip()) {
                $entries[self::ENTRY_OUTGOING]['links']['add'] = Shipment::getFormURL(false) . '?ship=1';
            }
        }

        if (Shipment::canViewIncoming()) {
            $entries[self::ENTRY_INCOMING] = [
                'title' => __('Incoming shipments', 'transitmanager'),
                'page'  => self::getIncomingUrl(false),
                'icon'  => 'ti ti-package-import',
            ];
        }

        if (Session::haveRight(Config::$rightname, READ)) {
            $entries[self::ENTRY_CONFIG] = [
                'title' => __('Transit configuration', 'transitmanager'),
                'page'  => Config::getConfigFormUrl(false),
                'icon'  => Config::getIcon(),
            ];
        }

        if ($entries === []) {
            return false;
        }

        return $entries + ['is_multi_entries' => true];
    }
}
