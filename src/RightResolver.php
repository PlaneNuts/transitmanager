<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use Profile_User;
use ProfileRight;
use Session;
use User;

/**
 * Database-based Receive check (SPEC.md §4.3, ⚠BP b).
 *
 * A user may receive for entity E when one of their Profile_User rows, on ANY of their
 * profiles (not only the active one), carries the Receive bit and covers E: either directly
 * (entities_id = E) or through a recursive authorisation on an ancestor of E. The user must
 * be active, not deleted, and inside their validity dates (same rule as login, Session.php).
 *
 * Read-only: this class never touches $_SESSION or any Profile_User row.
 */
final class RightResolver
{
    /** @var array<int, int[]> per-request cache: users_id => receivable entity ids */
    private static array $cache = [];

    /**
     * Every entity the user may receive shipments for.
     *
     * @return int[]
     */
    public static function getReceivableEntities(int $users_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($users_id <= 0) {
            return [];
        }
        if (isset(self::$cache[$users_id])) {
            return self::$cache[$users_id];
        }

        $now   = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $pu    = Profile_User::getTable();
        $pr    = ProfileRight::getTable();
        $users = User::getTable();

        $iterator = $DB->request([
            'SELECT'     => ["$pu.entities_id", "$pu.is_recursive"],
            'DISTINCT'   => true,
            'FROM'       => $pu,
            'INNER JOIN' => [
                $pr    => ['ON' => [$pr => 'profiles_id', $pu => 'profiles_id']],
                $users => ['ON' => [$users => 'id', $pu => 'users_id']],
            ],
            'WHERE'      => [
                "$pu.users_id"     => $users_id,
                "$pr.name"         => Shipment::$rightname,
                "$pr.rights"       => ['&', Shipment::RECEIVE],
                "$users.is_active"  => 1,
                "$users.is_deleted" => 0,
                ['OR' => [["$users.begin_date" => null], ["$users.begin_date" => ['<', $now]]]],
                ['OR' => [["$users.end_date" => null], ["$users.end_date" => ['>', $now]]]],
            ],
        ]);

        $entities = [];
        foreach ($iterator as $row) {
            $entity = (int) $row['entities_id'];
            $entities[$entity] = $entity;
            if ((int) $row['is_recursive'] === 1) {
                foreach (getSonsOf('glpi_entities', $entity) as $son) {
                    $entities[(int) $son] = (int) $son;
                }
            }
        }

        return self::$cache[$users_id] = array_values($entities);
    }

    public static function canReceive(int $users_id, int $entities_id): bool
    {
        return in_array($entities_id, self::getReceivableEntities($users_id), true);
    }

    public static function currentUserCanReceive(int $entities_id): bool
    {
        return self::canReceive((int) Session::getLoginUserID(), $entities_id);
    }

    /**
     * Does the current user hold Receive anywhere (any profile)?
     */
    public static function currentUserIsReceiver(): bool
    {
        return self::getReceivableEntities((int) Session::getLoginUserID()) !== [];
    }

    /**
     * Users holding a plugin right bit (Ship, Receive, Cancel any) through any profile that covers
     * the entity: directly, or through a recursive authorisation on an ancestor. Same validity
     * rules as getReceivableEntities(). Used to resolve notification recipients (SPEC §9).
     *
     * @return array<int, string> users_id => language ('' = default)
     */
    public static function getUsersWithRight(int $bit, int $entities_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($entities_id < 0) {
            return [];
        }

        $now       = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $pu        = Profile_User::getTable();
        $pr        = ProfileRight::getTable();
        $users     = User::getTable();
        $ancestors = array_map('intval', array_values(getAncestorsOf('glpi_entities', $entities_id)));

        $coverage = [["$pu.entities_id" => $entities_id]];
        if ($ancestors !== []) {
            $coverage[] = ["$pu.entities_id" => $ancestors, "$pu.is_recursive" => 1];
        }

        $result = [];
        foreach (
            $DB->request([
                'SELECT'     => ["$users.id", "$users.language"],
                'DISTINCT'   => true,
                'FROM'       => $pu,
                'INNER JOIN' => [
                    $pr    => ['ON' => [$pr => 'profiles_id', $pu => 'profiles_id']],
                    $users => ['ON' => [$users => 'id', $pu => 'users_id']],
                ],
                'WHERE'      => [
                    "$pr.name"          => Shipment::$rightname,
                    "$pr.rights"        => ['&', $bit],
                    "$users.is_active"  => 1,
                    "$users.is_deleted" => 0,
                    ['OR' => $coverage],
                    ['OR' => [["$users.begin_date" => null], ["$users.begin_date" => ['<', $now]]]],
                    ['OR' => [["$users.end_date" => null], ["$users.end_date" => ['>', $now]]]],
                ],
            ]) as $row
        ) {
            $result[(int) $row['id']] = (string) ($row['language'] ?? '');
        }
        return $result;
    }

    public static function clearCache(): void
    {
        self::$cache = [];
    }
}
