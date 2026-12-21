<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use NotificationEvent;
use Session;
use Throwable;
use Toolbox;

/**
 * Raises shipment notifications (SPEC.md §6.3, §9). Always called AFTER the commit of the
 * action, and after the notification settings switched off by Transfer::moveItems() have been
 * restored (ReceiptManager restores them in a finally block). A notification problem is logged
 * and never undoes or hides the action itself.
 */
final class Notifier
{
    /**
     * @param int[] $line_ids lines concerned by the event (empty = every line)
     */
    public static function raise(string $event, int $shipments_id, array $line_ids = [], string $reason = ''): void
    {
        try {
            // Fresh copy: the status and dates written by the action.
            $shipment = new Shipment();
            if (!$shipment->getFromDB($shipments_id)) {
                return;
            }
            NotificationEvent::raiseEvent($event, $shipment, [
                'line_ids' => array_values(array_map('intval', $line_ids)),
                'reason'   => $reason,
                'actor'    => (int) Session::getLoginUserID(),
            ]);
        } catch (Throwable $e) {
            Toolbox::logInFile('transitmanager', sprintf(
                "[notification %s failed] shipment %d: %s\n",
                $event,
                $shipments_id,
                $e->getMessage()
            ));
        }
    }
}
