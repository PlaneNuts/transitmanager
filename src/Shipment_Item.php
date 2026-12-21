<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBChild;
use CommonDBTM;
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;

/**
 * One asset of a shipment (SPEC.md §3.2), and the "Transit" tab on assets (SPEC §8.1).
 */
class Shipment_Item extends CommonDBChild
{
    public static $itemtype = Shipment::class;
    public static $items_id = 'plugin_transitmanager_shipments_id';

    // Explicit messages are written by ShipmentManager instead.
    public static $logs_for_parent = false;

    public const STATUS_IN_TRANSIT = 'in_transit';
    public const STATUS_RECEIVED   = 'received';
    public const STATUS_MISSING    = 'missing';
    public const STATUS_REFUSED    = 'refused';
    public const STATUS_CANCELLED  = 'cancelled';
    public const STATUS_FAILED     = 'failed';
    public const STATUS_LOST       = 'lost';
    public const STATUS_RESHIPPED  = 'reshipped';
    public const STATUS_RETURNED   = 'returned';

    /** Line statuses that hold a lock on the asset. */
    public const OPEN_STATUSES = [self::STATUS_IN_TRANSIT, self::STATUS_MISSING, self::STATUS_REFUSED, self::STATUS_FAILED];

    public static function getTypeName($nb = 0)
    {
        return _n('Shipped item', 'Shipped items', $nb, 'transitmanager');
    }

    public static function getIcon()
    {
        return Shipment::getIcon();
    }

    /**
     * @return array<string, string>
     */
    public static function getStatuses(): array
    {
        return [
            self::STATUS_IN_TRANSIT => __('In transit', 'transitmanager'),
            self::STATUS_RECEIVED   => __('Received', 'transitmanager'),
            self::STATUS_MISSING    => __('Missing', 'transitmanager'),
            self::STATUS_REFUSED    => __('Refused', 'transitmanager'),
            self::STATUS_CANCELLED  => __('Cancelled', 'transitmanager'),
            self::STATUS_FAILED     => __('Transfer failed', 'transitmanager'),
            self::STATUS_LOST       => __('Lost', 'transitmanager'),
            self::STATUS_RESHIPPED  => __('Re-shipped', 'transitmanager'),
            self::STATUS_RETURNED   => __('Returned', 'transitmanager'),
        ];
    }

    public static function getStatusLabel(string $status): string
    {
        return self::getStatuses()[$status] ?? $status;
    }

    /**
     * Snapshot fields shown to people who cannot see the live asset (SPEC §4.4).
     *
     * @return array<string, string>
     */
    public function getSnapshot(): array
    {
        $snapshot = json_decode((string) ($this->fields['snapshot'] ?? ''), true);
        return is_array($snapshot) ? $snapshot : [];
    }

    /**
     * All lines of a shipment, ordered by id.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getLinesForShipment(int $shipments_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $lines = [];
        foreach (
            $DB->request([
                'FROM'  => self::getTable(),
                'WHERE' => [self::$items_id => $shipments_id],
                'ORDER' => 'id',
            ]) as $row
        ) {
            $decoded         = json_decode((string) $row['snapshot'], true);
            $row['snapshot'] = is_array($decoded) ? $decoded : [];
            $lines[]         = $row;
        }
        return $lines;
    }

    /* ------------------------------------------------------------------ */
    /* "Transit" tab on assets                                             */
    /* ------------------------------------------------------------------ */

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (
            !$withtemplate
            && $item instanceof CommonDBTM
            && !$item->isNewItem()
            && Shipment::canView()
            && in_array($item::class, Config::getInstance()->getItemtypes(), true)
        ) {
            $count = 0;
            if ($_SESSION['glpishow_count_on_tabs']) {
                $count = countElementsInTable(self::getTable(), [
                    'itemtype' => $item::class,
                    'items_id' => $item->getID(),
                ]);
            }
            return self::createTabEntry(__('Transit', 'transitmanager'), $count, $item::class, self::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!$item instanceof CommonDBTM) {
            return false;
        }

        /** @var \DBmysql $DB */
        global $DB;

        $rows = [];
        foreach (
            $DB->request([
                'SELECT'    => [
                    self::getTable() . '.id AS line_id',
                    self::getTable() . '.line_status',
                    self::getTable() . '.date_received',
                    Shipment::getTable() . '.id AS shipments_id',
                    Shipment::getTable() . '.name',
                    Shipment::getTable() . '.status',
                    Shipment::getTable() . '.entities_id',
                    Shipment::getTable() . '.destination_entities_id',
                    Shipment::getTable() . '.users_id_sender',
                    Shipment::getTable() . '.date_shipped',
                ],
                'FROM'      => self::getTable(),
                'INNER JOIN' => [
                    Shipment::getTable() => [
                        'ON' => [
                            self::getTable()     => self::$items_id,
                            Shipment::getTable() => 'id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    self::getTable() . '.itemtype' => $item::class,
                    self::getTable() . '.items_id' => $item->getID(),
                ],
                'ORDER'     => self::getTable() . '.id DESC',
            ]) as $row
        ) {
            $shipment = new Shipment();
            $rows[] = [
                'shipments_id'  => (int) $row['shipments_id'],
                'reference'     => $row['name'],
                'can_open'      => $shipment->getFromDB((int) $row['shipments_id']) && $shipment->canViewItem(),
                'status'        => Shipment::getStatusLabel((string) $row['status']),
                'line_status'   => self::getStatusLabel((string) $row['line_status']),
                'source'        => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'destination'   => \Dropdown::getDropdownName('glpi_entities', (int) $row['destination_entities_id']),
                'sender'        => getUserName((int) $row['users_id_sender']),
                'date_shipped'  => $row['date_shipped'],
            ];
        }

        $lock = TransitLock::get($item::class, (int) $item->getID());

        TemplateRenderer::getInstance()->display('@transitmanager/item_tab.html.twig', [
            'item'       => $item,
            'rows'       => $rows,
            'is_locked'  => $lock !== null,
            'ship_check' => ShipmentManager::checkItemShippable($item),
            'ship_url'   => Shipment::getShipFormUrl([$item::class => [(int) $item->getID()]]),
            'form_url'   => Shipment::getFormURL(),
        ]);

        return true;
    }
}
