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
 * Plugins > Transit menu entry (SPEC.md §8.10).
 *
 * P0 stub: only the configuration page exists. Outgoing / Incoming lists are added in P1/P2.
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
        return Session::haveRight(Config::$rightname, READ);
    }

    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }

        $config_url = Config::getConfigFormUrl(false);

        return [
            'title'   => self::getMenuName(),
            'page'    => $config_url,
            'icon'    => self::getIcon(),
            'options' => [
                'config' => [
                    'title' => __('Configuration'),
                    'page'  => $config_url,
                    'icon'  => Config::getIcon(),
                ],
            ],
        ];
    }
}
