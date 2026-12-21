<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;
use Html;
use Log;
use MassiveAction;
use Session;

/**
 * A shipment of one or more assets from a source entity (entities_id) to a destination
 * entity (destination_entities_id). See SPEC.md §3.1, §5.1.
 *
 * All writes go through ShipmentManager: the standard CRUD rights are always false so that
 * GLPI's generic forms, massive actions and APIs can't create or edit shipments.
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

    public const STATUS_IN_TRANSIT         = 'in_transit';
    public const STATUS_RECEIVING          = 'receiving';
    public const STATUS_RECEIVED           = 'received';
    public const STATUS_PARTIALLY_RECEIVED = 'partially_received';
    public const STATUS_REFUSED            = 'refused';
    public const STATUS_CANCELLED          = 'cancelled';
    public const STATUS_CLOSED             = 'closed';

    /** Session key filled by the "Ship to another entity" massive action. */
    public const SELECTION_SESSION_KEY = 'plugin_transitmanager_ship_selection';

    public static function getTypeName($nb = 0)
    {
        return _n('Shipment', 'Shipments', $nb, 'transitmanager');
    }

    public static function getIcon()
    {
        return 'ti ti-truck-delivery';
    }

    /* ------------------------------------------------------------------ */
    /* Rights                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Only the rights this plugin actually uses; the standard CREATE/UPDATE/DELETE/PURGE
     * bits are deliberately absent so they can't be granted by mistake.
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

    public static function canView(): bool
    {
        return Session::haveRightsOr(self::$rightname, [READ, self::SHIP, self::RECEIVE, self::CANCEL_ANY, self::VIEW_ALL]);
    }

    public static function canShip(): bool
    {
        return Session::haveRight(self::$rightname, self::SHIP);
    }

    // Writes only through ShipmentManager (see class comment).
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * SPEC §4.4. P1 covers the sender side and the audit/supervisor rights; the database-based
     * receive side is added in P2.
     */
    public function canViewItem(): bool
    {
        if ($this->isNewItem()) {
            return false;
        }

        $source      = (int) $this->fields['entities_id'];
        $destination = (int) $this->fields['destination_entities_id'];

        if (
            Session::haveRightsOr(self::$rightname, [READ, self::SHIP])
            && Session::haveAccessToEntity($source)
        ) {
            return true;
        }

        if (
            Session::haveRightsOr(self::$rightname, [self::VIEW_ALL, self::CANCEL_ANY])
            && (Session::haveAccessToEntity($source) || Session::haveAccessToEntity($destination))
        ) {
            return true;
        }

        return false;
    }

    public function canUpdateItem(): bool
    {
        return false;
    }

    /**
     * SPEC §4.5: the original sender, any Ship holder of the source entity, or Cancel any.
     */
    public function canCancel(): bool
    {
        if ($this->isNewItem() || $this->fields['status'] !== self::STATUS_IN_TRANSIT) {
            return false;
        }

        $source      = (int) $this->fields['entities_id'];
        $destination = (int) $this->fields['destination_entities_id'];

        if ((int) $this->fields['users_id_sender'] === (int) Session::getLoginUserID()) {
            return true;
        }
        if (self::canShip() && Session::haveAccessToEntity($source)) {
            return true;
        }
        return Session::haveRight(self::$rightname, self::CANCEL_ANY)
            && (Session::haveAccessToEntity($source) || Session::haveAccessToEntity($destination));
    }

    /* ------------------------------------------------------------------ */
    /* Statuses                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, string>
     */
    public static function getStatuses(): array
    {
        return [
            self::STATUS_IN_TRANSIT         => __('In transit', 'transitmanager'),
            self::STATUS_RECEIVING          => __('Being received', 'transitmanager'),
            self::STATUS_RECEIVED           => __('Received', 'transitmanager'),
            self::STATUS_PARTIALLY_RECEIVED => __('Partially received', 'transitmanager'),
            self::STATUS_REFUSED            => __('Refused', 'transitmanager'),
            self::STATUS_CANCELLED          => __('Cancelled', 'transitmanager'),
            self::STATUS_CLOSED             => __('Closed', 'transitmanager'),
        ];
    }

    public static function getStatusLabel(string $status): string
    {
        return self::getStatuses()[$status] ?? $status;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            return htmlescape(self::getStatusLabel((string) $values[$field]));
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            $options['display'] = false;
            $options['value']   = $values[$field];
            return Dropdown::showFromArray($name, self::getStatuses(), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /* ------------------------------------------------------------------ */
    /* Lifecycle                                                           */
    /* ------------------------------------------------------------------ */

    public function post_addItem()
    {
        /** @var \DBmysql $DB */
        global $DB;

        // Reference TM-000123, set directly so it doesn't add a second history entry.
        $name = sprintf('TM-%06d', $this->getID());
        $DB->update(self::getTable(), ['name' => $name], ['id' => $this->getID()]);
        $this->fields['name'] = $name;

        parent::post_addItem();
    }

    /* ------------------------------------------------------------------ */
    /* Search (Outgoing list, SPEC §8.4)                                   */
    /* ------------------------------------------------------------------ */

    public function rawSearchOptions()
    {
        $tab = [];

        $tab[] = [
            'id'   => 'common',
            'name' => self::getTypeName(1),
        ];

        $tab[] = [
            'id'            => '1',
            'table'         => self::getTable(),
            'field'         => 'name',
            'name'          => __('Reference', 'transitmanager'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '2',
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '3',
            'table'         => self::getTable(),
            'field'         => 'status',
            'name'          => __('Status'),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '4',
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'linkfield'     => 'destination_entities_id',
            'name'          => __('Destination entity', 'transitmanager'),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '5',
            'table'         => 'glpi_users',
            'field'         => 'name',
            'linkfield'     => 'users_id_sender',
            'name'          => __('Sender', 'transitmanager'),
            'datatype'      => 'dropdown',
            'right'         => 'all',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '6',
            'table'         => self::getTable(),
            'field'         => 'carrier',
            'name'          => __('Carrier', 'transitmanager'),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '7',
            'table'         => self::getTable(),
            'field'         => 'tracking_number',
            'name'          => __('Tracking number', 'transitmanager'),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '8',
            'table'         => self::getTable(),
            'field'         => 'expected_date',
            'name'          => __('Expected arrival', 'transitmanager'),
            'datatype'      => 'date',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '9',
            'table'         => self::getTable(),
            'field'         => 'date_shipped',
            'name'          => __('Shipped on', 'transitmanager'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '10',
            'table'         => self::getTable(),
            'field'         => 'date_closed',
            'name'          => __('Closed on', 'transitmanager'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '11',
            'table'         => self::getTable(),
            'field'         => 'is_overdue',
            'name'          => __('Overdue', 'transitmanager'),
            'datatype'      => 'bool',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '80',
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => __('Source entity', 'transitmanager'),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        return $tab;
    }

    /* ------------------------------------------------------------------ */
    /* Display                                                             */
    /* ------------------------------------------------------------------ */

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        $this->addStandardTab(Log::class, $tabs, $options);
        return $tabs;
    }

    public function showForm($ID, array $options = [])
    {
        if (!$this->getFromDB($ID) || !$this->canViewItem()) {
            return false;
        }

        TemplateRenderer::getInstance()->display('@transitmanager/shipment.html.twig', [
            'item'        => $this,
            'status'      => self::getStatusLabel((string) $this->fields['status']),
            'source'      => Dropdown::getDropdownName('glpi_entities', (int) $this->fields['entities_id']),
            'destination' => Dropdown::getDropdownName('glpi_entities', (int) $this->fields['destination_entities_id']),
            'sender'      => getUserName((int) $this->fields['users_id_sender']),
            'closer'      => (int) $this->fields['users_id_closer'] > 0 ? getUserName((int) $this->fields['users_id_closer']) : '',
            'lines'       => array_map(
                static fn(array $line) => $line + ['status_label' => Shipment_Item::getStatusLabel((string) $line['line_status'])],
                Shipment_Item::getLinesForShipment($this->getID())
            ),
            'can_cancel'  => $this->canCancel(),
            'form_url'    => self::getFormURL(),
        ]);
        return true;
    }

    /**
     * URL of the ship form. With $items, the form is preloaded with those assets.
     *
     * @param array<string, int[]> $items itemtype => ids
     */
    public static function getShipFormUrl(array $items = [], bool $from_selection = false): string
    {
        $params = ['ship' => 1];
        if ($items !== []) {
            $params['items'] = $items;
        }
        if ($from_selection) {
            $params['from_selection'] = 1;
        }
        return self::getFormURL() . '?' . http_build_query($params);
    }

    /* ------------------------------------------------------------------ */
    /* Massive action "Ship to another entity" (SPEC §8.2)                 */
    /* ------------------------------------------------------------------ */

    /**
     * Actions offered on asset lists, through hook.php plugin_transitmanager_MassiveActions().
     *
     * @return array<string, string>
     */
    public static function getMassiveActionsForAssetType(string $itemtype): array
    {
        if (!self::canShip() || !in_array($itemtype, Config::getInstance()->getItemtypes(), true)) {
            return [];
        }
        return [
            self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'ship'
                => "<i class='" . htmlescape(self::getIcon()) . "'></i>" . __s('Ship to another entity', 'transitmanager'),
        ];
    }

    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        if ($ma->getAction() === 'ship') {
            // Shown once, before processing: start from an empty selection.
            unset($_SESSION[self::SELECTION_SESSION_KEY]);
            echo '<p>' . __s('The selected items will be loaded into the shipping form, where you choose the destination.', 'transitmanager') . '</p>';
            echo Html::submit(_x('button', 'Continue', 'transitmanager'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
            return true;
        }
        return parent::showMassiveActionsSubForm($ma);
    }

    public static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids)
    {
        if ($ma->getAction() !== 'ship') {
            parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
            return;
        }

        // Only collect here; every check runs again when the form is displayed and posted.
        foreach ($ids as $id) {
            if (self::canShip()) {
                $_SESSION[self::SELECTION_SESSION_KEY][$item::class][(int) $id] = (int) $id;
                $ma->itemDone($item::class, $id, MassiveAction::ACTION_OK);
            } else {
                $ma->itemDone($item::class, $id, MassiveAction::ACTION_NORIGHT);
            }
        }
        $ma->setRedirect(self::getShipFormUrl([], true));
    }
}
