<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use Notification;
use Notification_NotificationTemplate;

/**
 * Default notifications and templates (SPEC.md §9), installed idempotently:
 * - a template is matched by itemtype + name, a notification by itemtype + event;
 * - anything that already exists is left untouched (an administrator may have edited it), so
 *   reinstalling or upgrading never duplicates or overwrites.
 * The itemtype is the class name (GlpiPlugin\Transitmanager\Shipment), never a label (⚠BP i).
 * Templates are in English (user decision); more translations can be added in Setup >
 * Notifications > Notification templates.
 */
final class NotificationInstaller
{
    private const TABLE_NOTIFICATIONS = 'glpi_notifications';
    private const TABLE_TEMPLATES     = 'glpi_notificationtemplates';
    private const TABLE_TRANSLATIONS  = 'glpi_notificationtemplatetranslations';
    private const TABLE_LINKS         = 'glpi_notifications_notificationtemplates';
    private const TABLE_TARGETS       = 'glpi_notificationtargets';

    /**
     * @return array<string, array{name: string, subject: string, intro: string}>
     */
    private static function getDefinitions(): array
    {
        return [
            NotificationTargetShipment::EVENT_SHIPPED => [
                'name'    => 'Transit manager - Items shipped',
                'subject' => 'Shipment ##shipment.reference## to ##shipment.destination##: on its way',
                'intro'   => '##shipment.sender## shipped ##shipment.itemcount## item(s) from ##shipment.source## to ##shipment.destination##. When they arrive, open the shipment to confirm receipt.',
            ],
            NotificationTargetShipment::EVENT_CANCELLED => [
                'name'    => 'Transit manager - Shipment or items cancelled',
                'subject' => 'Shipment ##shipment.reference##: cancelled',
                'intro'   => '##shipment.actor## cancelled the following item(s) of shipment ##shipment.reference##. They stay in ##shipment.source## and are no longer expected in ##shipment.destination##.',
            ],
            NotificationTargetShipment::EVENT_RECEIVED => [
                'name'    => 'Transit manager - Shipment received',
                'subject' => 'Shipment ##shipment.reference##: received in ##shipment.destination##',
                'intro'   => '##shipment.actor## confirmed receipt of the shipment in ##shipment.destination##. Every item has arrived.',
            ],
            NotificationTargetShipment::EVENT_PARTIALLY_RECEIVED => [
                'name'    => 'Transit manager - Shipment partially received',
                'subject' => 'Shipment ##shipment.reference##: partially received in ##shipment.destination##',
                'intro'   => '##shipment.actor## confirmed receipt of the following item(s) in ##shipment.destination##. Items that did not arrive are marked missing: open the shipment to follow them up.',
            ],
            NotificationTargetShipment::EVENT_REFUSED => [
                'name'    => 'Transit manager - Items refused',
                'subject' => 'Shipment ##shipment.reference##: items refused by ##shipment.destination##',
                'intro'   => '##shipment.actor## refused the following item(s). They were not transferred. When they are back with you, open the shipment and acknowledge the return.',
            ],
            NotificationTargetShipment::EVENT_RETURNED => [
                'name'    => 'Transit manager - Return acknowledged',
                'subject' => 'Shipment ##shipment.reference##: return of refused items acknowledged',
                'intro'   => '##shipment.actor## confirmed that the following refused item(s) are back in ##shipment.source##.',
            ],
            NotificationTargetShipment::EVENT_LOST => [
                'name'    => 'Transit manager - Items marked lost',
                'subject' => 'Shipment ##shipment.reference##: items marked lost',
                'intro'   => '##shipment.actor## marked the following item(s) of shipment ##shipment.reference## as lost. They are no longer expected in ##shipment.destination##.',
            ],
            NotificationTargetShipment::EVENT_OVERDUE => [
                'name'    => 'Transit manager - Shipment overdue',
                'subject' => 'Shipment ##shipment.reference## to ##shipment.destination## is overdue',
                'intro'   => 'Shipment ##shipment.reference## from ##shipment.source## to ##shipment.destination## has not been fully received in time. If the items arrived, please confirm receipt; otherwise the sender can follow up with the carrier.',
            ],
        ];
    }

