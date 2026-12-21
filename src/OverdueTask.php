<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonGLPI;
use CronTask;
use Log;

/**
 * Automatic action "TransitOverdue" (SPEC.md §9), registered at install, runs every hour:
 *
 * 1. Releases stale claims: a shipment left in "receiving" (being processed) for more than
 *    STALE_CLAIM_MINUTES by a request that died gets the status its lines call for.
 * 2. Flags overdue shipments: in transit or partially received, and past their expected date
 *    or, without one, past date_shipped + the configured number of days. The flag is cleared
 *    once a shipment is no longer overdue.
 * 3. Sends the "overdue" reminder at most once per calendar day per shipment, for as long as it
 *    stays overdue (user decision: daily until resolved).
 */
class OverdueTask extends CommonGLPI
{
    public const TASK_NAME           = 'TransitOverdue';
    /**
     * A claim older than this is considered abandoned. Receipt line updates are conditional on
     * the status read under the claim, so even a receipt still running after this delay can't
     * overwrite another one: the slower one rolls back.
     */
    public const STALE_CLAIM_MINUTES = 15;

    /** Shipments that can still be late: something is still expected to arrive. */
    public const WATCHED_STATUSES = [Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_PARTIALLY_RECEIVED];

    public static function getTypeName($nb = 0)
    {
        return __('Transit manager', 'transitmanager');
    }

    /**
     * @return array{description: string}
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::TASK_NAME
            ? ['description' => __('Flag overdue shipments, send daily reminders, release stuck shipments', 'transitmanager')]
            : [];
    }

    public static function register(): void
    {
        // Does nothing if already registered (CronTask::register() checks itemtype + name).
        CronTask::register(self::class, self::TASK_NAME, HOUR_TIMESTAMP, [
            'comment' => __('Transit manager: overdue shipments', 'transitmanager'),
        ]);
    }

    /**
     * @return int 1 = done, 0 = nothing to do
     */
    public static function cronTransitOverdue(CronTask $task): int
    {
        $released = self::releaseStaleClaims();
        [$flagged, $reminded] = self::processOverdue();

        $task->addVolume($released + $reminded);
        $task->log(sprintf(
            'Stale claims released: %d. Overdue shipments: %d. Reminders sent: %d.',
            $released,
            $flagged,
            $reminded
        ));
        return ($released + $flagged + $reminded) > 0 ? 1 : 0;
    }

    private static function releaseStaleClaims(): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $limit = date('Y-m-d H:i:s', strtotime($_SESSION['glpi_currenttime']) - self::STALE_CLAIM_MINUTES * MINUTE_TIMESTAMP);
        $count = 0;
        foreach (
            $DB->request([
                'SELECT' => ['id'],
                'FROM'   => Shipment::getTable(),
                'WHERE'  => [
                    'status'   => Shipment::STATUS_RECEIVING,
                    'date_mod' => ['<', $limit],
                ],
            ]) as $row
        ) {
            Workflow::release((int) $row['id']);
            Log::history((int) $row['id'], Shipment::class, [0, '', sprintf(
                __('Released by the automatic action: it was being processed for more than %d minutes.', 'transitmanager'),
                self::STALE_CLAIM_MINUTES
            )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            $count++;
        }
        return $count;
    }

    /**
     * @return array{0: int, 1: int} [overdue shipments, reminders sent]
     */
    private static function processOverdue(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $now   = $_SESSION['glpi_currenttime'];
        $today = date('Y-m-d', strtotime($now));
        $days  = max(1, (int) Config::getInstance()->fields['overdue_days']);
        $sent_before = date('Y-m-d H:i:s', strtotime($now) - $days * DAY_TIMESTAMP);

        $overdue = [];
        foreach (
            $DB->request([
                'SELECT' => ['id', 'is_overdue', 'date_overdue_notified'],
                'FROM'   => Shipment::getTable(),
                'WHERE'  => [
                    'status' => self::WATCHED_STATUSES,
                    'OR'     => [
                        // Expected date passed (the day itself is not late yet).
                        ['expected_date' => ['<', $today]],
                        // No expected date: the configured delay since shipping.
                        ['expected_date' => null, 'date_shipped' => ['<', $sent_before]],
                    ],
                ],
            ]) as $row
        ) {
            $overdue[(int) $row['id']] = $row;
        }

        // Clear the flag on shipments that are no longer overdue (received, cancelled, new date…).
        $clear = ['is_overdue' => 1];
        if ($overdue !== []) {
            $clear['NOT'] = ['id' => array_keys($overdue)];
        }
        $DB->update(Shipment::getTable(), ['is_overdue' => 0], $clear);

        $reminded = 0;
        foreach ($overdue as $id => $row) {
            if ((int) $row['is_overdue'] !== 1) {
                $DB->update(Shipment::getTable(), ['is_overdue' => 1], ['id' => $id]);
                Log::history($id, Shipment::class, [0, '', __('Shipment is overdue', 'transitmanager')], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            }

            // Daily reminder: not yet today.
            $last = $row['date_overdue_notified'];
            if ($last !== null && date('Y-m-d', strtotime((string) $last)) === $today) {
                continue;
            }
            $DB->update(Shipment::getTable(), ['date_overdue_notified' => $now], ['id' => $id]);
            Notifier::raise(NotificationTargetShipment::EVENT_OVERDUE, $id);
            $reminded++;
        }

        return [count($overdue), $reminded];
    }
}
