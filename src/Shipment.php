<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;

/**
 * A shipment of one or more assets from a source entity (entities_id)
 * to a destination entity (destination_entities_id). See SPEC.md §3.1.
 *
 * P0 only defines the rights; behaviour arrives in P1/P2.
 */
class Shipment extends CommonDBTM
{
    public static $rightname = 'plugin_transitmanager_shipment';

    public $dohistory = true;

    /** Create shipments from the active entities, cancel shipments of those entities (SPEC §4.1). */
    public const SHIP       = 256;
    /** Receive / refuse shipments addressed to entities covered by one of the user's profiles. */
    public const RECEIVE    = 512;
    /** Supervisor: cancel, force-close or resolve any shipment touching the active entities. */
    public const CANCEL_ANY = 1024;
    /** Audit: read every shipment whose source or destination is among the active entities. */
    public const VIEW_ALL   = 2048;

    public static function getTypeName($nb = 0)
    {
        return _n('Shipment', 'Shipments', $nb, 'transitmanager');
    }

    public static function getIcon()
    {
        return 'ti ti-truck-delivery';
    }

    /**
     * Only the rights this plugin actually uses; the standard CREATE/UPDATE/DELETE/PURGE
     * bits are deliberately absent so they can't be granted by mistake.
     *
     * @return array<int, string|array{short: string, long: string}>
     */
    public function getRights($interface = 'central')
    {
        return self::getRightsList();
    }

    /**
     * @return array<int, array{short: string, long: string}>
     */
    public static function getRightsList(): array
    {
        return [
            READ             => [
                'short' => __('Read'),
                'long'  => __('See shipments of my entities', 'transitmanager'),
            ],
            self::SHIP       => [
                'short' => __('Ship', 'transitmanager'),
                'long'  => __('Ship assets from my entities to another entity', 'transitmanager'),
            ],
            self::RECEIVE    => [
                'short' => __('Receive', 'transitmanager'),
                'long'  => __('Receive or refuse shipments addressed to entities this profile covers', 'transitmanager'),
            ],
            self::CANCEL_ANY => [
                'short' => __('Cancel any', 'transitmanager'),
                'long'  => __('Cancel or resolve any shipment touching my entities', 'transitmanager'),
            ],
            self::VIEW_ALL   => [
                'short' => __('View all', 'transitmanager'),
                'long'  => __('See every shipment whose source or destination is in my entities', 'transitmanager'),
            ],
        ];
    }
}