    public static function install(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $itemtype = Shipment::class;
        $now      = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        foreach (self::getDefinitions() as $event => $definition) {
            // Template (matched by itemtype + name).
            $template = $DB->request([
                'SELECT' => ['id'],
                'FROM'   => self::TABLE_TEMPLATES,
                'WHERE'  => ['itemtype' => $itemtype, 'name' => $definition['name']],
                'LIMIT'  => 1,
            ])->current();
            if ($template) {
                $templates_id = (int) $template['id'];
            } else {
                $DB->insert(self::TABLE_TEMPLATES, [
                    'name'          => $definition['name'],
                    'itemtype'      => $itemtype,
                    'date_creation' => $now,
                    'date_mod'      => $now,
                ]);
                $templates_id = (int) $DB->insertId();
                $DB->insert(self::TABLE_TRANSLATIONS, [
                    'notificationtemplates_id' => $templates_id,
                    'language'                 => '',
                    'subject'                  => $definition['subject'],
                    'content_text'             => self::getText($definition['intro']),
                    'content_html'             => self::getHtml($definition['intro']),
                ]);
            }

            // Notification (matched by itemtype + event): left alone if one exists.
            if (countElementsInTable(self::TABLE_NOTIFICATIONS, ['itemtype' => $itemtype, 'event' => $event]) > 0) {
                continue;
            }
            $DB->insert(self::TABLE_NOTIFICATIONS, [
                'name'          => $definition['name'],
                'entities_id'   => 0,
                'is_recursive'  => 1,
                'itemtype'      => $itemtype,
                'event'         => $event,
                'is_active'     => 1,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
            $notifications_id = (int) $DB->insertId();
            $DB->insert(self::TABLE_LINKS, [
                'notifications_id'         => $notifications_id,
                'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
                'notificationtemplates_id' => $templates_id,
            ]);
            foreach (NotificationTargetShipment::DEFAULT_RECIPIENTS[$event] as $recipient) {
                $DB->insert(self::TABLE_TARGETS, [
                    'notifications_id' => $notifications_id,
                    'type'             => Notification::USER_TYPE,
                    'items_id'         => $recipient,
                ]);
            }
        }
    }

    /**
     * Remove every notification, template and queued mail of shipments.
     */
    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $itemtype = Shipment::class;

        $notifications = array_column(iterator_to_array($DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::TABLE_NOTIFICATIONS,
            'WHERE'  => ['itemtype' => $itemtype],
        ]), false), 'id');
        if ($notifications !== []) {
            $DB->delete(self::TABLE_TARGETS, ['notifications_id' => $notifications]);
            $DB->delete(self::TABLE_LINKS, ['notifications_id' => $notifications]);
            $DB->delete(self::TABLE_NOTIFICATIONS, ['id' => $notifications]);
        }

        $templates = array_column(iterator_to_array($DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::TABLE_TEMPLATES,
            'WHERE'  => ['itemtype' => $itemtype],
        ]), false), 'id');
        if ($templates !== []) {
            $DB->delete(self::TABLE_TRANSLATIONS, ['notificationtemplates_id' => $templates]);
            $DB->delete(self::TABLE_LINKS, ['notificationtemplates_id' => $templates]);
            $DB->delete(self::TABLE_TEMPLATES, ['id' => $templates]);
        }

        $DB->delete('glpi_queuednotifications', ['itemtype' => $itemtype]);
    }

    private static function getHtml(string $intro): string
    {
        return <<<HTML
<p>{$intro}</p>
<table style="border-collapse: collapse;">
<tbody>
<tr><td style="padding: 2px 12px 2px 0;"><strong>##lang.shipment.reference##</strong></td><td>##shipment.reference## (##shipment.status##)</td></tr>
<tr><td style="padding: 2px 12px 2px 0;"><strong>##lang.shipment.source##</strong></td><td>##shipment.source##</td></tr>
<tr><td style="padding: 2px 12px 2px 0;"><strong>##lang.shipment.destination##</strong></td><td>##shipment.destination##</td></tr>
<tr><td style="padding: 2px 12px 2px 0;"><strong>##lang.shipment.sender##</strong></td><td>##shipment.sender## (##shipment.date_shipped##)</td></tr>
##IFshipment.carrier##<tr><td style="padding: 2px 12px 2px 0;"><strong>##lang.shipment.carrier##</strong></td><td>##shipment.carrier## ##shipment.tracking##</td></tr>##ENDIFshipment.carrier##
##IFshipment.expected_date##<tr><td style="padding: 2px 12px 2px 0;"><strong>##lang.shipment.expected_date##</strong></td><td>##shipment.expected_date##</td></tr>##ENDIFshipment.expected_date##
##IFshipment.reason##<tr><td style="padding: 2px 12px 2px 0;"><strong>##lang.shipment.reason##</strong></td><td>##shipment.reason##</td></tr>##ENDIFshipment.reason##
##IFshipment.comment##<tr><td style="padding: 2px 12px 2px 0;"><strong>##lang.shipment.comment##</strong></td><td>##shipment.comment##</td></tr>##ENDIFshipment.comment##
</tbody>
</table>
<p><strong>##lang.items##</strong></p>
<table style="border-collapse: collapse;" border="1" cellpadding="4">
<thead><tr><th>##lang.item.type##</th><th>##lang.item.name##</th><th>##lang.item.serial##</th><th>##lang.item.otherserial##</th><th>##lang.item.status##</th></tr></thead>
<tbody>
##FOREACHitems##<tr><td>##item.type##</td><td>##item.name##</td><td>##item.serial##</td><td>##item.otherserial##</td><td>##item.status##</td></tr>##ENDFOREACHitems##
</tbody>
</table>
<p><a href="##shipment.url##">##shipment.url##</a></p>
HTML;
    }

    private static function getText(string $intro): string
    {
        return <<<TEXT
{$intro}

##lang.shipment.reference##: ##shipment.reference## (##shipment.status##)
##lang.shipment.source##: ##shipment.source##
##lang.shipment.destination##: ##shipment.destination##
##lang.shipment.sender##: ##shipment.sender## (##shipment.date_shipped##)
##IFshipment.carrier####lang.shipment.carrier##: ##shipment.carrier## ##shipment.tracking##
##ENDIFshipment.carrier####IFshipment.expected_date####lang.shipment.expected_date##: ##shipment.expected_date##
##ENDIFshipment.expected_date####IFshipment.reason####lang.shipment.reason##: ##shipment.reason##
##ENDIFshipment.reason####IFshipment.comment####lang.shipment.comment##: ##shipment.comment##
##ENDIFshipment.comment##
##lang.items##:
##FOREACHitems##- ##item.type## ##item.name## (##item.serial## / ##item.otherserial##): ##item.status##
##ENDFOREACHitems##
##shipment.url##
TEXT;
    }
}
