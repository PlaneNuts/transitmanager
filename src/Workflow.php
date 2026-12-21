<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use Session;

/**
 * The server-side transition table (SPEC.md §5) and the shipment claim shared by every write
 * that changes lines of an existing shipment.
 *
 * Whatever a form offers, an action is only carried out on lines whose current status (read
 * after the claim) is a "from" status of that action. Anything else is rejected.
 */
final class Workflow
{
    public const ACTION_RECEIVE     = 'receive';
    public const ACTION_REFUSE      = 'refuse';
    public const ACTION_CANCEL      = 'cancel';
    public const ACTION_MARK_LOST   = 'mark_lost';
    public const ACTION_RESHIP      = 'reship';
    public const ACTION_ACKNOWLEDGE = 'acknowledge';

    /** action => [from line status => to line status] */
    public const TRANSITIONS = [
        self::ACTION_RECEIVE => [
            Shipment_Item::STATUS_IN_TRANSIT => Shipment_Item::STATUS_RECEIVED,
            Shipment_Item::STATUS_MISSING    => Shipment_Item::STATUS_RECEIVED,
        ],
        self::ACTION_REFUSE => [
            Shipment_Item::STATUS_IN_TRANSIT => Shipment_Item::STATUS_REFUSED,
            Shipment_Item::STATUS_MISSING    => Shipment_Item::STATUS_REFUSED,
        ],
        self::ACTION_CANCEL => [
            Shipment_Item::STATUS_IN_TRANSIT => Shipment_Item::STATUS_CANCELLED,
            Shipment_Item::STATUS_MISSING    => Shipment_Item::STATUS_CANCELLED,
        ],
        self::ACTION_MARK_LOST => [
            Shipment_Item::STATUS_IN_TRANSIT => Shipment_Item::STATUS_LOST,
            Shipment_Item::STATUS_MISSING    => Shipment_Item::STATUS_LOST,
        ],
        self::ACTION_RESHIP => [
            Shipment_Item::STATUS_MISSING => Shipment_Item::STATUS_RESHIPPED,
        ],
        self::ACTION_ACKNOWLEDGE => [
            Shipment_Item::STATUS_REFUSED => Shipment_Item::STATUS_RETURNED,
        ],
    ];

    /**
     * Shipment statuses from which line actions may start. A claimed shipment ("receiving") is
     * never among them, so concurrent writes are refused instead of interleaved.
     */
    public const ACTIONABLE_SHIPMENT_STATUSES = [
        self::ACTION_RECEIVE     => [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_PARTIALLY_RECEIVED],
        self::ACTION_REFUSE      => [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_PARTIALLY_RECEIVED],
        self::ACTION_CANCEL      => [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_PARTIALLY_RECEIVED, Shipment::STATUS_REFUSED],
        self::ACTION_MARK_LOST   => [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_PARTIALLY_RECEIVED, Shipment::STATUS_REFUSED],
        self::ACTION_RESHIP      => [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_PARTIALLY_RECEIVED, Shipment::STATUS_REFUSED],
        self::ACTION_ACKNOWLEDGE => [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_PARTIALLY_RECEIVED, Shipment::STATUS_REFUSED],
    ];

    /** Actions carried out by the sending side (SPEC §4.5 check). */
    public const SENDER_ACTIONS = [self::ACTION_CANCEL, self::ACTION_MARK_LOST, self::ACTION_RESHIP, self::ACTION_ACKNOWLEDGE];

    /**
     * @return string[] line statuses the action applies to
     */
    public static function fromStatuses(string $action): array
    {
        return array_keys(self::TRANSITIONS[$action] ?? []);
    }

    public static function targetStatus(string $action, string $from): ?string
    {
        return self::TRANSITIONS[$action][$from] ?? null;
    }

    public static function allows(string $action, string $from): bool
    {
        return self::targetStatus($action, $from) !== null;
    }

    /**
     * Shipment status from its lines (SPEC §5.1).
     *
     * - no open line: received (all received), cancelled (all cancelled) or closed;
     * - only refused lines open: refused, waiting for the sender to acknowledge the return;
     * - otherwise partially received if something arrived, else in transit.
     *
     * @param array<int, array{line_status: string}> $lines
     */
    public static function computeStatus(array $lines): string
    {
        $count     = count($lines);
        $received  = 0;
        $cancelled = 0;
        $awaiting  = 0;
        $refused   = 0;
        foreach ($lines as $line) {
            switch ($line['line_status']) {
                case Shipment_Item::STATUS_RECEIVED:
                    $received++;
                    break;
                case Shipment_Item::STATUS_CANCELLED:
                    $cancelled++;
                    break;
                case Shipment_Item::STATUS_IN_TRANSIT:
                case Shipment_Item::STATUS_MISSING:
                case Shipment_Item::STATUS_FAILED:
                    $awaiting++;
                    break;
                case Shipment_Item::STATUS_REFUSED:
                    $refused++;
                    break;
            }
        }

        if ($awaiting === 0 && $refused === 0) {
            if ($count > 0 && $received === $count) {
                return Shipment::STATUS_RECEIVED;
            }
            if ($count > 0 && $cancelled === $count) {
                return Shipment::STATUS_CANCELLED;
            }
            return Shipment::STATUS_CLOSED;
        }
        if ($awaiting === 0) {
            return Shipment::STATUS_REFUSED;
        }
        return $received > 0 ? Shipment::STATUS_PARTIALLY_RECEIVED : Shipment::STATUS_IN_TRANSIT;
    }

    public static function isTerminal(string $status): bool
    {
        return in_array($status, [Shipment::STATUS_RECEIVED, Shipment::STATUS_CANCELLED, Shipment::STATUS_CLOSED], true);
    }

    /**
     * Atomic claim: move the shipment to the short-lived "receiving" (being processed) status,
     * only if it is currently in one of $from. Exactly one concurrent request wins.
     */
    public static function claim(int $shipments_id, array $from): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(
            Shipment::getTable(),
            ['status' => Shipment::STATUS_RECEIVING, 'date_mod' => $_SESSION['glpi_currenttime']],
            ['id' => $shipments_id, 'status' => $from]
        );
        return $DB->affectedRows() === 1;
    }

    /**
     * End a claim: set the status the lines call for, and the closing date and user when it
     * becomes terminal. Returns the new status.
     */
    public static function finish(int $shipments_id): string
    {
        /** @var \DBmysql $DB */
        global $DB;

        $status = self::computeStatus(Shipment_Item::getLinesForShipment($shipments_id));
        $update = ['status' => $status, 'date_mod' => $_SESSION['glpi_currenttime']];
        if (self::isTerminal($status)) {
            $update += [
                'date_closed'     => $_SESSION['glpi_currenttime'],
                'users_id_closer' => (int) Session::getLoginUserID(),
            ];
        }
        $DB->update(Shipment::getTable(), $update, ['id' => $shipments_id, 'status' => Shipment::STATUS_RECEIVING]);
        return $status;
    }

    /**
     * Put a claimed shipment back without closing it (used after a failure, once the
     * transaction is rolled back).
     */
    public static function release(int $shipments_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->update(
            Shipment::getTable(),
            [
                'status'   => self::computeStatus(Shipment_Item::getLinesForShipment($shipments_id)),
                'date_mod' => $_SESSION['glpi_currenttime'],
            ],
            ['id' => $shipments_id, 'status' => Shipment::STATUS_RECEIVING]
        );
    }
}
