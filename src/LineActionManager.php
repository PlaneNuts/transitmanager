<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;
use Dropdown;
use Log;
use Session;
use Throwable;
use Toolbox;

/**
 * Line actions on an existing shipment (SPEC.md §5.2): refuse (receiving side), and cancel a
 * line, mark lost, acknowledge a return (sending side). Re-ship goes through the ship form
 * (ShipmentManager::ship()) because it creates a new shipment.
 *
 * Each call: rights first, then a claim on the shipment and the lines read again under it, then
 * every selected line checked against Workflow::TRANSITIONS. One bad line rejects the request.
 */
final class LineActionManager
{
    public const MAX_REASON_LENGTH = 65535;

    /** Actions handled here, as posted by the shipment page. */
    public const ACTIONS = [
        Workflow::ACTION_REFUSE,
        Workflow::ACTION_CANCEL,
        Workflow::ACTION_MARK_LOST,
        Workflow::ACTION_ACKNOWLEDGE,
    ];

    /**
     * @param mixed $posted_lines line ids (untrusted)
     * @return int number of lines changed
     *
     * @throws ShipmentException
     */
    public static function apply(int $shipments_id, string $action, mixed $posted_lines, string $reason): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!in_array($action, self::ACTIONS, true)) {
            throw new ShipmentException([__('Unknown action.', 'transitmanager')]);
        }

        $shipment = new Shipment();
        if (!$shipment->getFromDB($shipments_id)) {
            throw new ShipmentException([__('Shipment not found.', 'transitmanager')]);
        }

        // Rights. Refusing is the receiving side's; everything else the sending side's (§4.5).
        $allowed = $action === Workflow::ACTION_REFUSE
            ? RightResolver::currentUserCanReceive((int) $shipment->fields['destination_entities_id'])
            : $shipment->isSenderAuthority();
        if (!$allowed) {
            throw new ShipmentException([__('You are not allowed to do this on this shipment.', 'transitmanager')]);
        }

        $reason = trim($reason);
        if ($action === Workflow::ACTION_REFUSE && $reason === '') {
            throw new ShipmentException([__('A reason is required to refuse items.', 'transitmanager')]);
        }
        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new ShipmentException([__('The reason is too long.', 'transitmanager')]);
        }

        $ticked = [];
        foreach (is_array($posted_lines) ? $posted_lines : [] as $line_id) {
            $line_id = filter_var($line_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($line_id !== false) {
                $ticked[$line_id] = $line_id;
            }
        }
        if ($ticked === []) {
            throw new ShipmentException([__('Select at least one item.', 'transitmanager')]);
        }

        $config = Config::getInstance();
        $now    = $_SESSION['glpi_currenttime'];
        $me     = (int) Session::getLoginUserID();
        $names  = [];

        $DB->beginTransaction();
        try {
            // Claim inside the transaction: a rollback puts the status back as well.
            if (!Workflow::claim($shipments_id, Workflow::ACTIONABLE_SHIPMENT_STATUSES[$action])) {
                throw new ShipmentException([__('This shipment is being processed by someone else, or its status no longer allows this. Reload the page and try again.', 'transitmanager')]);
            }

            $lines = [];
            foreach (Shipment_Item::getLinesForShipment($shipments_id) as $line) {
                $lines[(int) $line['id']] = $line;
            }

            // Every selected line must belong to this shipment and allow the action.
            $errors = [];
            foreach ($ticked as $line_id) {
                if (!isset($lines[$line_id])) {
                    throw new ShipmentException([__('One of the selected items is not part of this shipment. Reload the page and try again.', 'transitmanager')]);
                }
                $status = (string) $lines[$line_id]['line_status'];
                if (!Workflow::allows($action, $status)) {
                    $errors[] = sprintf(
                        __('%1$s: not possible while the item is "%2$s".', 'transitmanager'),
                        self::lineName($lines[$line_id]),
                        Shipment_Item::getStatusLabel($status)
                    );
                }
            }
            if ($errors !== []) {
                throw new ShipmentException($errors);
            }

            foreach ($ticked as $line_id) {
                $line = $lines[$line_id];
                $from = (string) $line['line_status'];
                $to   = (string) Workflow::targetStatus($action, $from);

                $DB->update(Shipment_Item::getTable(), [
                    'line_status'     => $to,
                    'status_reason'   => $reason === '' ? null : $reason,
                    'users_id_status' => $me,
                    'date_status'     => $now,
                    'error_message'   => null,
                    'date_mod'        => $now,
                ], ['id' => $line_id, 'line_status' => $from]);
                if ($DB->affectedRows() !== 1) {
                    throw new ShipmentException([__('This shipment changed while you were working on it. Reload the page and try again.', 'transitmanager')]);
                }

                $item = getItemForItemtype((string) $line['itemtype']);
                if (!$item || !$item->getFromDB((int) $line['items_id'])) {
                    // Should not happen (locked items can't be deleted); just release the lock.
                    $item = null;
                }

                if ($item !== null) {
                    self::applyAssetSide($action, $item, $line, $shipment, $reason, (int) $config->fields['states_id_lost']);
                }
                if ($action !== Workflow::ACTION_REFUSE) {
                    // Refused items stay locked until the sender acknowledges the return.
                    TransitLock::unlock((string) $line['itemtype'], (int) $line['items_id'], $line_id);
                }
                $names[] = self::lineName($line);
            }

            $message = sprintf('%s: %s', self::getActionLabel($action), implode(', ', $names));
            if ($reason !== '') {
                $message .= ' (' . $reason . ')';
            }
            Log::history($shipments_id, Shipment::class, [0, '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);

            Workflow::finish($shipments_id);

            $DB->commit();
        } catch (ShipmentException $e) {
            $DB->rollBack();
            TransitLock::clearCache();
            throw $e;
        } catch (Throwable $e) {
            $DB->rollBack();
            TransitLock::clearCache();
            Toolbox::logInFile('transitmanager', sprintf(
                "[%s failed] %s: %s (user: %s)\n",
                $action,
                $shipment->fields['name'],
                $e->getMessage(),
                $_SESSION['glpiname'] ?? 'unknown'
            ));
            throw new ShipmentException([__('The action could not be completed. Nothing was changed.', 'transitmanager')]);
        }

        // After commit (SPEC §6.3). A per-item cancel uses the "cancelled" event.
        Notifier::raise(match ($action) {
            Workflow::ACTION_REFUSE      => NotificationTargetShipment::EVENT_REFUSED,
            Workflow::ACTION_CANCEL      => NotificationTargetShipment::EVENT_CANCELLED,
            Workflow::ACTION_MARK_LOST   => NotificationTargetShipment::EVENT_LOST,
            Workflow::ACTION_ACKNOWLEDGE => NotificationTargetShipment::EVENT_RETURNED,
        }, $shipments_id, array_values($ticked), $reason);

        return count($names);
    }

    public static function getActionLabel(string $action): string
    {
        return match ($action) {
            Workflow::ACTION_REFUSE      => __('Refused', 'transitmanager'),
            Workflow::ACTION_CANCEL      => __('Cancelled', 'transitmanager'),
            Workflow::ACTION_MARK_LOST   => __('Marked lost', 'transitmanager'),
            Workflow::ACTION_ACKNOWLEDGE => __('Return acknowledged', 'transitmanager'),
            Workflow::ACTION_RESHIP      => __('Re-shipped', 'transitmanager'),
            default                      => $action,
        };
    }

    /**
     * Status and history of the asset for one line. Runs inside the transaction.
     */
    private static function applyAssetSide(
        string $action,
        CommonDBTM $item,
        array $line,
        Shipment $shipment,
        string $reason,
        int $lost_states_id
    ): void {
        $ref = (string) $shipment->fields['name'];

        switch ($action) {
            case Workflow::ACTION_REFUSE:
                $message = sprintf(
                    __('Refused by %1$s (shipment %2$s): %3$s', 'transitmanager'),
                    Dropdown::getDropdownName('glpi_entities', (int) $shipment->fields['destination_entities_id']),
                    $ref,
                    $reason
                );
                break;

            case Workflow::ACTION_CANCEL:
                ShipmentManager::restoreStatus($item, $line);
                $message = sprintf(__('Removed from shipment %s, no longer in transit', 'transitmanager'), $ref);
                break;

            case Workflow::ACTION_ACKNOWLEDGE:
                ShipmentManager::restoreStatus($item, $line);
                $message = sprintf(__('Return acknowledged by the sender (shipment %s)', 'transitmanager'), $ref);
                break;

            case Workflow::ACTION_MARK_LOST:
                if ($lost_states_id > 0 && array_key_exists('states_id', $item->fields)) {
                    TransferGuard::run([$item::class => [(int) $item->getID()]], static function () use ($item, $lost_states_id): void {
                        if (
                            (int) $item->fields['states_id'] !== $lost_states_id
                            && !$item->update(['id' => $item->getID(), 'states_id' => $lost_states_id])
                        ) {
                            throw new \RuntimeException(sprintf('Status of %s could not be set to lost.', $item->getNameID()));
                        }
                    });
                } else {
                    // No "lost" status configured: don't leave the in-transit one behind.
                    ShipmentManager::restoreStatus($item, $line);
                }
                $message = sprintf(__('Marked lost (shipment %s)', 'transitmanager'), $ref);
                break;

            default:
                return;
        }

        if ($reason !== '' && $action !== Workflow::ACTION_REFUSE) {
            $message .= ': ' . $reason;
        }
        ShipmentManager::assetHistory($item, $message);
    }

    /**
     * Name from the snapshot only: the receiving side must not see live source data.
     */
    private static function lineName(array $line): string
    {
        $snapshot = is_array($line['snapshot'] ?? null) ? $line['snapshot'] : [];
        $name     = (string) ($snapshot['name'] ?? '');
        return $name !== '' ? $name : sprintf('%s #%d', $snapshot['type_label'] ?? $line['itemtype'], $line['items_id']);
    }
}
