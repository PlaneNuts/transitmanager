<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use Dropdown;
use Html;
use Notification;
use NotificationTarget;

/**
 * Notifications of shipments (SPEC.md §9). GLPI finds this class from the itemtype
 * (NotificationTarget::getInstanceClass(): same namespace, "NotificationTarget" + class name).
 *
 * Recipients are resolved from the database like the Receive check (RightResolver), because
 * the receiving side usually has no profile on the shipment's (source) entity. Core's
 * addToRecipientsList() drops users without a profile on the notification entity, so each
 * plugin recipient is added with the entity that actually gives them access (see addUser()).
 *
 * Template data comes from the shipment and the line snapshots only: no live asset data from
 * the source entity is sent to the receiving side (SPEC §4.4).
 */
class NotificationTargetShipment extends NotificationTarget
{
    /** Recipient types (Notification::USER_TYPE items_id), outside core's range. */
    public const SENDER                = 9101;
    public const DESTINATION_RECEIVERS = 9102;
    public const SOURCE_SHIPPERS       = 9103;
    public const SUPERVISORS           = 9104;

    public const EVENT_SHIPPED            = 'shipped';
    public const EVENT_CANCELLED          = 'cancelled';
    public const EVENT_RECEIVED           = 'received';
    public const EVENT_PARTIALLY_RECEIVED = 'partially_received';
    public const EVENT_REFUSED            = 'refused';
    public const EVENT_RETURNED           = 'returned';
    public const EVENT_LOST               = 'lost';
    public const EVENT_OVERDUE            = 'overdue';

    /** Default recipients per event, used by the installer (SPEC §9). */
    public const DEFAULT_RECIPIENTS = [
        self::EVENT_SHIPPED            => [self::DESTINATION_RECEIVERS, self::SENDER],
        self::EVENT_CANCELLED          => [self::DESTINATION_RECEIVERS, self::SENDER],
        self::EVENT_RECEIVED           => [self::SENDER, self::SOURCE_SHIPPERS],
        self::EVENT_PARTIALLY_RECEIVED => [self::SENDER, self::SOURCE_SHIPPERS],
        self::EVENT_REFUSED            => [self::SENDER],
        self::EVENT_RETURNED           => [self::DESTINATION_RECEIVERS],
        self::EVENT_LOST               => [self::DESTINATION_RECEIVERS, self::SUPERVISORS],
        self::EVENT_OVERDUE            => [self::DESTINATION_RECEIVERS, self::SENDER, self::SUPERVISORS],
    ];

