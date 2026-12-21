<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use DBConnection;
use Migration;
use Profile as GlpiProfile;
use ProfileRight;

/**
 * Install / upgrade / uninstall logic (SPEC.md §3, §4.1, §12.9).
 *
 * - Tables are created with the GLPI-documented pattern (CREATE TABLE when missing) and every
 *   later schema change goes through Migration::addField()/addKey(), never raw ALTER.
 * - Rights are added only where missing: existing grants survive a reinstall or upgrade
 *   (itemloans deletes and re-adds them, which wipes them: do not copy that).
 * - Install is idempotent: running it twice changes nothing.
 */
final class Install
{
    public const TABLE_SHIPMENTS = 'glpi_plugin_transitmanager_shipments';
    public const TABLE_ITEMS     = 'glpi_plugin_transitmanager_shipments_items';
    public const TABLE_LOCKS     = 'glpi_plugin_transitmanager_locks';
    public const TABLE_CONFIGS   = 'glpi_plugin_transitmanager_configs';

    /** @return string[] */
    public static function getTables(): array
    {
        return [self::TABLE_SHIPMENTS, self::TABLE_ITEMS, self::TABLE_LOCKS, self::TABLE_CONFIGS];
    }

    public static function install(Migration $migration): bool
    {
        self::createTables($migration);
        self::upgradeTables($migration);
        $migration->executeMigration();

        self::createDefaultConfig();
        $first_install = self::installRights();
        if ($first_install) {
            self::grantConfigRightToInstaller();
        }

        // 0.6.0 (P4): notifications and the automatic action, both idempotent.
        NotificationInstaller::install();
        OverdueTask::register();

        return true;
    }

    public static function uninstall(Migration $migration): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach (self::getTables() as $table) {
            $migration->dropTable($table);
        }

        foreach (Profile::getAllRights() as $right) {
            ProfileRight::deleteProfileRights([$right['field']]);
        }

        // History rows of the plugin's own itemtypes would otherwise be orphaned.
        $DB->delete('glpi_logs', ['itemtype' => [Shipment::class, Config::class]]);

        NotificationInstaller::uninstall();
        // GLPI also does this after uninstall; explicit so nothing is left if it changes.
        \CronTask::unregister('transitmanager');

        // Links of documents to shipments (the documents themselves stay in GLPI, in the
        // source entity, like any other document).
        $DB->delete('glpi_documents_items', ['itemtype' => Shipment::class]);

