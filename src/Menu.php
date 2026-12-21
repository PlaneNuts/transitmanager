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
 * Plugins > Transit menu entry (SPEC.md §8.10). Incoming is added in P2.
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

    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }

        $options = [];

        if (Shipment::canView()) {
            $outgoing = [
                'title' => __('Outgoing shipments', 'transitmanager'),
                'page'  => Shipment::getSearchURL(false),
                'icon'  => Shipment::getIcon(),
                'links' => [
                    'search' => Shipment::getSearchURL(false),
                ],
            ];
            if (Shipment::canShip()) {
                $outgoing['links']['add'] = Shipment::getFormURL(false) . '?ship=1';
            }
            $options['outgoing'] = $outgoing;
        }

        if (Session::haveRight(Config::$rightname, READ)) {
            $options['config'] = [
                'title' => __('Configuration'),
                'page'  => Config::getConfigFormUrl(false),
                'icon'  => Config::getIcon(),
            ];
        }

        $first = reset($options);

        return [
            'title'   => self::getMenuName(),
            'page'    => $first['page'],
            'icon'    => self::getIcon(),
            'options' => $options,
        ];
    }
}