    public function getEvents()
    {
        return [
            self::EVENT_SHIPPED            => __('Items shipped', 'transitmanager'),
            self::EVENT_CANCELLED          => __('Shipment or items cancelled', 'transitmanager'),
            self::EVENT_RECEIVED           => __('Shipment received', 'transitmanager'),
            self::EVENT_PARTIALLY_RECEIVED => __('Shipment partially received', 'transitmanager'),
            self::EVENT_REFUSED            => __('Items refused', 'transitmanager'),
            self::EVENT_RETURNED           => __('Return of refused items acknowledged', 'transitmanager'),
            self::EVENT_LOST               => __('Items marked lost', 'transitmanager'),
            self::EVENT_OVERDUE            => __('Shipment overdue', 'transitmanager'),
        ];
    }

    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::SENDER, __('Sender of the shipment', 'transitmanager'));
        $this->addTarget(self::DESTINATION_RECEIVERS, __('Users with Receive for the destination entity', 'transitmanager'));
        $this->addTarget(self::SOURCE_SHIPPERS, __('Users with Ship for the source entity', 'transitmanager'));
        $this->addTarget(self::SUPERVISORS, __('Users with Cancel any for the source or destination entity', 'transitmanager'));
    }

    public function addSpecificTargets($data, $options)
    {
        if ((int) $data['type'] !== Notification::USER_TYPE || !$this->obj instanceof Shipment) {
            return;
        }

        $source      = (int) $this->obj->fields['entities_id'];
        $destination = (int) $this->obj->fields['destination_entities_id'];

        switch ((int) $data['items_id']) {
            case self::SENDER:
                $this->addUser((int) $this->obj->fields['users_id_sender'], null, $source);
                break;

            case self::DESTINATION_RECEIVERS:
                foreach (RightResolver::getUsersWithRight(Shipment::RECEIVE, $destination) as $users_id => $language) {
                    $this->addUser($users_id, $language, $destination);
                }
                break;

            case self::SOURCE_SHIPPERS:
                foreach (RightResolver::getUsersWithRight(Shipment::SHIP, $source) as $users_id => $language) {
                    $this->addUser($users_id, $language, $source);
                }
                break;

            case self::SUPERVISORS:
                foreach ([$source, $destination] as $entity) {
                    foreach (RightResolver::getUsersWithRight(Shipment::CANCEL_ANY, $entity) as $users_id => $language) {
                        $this->addUser($users_id, $language, $entity);
                    }
                }
                break;
        }
    }

    /**
     * Add a recipient, checking their profile against the entity that gives them access to the
     * shipment (core checks the notification entity, i.e. the source, which receivers usually
     * can't see). Core still checks that the user is active, valid and has an email address.
     */
    private function addUser(int $users_id, ?string $language, int $entity): void
    {
        if ($users_id <= 0) {
            return;
        }
        $data = ['users_id' => $users_id];
        if ($language !== null && $language !== '') {
            $data['language'] = $language;
        } elseif ($language === null) {
            $user = new \User();
            if ($user->getFromDB($users_id) && !empty($user->fields['language'])) {
                $data['language'] = (string) $user->fields['language'];
            }
        }

        $saved        = $this->entity;
        $this->entity = $entity;
        try {
            $this->addToRecipientsList($data);
        } finally {
            $this->entity = $saved;
        }
    }

    public function addDataForTemplate($event, $options = [])
    {
        if (!$this->obj instanceof Shipment) {
            return;
        }
        $shipment = $this->obj;
        $fields   = $shipment->fields;
        $events   = $this->getAllEvents();

        $actor = (int) ($options['actor'] ?? 0);

        $this->data['##shipment.action##']        = $events[$event] ?? $event;
        $this->data['##shipment.reference##']     = (string) $fields['name'];
        $this->data['##shipment.status##']        = Shipment::getStatusLabel((string) $fields['status']);
        $this->data['##shipment.source##']        = Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id']);
        $this->data['##shipment.destination##']   = Dropdown::getDropdownName('glpi_entities', (int) $fields['destination_entities_id']);
        $this->data['##shipment.sender##']        = getUserName((int) $fields['users_id_sender']);
        $this->data['##shipment.actor##']         = $actor > 0 ? getUserName($actor) : '';
        $this->data['##shipment.carrier##']       = (string) ($fields['carrier'] ?? '');
        $this->data['##shipment.tracking##']      = (string) ($fields['tracking_number'] ?? '');
        $this->data['##shipment.expected_date##'] = !empty($fields['expected_date']) ? Html::convDate($fields['expected_date']) : '';
        $this->data['##shipment.date_shipped##']  = !empty($fields['date_shipped']) ? Html::convDateTime($fields['date_shipped']) : '';
        $this->data['##shipment.comment##']       = (string) ($fields['comment'] ?? '');
        $this->data['##shipment.reason##']        = (string) ($options['reason'] ?? '');
        $this->data['##shipment.url##']           = $this->formatURL(
            $options['additionnaloption']['usertype'] ?? self::GLPI_USER,
            Shipment::getFormURLWithID($shipment->getID(), false)
        );

        // Items concerned by this event (all items when none are given), and every item.
        $concerned = array_map('intval', $options['line_ids'] ?? []);
        $this->data['items'] = [];
        $this->data['lines'] = [];
        foreach (Shipment_Item::getLinesForShipment($shipment->getID()) as $line) {
            $values = self::lineValues($line);
            $this->data['lines'][] = self::prefix('line', $values);
            if ($concerned === [] || in_array((int) $line['id'], $concerned, true)) {
                $this->data['items'][] = self::prefix('item', $values);
            }
        }
        $this->data['##shipment.itemcount##'] = (string) count($this->data['items']);

        // FOREACH tags get no automatic ##lang.## label.
        $this->data['##lang.items##'] = __('Items', 'transitmanager');
        $this->data['##lang.lines##'] = __('All items of the shipment', 'transitmanager');

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            if (!isset($this->data[$tag])) {
                $this->data[$tag] = $values['label'];
            }
        }
    }

    /**
     * @return array<string, string> snapshot values of a line (never live asset data)
     */
    private static function lineValues(array $line): array
    {
        $snapshot = is_array($line['snapshot'] ?? null) ? $line['snapshot'] : [];
        return [
            'type'        => (string) ($snapshot['type_label'] ?? $line['itemtype']),
            'name'        => (string) ($snapshot['name'] ?? ('#' . $line['items_id'])),
            'serial'      => (string) ($snapshot['serial'] ?? ''),
            'otherserial' => (string) ($snapshot['otherserial'] ?? ''),
            'model'       => (string) ($snapshot['model'] ?? ''),
            'status'      => Shipment_Item::getStatusLabel((string) $line['line_status']),
            'reason'      => (string) ($line['status_reason'] ?? ''),
        ];
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function prefix(string $prefix, array $values): array
    {
        $tags = [];
        foreach ($values as $key => $value) {
            $tags["##$prefix.$key##"] = $value;
        }
        return $tags;
    }

    public function getTags()
    {
        $tags = [
            'shipment.action'        => __('Event', 'transitmanager'),
            'shipment.reference'     => __('Reference', 'transitmanager'),
            'shipment.status'        => __('Status'),
            'shipment.source'        => __('Source entity', 'transitmanager'),
            'shipment.destination'   => __('Destination entity', 'transitmanager'),
            'shipment.sender'        => __('Sender', 'transitmanager'),
            'shipment.actor'         => __('Done by', 'transitmanager'),
            'shipment.carrier'       => __('Carrier', 'transitmanager'),
            'shipment.tracking'      => __('Tracking number', 'transitmanager'),
            'shipment.expected_date' => __('Expected arrival', 'transitmanager'),
            'shipment.date_shipped'  => __('Shipped on', 'transitmanager'),
            'shipment.comment'       => __('Packing note', 'transitmanager'),
            'shipment.reason'        => __('Reason', 'transitmanager'),
            'shipment.url'           => __('URL'),
            'shipment.itemcount'     => __('Number of items', 'transitmanager'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }

        $line_tags = [
            'type'        => __('Type'),
            'name'        => __('Name'),
            'serial'      => __('Serial number'),
            'otherserial' => __('Inventory number'),
            'model'       => __('Model'),
            'status'      => __('Status'),
            'reason'      => __('Reason', 'transitmanager'),
        ];
        foreach (['item', 'line'] as $prefix) {
            foreach ($line_tags as $tag => $label) {
                $this->addTagToList(['tag' => "$prefix.$tag", 'label' => $label, 'value' => true]);
            }
        }

        $this->addTagToList([
            'tag'     => 'items',
            'label'   => __('Items concerned by the event', 'transitmanager'),
            'value'   => false,
            'foreach' => true,
        ]);
        $this->addTagToList([
            'tag'     => 'lines',
            'label'   => __('All items of the shipment', 'transitmanager'),
            'value'   => false,
            'foreach' => true,
        ]);

        asort($this->tag_descriptions);
        return $this->tag_descriptions;
    }
}