        $migration->executeMigration();
        return true;
    }

    private static function createTables(Migration $migration): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign      = DBConnection::getDefaultPrimaryKeySignOption();
        $options   = "ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";

        if (!$DB->tableExists(self::TABLE_SHIPMENTS)) {
            $migration->displayMessage(sprintf('Creating table %s', self::TABLE_SHIPMENTS));
            $DB->doQuery("CREATE TABLE `" . self::TABLE_SHIPMENTS . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `name` varchar(255) DEFAULT NULL,
                `entities_id` int unsigned NOT NULL DEFAULT '0',
                `is_recursive` tinyint NOT NULL DEFAULT '0',
                `destination_entities_id` int unsigned NOT NULL DEFAULT '0',
                `status` varchar(32) NOT NULL DEFAULT 'in_transit',
                `users_id_sender` int unsigned NOT NULL DEFAULT '0',
                `carrier` varchar(255) DEFAULT NULL,
                `tracking_number` varchar(255) DEFAULT NULL,
                `expected_date` date DEFAULT NULL,
                `comment` text,
                `date_shipped` timestamp NULL DEFAULT NULL,
                `date_closed` timestamp NULL DEFAULT NULL,
                `users_id_closer` int unsigned NOT NULL DEFAULT '0',
                `close_reason` text,
                `is_overdue` tinyint NOT NULL DEFAULT '0',
                `date_overdue_notified` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `name` (`name`),
                KEY `entities_id` (`entities_id`),
                KEY `destination_entities_id` (`destination_entities_id`),
                KEY `status` (`status`),
                KEY `users_id_sender` (`users_id_sender`),
                KEY `users_id_closer` (`users_id_closer`),
                KEY `tracking_number` (`tracking_number`),
                KEY `is_overdue` (`is_overdue`),
                KEY `date_creation` (`date_creation`),
                KEY `date_mod` (`date_mod`)
            ) {$options}");
        }

        if (!$DB->tableExists(self::TABLE_ITEMS)) {
            $migration->displayMessage(sprintf('Creating table %s', self::TABLE_ITEMS));
            $DB->doQuery("CREATE TABLE `" . self::TABLE_ITEMS . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `plugin_transitmanager_shipments_id` int unsigned NOT NULL DEFAULT '0',
                `itemtype` varchar(255) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT '0',
                `line_status` varchar(32) NOT NULL DEFAULT 'in_transit',
                `previous_states_id` int unsigned NOT NULL DEFAULT '0',
                `applied_states_id` int unsigned NOT NULL DEFAULT '0',
                `snapshot` longtext,
                `is_connected_to` int unsigned NOT NULL DEFAULT '0',
                `users_id_receiver` int unsigned NOT NULL DEFAULT '0',
                `date_received` timestamp NULL DEFAULT NULL,
                `receipt_locations_id` int unsigned NOT NULL DEFAULT '0',
                `receipt_users_id` int unsigned NOT NULL DEFAULT '0',
                `receipt_groups_id` int unsigned NOT NULL DEFAULT '0',
                `receipt_users_id_tech` int unsigned NOT NULL DEFAULT '0',
                `error_message` text,
                `status_reason` text,
                `users_id_status` int unsigned NOT NULL DEFAULT '0',
                `date_status` timestamp NULL DEFAULT NULL,
                `reshipped_to` int unsigned NOT NULL DEFAULT '0',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `plugin_transitmanager_shipments_id` (`plugin_transitmanager_shipments_id`),
                KEY `item` (`itemtype`, `items_id`),
                KEY `line_status` (`line_status`),
                KEY `applied_states_id` (`applied_states_id`),
                KEY `is_connected_to` (`is_connected_to`),
                KEY `users_id_receiver` (`users_id_receiver`),
                KEY `receipt_locations_id` (`receipt_locations_id`),
                KEY `receipt_users_id` (`receipt_users_id`),
                KEY `receipt_groups_id` (`receipt_groups_id`),
                KEY `receipt_users_id_tech` (`receipt_users_id_tech`),
                KEY `users_id_status` (`users_id_status`),
                KEY `reshipped_to` (`reshipped_to`),
                KEY `date_mod` (`date_mod`)
            ) {$options}");
        }

        if (!$DB->tableExists(self::TABLE_LOCKS)) {
            $migration->displayMessage(sprintf('Creating table %s', self::TABLE_LOCKS));
            // UNIQUE(itemtype, items_id) is the concurrency guard against shipping an item twice (SPEC §3.3).
            $DB->doQuery("CREATE TABLE `" . self::TABLE_LOCKS . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `itemtype` varchar(255) NOT NULL,
                `items_id` int unsigned NOT NULL DEFAULT '0',
                `plugin_transitmanager_shipments_items_id` int unsigned NOT NULL DEFAULT '0',
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`itemtype`, `items_id`),
                KEY `plugin_transitmanager_shipments_items_id` (`plugin_transitmanager_shipments_items_id`)
            ) {$options}");
        }

        if (!$DB->tableExists(self::TABLE_CONFIGS)) {
            $migration->displayMessage(sprintf('Creating table %s', self::TABLE_CONFIGS));
            $DB->doQuery("CREATE TABLE `" . self::TABLE_CONFIGS . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `itemtypes` text,
                `transfers_id` int unsigned NOT NULL DEFAULT '0',
                `states_id_in_transit` int unsigned NOT NULL DEFAULT '0',
                `states_id_received` int unsigned NOT NULL DEFAULT '0',
                `states_id_lost` int unsigned NOT NULL DEFAULT '0',
                `overdue_days` int NOT NULL DEFAULT '14',
                `allow_inventory_updates` tinyint NOT NULL DEFAULT '1',
                `require_item_update_right` tinyint NOT NULL DEFAULT '0',
                `lookup_fields` text,
                `use_fields_lookup` tinyint NOT NULL DEFAULT '1',
                `fields_container` varchar(64) NOT NULL DEFAULT 'legacyinventoryids',
                `fields_field` varchar(64) NOT NULL DEFAULT 'legacyidfield',
                `destination_mode` varchar(32) NOT NULL DEFAULT 'top_level',
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `transfers_id` (`transfers_id`),
                KEY `states_id_in_transit` (`states_id_in_transit`),
                KEY `states_id_received` (`states_id_received`),
                KEY `states_id_lost` (`states_id_lost`)
            ) {$options}");
        }
    }

    /**
     * Schema changes between plugin versions, as Migration calls. Each step is idempotent
     * (Migration::addField/addKey skip existing fields and keys).
     */
    private static function upgradeTables(Migration $migration): void
    {
        // 0.2.0: status the plugin applied while in transit, so cancel only restores what it changed.
        $migration->addField(self::TABLE_ITEMS, 'applied_states_id', 'fkey', ['after' => 'previous_states_id']);
        $migration->addKey(self::TABLE_ITEMS, 'applied_states_id');

        // 0.4.0: who changed a line's status last (refuse, cancel, lost, re-ship, return), why,
        // and the shipment a re-shipped line went out again in.
        $migration->addField(self::TABLE_ITEMS, 'status_reason', 'text', ['after' => 'error_message']);
        $migration->addField(self::TABLE_ITEMS, 'users_id_status', 'fkey', ['after' => 'status_reason']);
        $migration->addField(self::TABLE_ITEMS, 'date_status', 'timestamp', ['after' => 'users_id_status']);
        $migration->addField(self::TABLE_ITEMS, 'reshipped_to', 'fkey', ['after' => 'date_status']);
        $migration->addKey(self::TABLE_ITEMS, 'users_id_status');
        $migration->addKey(self::TABLE_ITEMS, 'reshipped_to');

        // 0.5.0: scan lookup fields and allowed destinations.
        $migration->addField(self::TABLE_CONFIGS, 'lookup_fields', 'text', [
            'after'  => 'require_item_update_right',
            'update' => \DBmysql::quoteValue(json_encode(Config::LOOKUP_FIELDS)),
        ]);
        $migration->addField(self::TABLE_CONFIGS, 'use_fields_lookup', 'bool', ['after' => 'lookup_fields', 'value' => 1]);
        $migration->addField(self::TABLE_CONFIGS, 'fields_container', 'string', ['after' => 'use_fields_lookup', 'value' => 'legacyinventoryids']);
        $migration->addField(self::TABLE_CONFIGS, 'fields_field', 'string', ['after' => 'fields_container', 'value' => 'legacyidfield']);
        $migration->addField(self::TABLE_CONFIGS, 'destination_mode', 'string', ['after' => 'fields_field', 'value' => Config::DESTINATION_TOP_LEVEL]);
    }

    private static function createDefaultConfig(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (countElementsInTable(self::TABLE_CONFIGS, ['id' => Config::CONFIG_ID]) === 0) {
            $DB->insert(self::TABLE_CONFIGS, Config::getDefaults());
        }
    }

    /**
     * Add each plugin right, set to 0, on every profile that lacks it. Never touches existing rows.
     *
     * @return bool true if the rights did not exist at all before (first install)
     */
    private static function installRights(): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $first_install = false;

        foreach (Profile::getAllRights() as $right) {
            $name = $right['field'];

            if (countElementsInTable(ProfileRight::getTable(), ['name' => $name]) === 0) {
                $first_install = true;
            }

            $missing = $DB->request([
                'SELECT'    => ['glpi_profiles.id'],
                'FROM'      => GlpiProfile::getTable(),
                'LEFT JOIN' => [
                    ProfileRight::getTable() => [
                        'ON' => [
                            ProfileRight::getTable() => 'profiles_id',
                            GlpiProfile::getTable()  => 'id',
                            [
                                'AND' => [ProfileRight::getTable() . '.name' => $name],
                            ],
                        ],
                    ],
                ],
                'WHERE'     => [ProfileRight::getTable() . '.id' => null],
            ]);

            foreach ($missing as $row) {
                $DB->insert(ProfileRight::getTable(), [
                    'profiles_id' => $row['id'],
                    'name'        => $name,
                    'rights'      => 0,
                ]);
            }
        }

        // ProfileRight caches the list of possible rights.
        ProfileRight::cleanAllPossibleRights();

        return $first_install;
    }

    /**
     * On first install only, let the installing profile (normally Super-Admin) open the
     * configuration page. Business rights (Ship / Receive / …) are left for the admin to grant
     * deliberately. Skipped when installing from the CLI (no session).
     */
    private static function grantConfigRightToInstaller(): void
    {
        $profiles_id = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if ($profiles_id <= 0) {
            return;
        }

        $rights = READ | UPDATE;
        ProfileRight::updateProfileRights($profiles_id, [Config::$rightname => $rights]);
        $_SESSION['glpiactiveprofile'][Config::$rightname] = $rights;
    }
}
