<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonDBTM;
use Computer;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Asset\AssetDefinitionManager;
use Monitor;
use NetworkEquipment;
use Peripheral;
use Phone;
use Printer;
use Session;
use State;
use Transfer;

/**
 * Plugin-wide configuration, stored as a single row (id = 1) in
 * glpi_plugin_transitmanager_configs. See SPEC.md §3.4.
 */
class Config extends CommonDBTM
{
    public static $rightname = 'plugin_transitmanager_config';

    public $dohistory = true;

    public const CONFIG_ID = 1;

    /** Core hardware itemtypes that may be shipped (SPEC §1, decision "item types"). */
    public const CORE_ITEMTYPES = [
        Computer::class,
        Monitor::class,
        NetworkEquipment::class,
        Peripheral::class,
        Phone::class,
        Printer::class,
    ];

    /** State fields: all must be 0 (= do not change) or a State visible in every entity. */
    public const STATE_FIELDS = ['states_id_in_transit', 'states_id_received', 'states_id_lost'];

    public const OVERDUE_DAYS_MIN = 1;
    public const OVERDUE_DAYS_MAX = 365;

    /** Scan lookup: built-in identifiers a scanned code is compared with (exact match). */
    public const LOOKUP_SERIAL      = 'serial';
    public const LOOKUP_OTHERSERIAL = 'otherserial';
    public const LOOKUP_IMMO_NUMBER = 'immo_number';
    public const LOOKUP_FIELDS      = [self::LOOKUP_SERIAL, self::LOOKUP_OTHERSERIAL, self::LOOKUP_IMMO_NUMBER];

    /** Fields plugin container and field names: plain identifiers only (used to build a table name). */
    public const IDENTIFIER_PATTERN = '/^[a-z0-9_]{1,64}$/';

    /** Allowed destinations. */
    public const DESTINATION_TOP_LEVEL = 'top_level';
    public const DESTINATION_ANY       = 'any';

    /** Default values, also used by the installer to create the row. */
    public static function getDefaults(): array
    {
        return [
            'id'                        => self::CONFIG_ID,
            'itemtypes'                 => json_encode(self::CORE_ITEMTYPES),
            'transfers_id'              => 0,
            'states_id_in_transit'      => 0,
            'states_id_received'        => 0,
            'states_id_lost'            => 0,
            'overdue_days'              => 14,
            'allow_inventory_updates'   => 1,
            'require_item_update_right' => 0,
            'lookup_fields'             => json_encode(self::LOOKUP_FIELDS),
            'use_fields_lookup'         => 1,
            'fields_container'          => 'legacyinventoryids',
            'fields_field'              => 'legacyidfield',
            'destination_mode'          => self::DESTINATION_TOP_LEVEL,
        ];
    }

    /**
     * @return array<string, string> built-in lookup field => label
     */
    public static function getLookupFieldChoices(): array
    {
        return [
            self::LOOKUP_SERIAL      => __('Serial number'),
            self::LOOKUP_OTHERSERIAL => __('Inventory number'),
            self::LOOKUP_IMMO_NUMBER => __('Immobilization number'),
        ];
    }

    /**
     * @return string[] enabled built-in lookup fields
     */
    public function getLookupFields(): array
    {
        $fields = json_decode((string) ($this->fields['lookup_fields'] ?? ''), true);
        return is_array($fields) ? array_values(array_intersect($fields, self::LOOKUP_FIELDS)) : self::LOOKUP_FIELDS;
    }

    /**
     * Fields plugin identifier used by the scan lookup, or null when off.
     *
     * @return array{container: string, field: string}|null
     */
    public function getFieldsLookup(): ?array
    {
        $container = (string) ($this->fields['fields_container'] ?? '');
        $field     = (string) ($this->fields['fields_field'] ?? '');
        if (
            (int) ($this->fields['use_fields_lookup'] ?? 0) !== 1
            || !preg_match(self::IDENTIFIER_PATTERN, $container)
            || !preg_match(self::IDENTIFIER_PATTERN, $field)
        ) {
            return null;
        }
        return ['container' => $container, 'field' => $field];
    }

    /**
     * @return array<string, string>
     */
    public static function getDestinationModeChoices(): array
    {
        return [
            self::DESTINATION_TOP_LEVEL => __('Top-level entities only (direct children of the root entity)', 'transitmanager'),
            self::DESTINATION_ANY       => __('Any entity', 'transitmanager'),
        ];
    }

    public function getDestinationMode(): string
    {
        $mode = (string) ($this->fields['destination_mode'] ?? '');
        return isset(self::getDestinationModeChoices()[$mode]) ? $mode : self::DESTINATION_TOP_LEVEL;
    }

    public static function getTypeName($nb = 0)
    {
        return __('Transit manager configuration', 'transitmanager');
    }

    public static function getIcon()
    {
        return 'ti ti-settings';
    }

    /**
     * Only READ and UPDATE make sense for a single-row configuration.
     */
    public function getRights($interface = 'central')
    {
        return [
            READ   => __('Read'),
            UPDATE => __('Update'),
        ];
    }

    /**
     * Load the configuration row. Returns defaults (not persisted) if the row is missing,
     * which only happens if the installer did not run.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            $config = new self();
            if (!$config->getFromDB(self::CONFIG_ID)) {
                $config->fields = self::getDefaults();
            }
            self::$instance = $config;
        }
        return self::$instance;
    }

    /** Per-request cache: the lock hooks read the configuration on every asset update. */
    private static ?self $instance = null;

    public function post_updateItem($history = true)
    {
        self::$instance = null;
        parent::post_updateItem($history);
    }

    /**
     * Itemtypes an admin is allowed to enable: core hardware plus active GLPI 11 custom
     * asset definitions, restricted to what GLPI's Transfer knows how to move.
     *
     * @return array<class-string<CommonDBTM>, string> class => label
     */
    public static function getAllowedItemtypes(): array
    {
        $candidates = self::CORE_ITEMTYPES;

        // ⚠11: custom assets are generated classes (Glpi\CustomAsset\*), see SPEC §11.1.
        foreach (AssetDefinitionManager::getInstance()->getDefinitions(true) as $definition) {
            $candidates[] = $definition->getAssetClassName();
        }

        $transferable = (new Transfer())->getItemtypes();

        $allowed = [];
        foreach ($candidates as $itemtype) {
            if (in_array($itemtype, $transferable, true) && is_a($itemtype, CommonDBTM::class, true)) {
                $allowed[$itemtype] = $itemtype::getTypeName(1);
            }
        }
        return $allowed;
    }

    /**
     * Configured itemtypes that are still allowed (a custom asset definition may have been
     * deactivated since the configuration was saved).
     *
     * @return class-string<CommonDBTM>[]
     */
    public function getItemtypes(): array
    {
        $configured = json_decode((string) ($this->fields['itemtypes'] ?? '[]'), true);
        if (!is_array($configured)) {
            return [];
        }
        return array_values(array_intersect($configured, array_keys(self::getAllowedItemtypes())));
    }

    /**
     * Configured itemtypes for plugin_init: reads the stored list only. It must not call
     * getAllowedItemtypes(), because plugin init runs before GLPI boots the custom asset
     * definitions (Kernel listener order: InitializePlugins 110, CustomObjectsBoot 100).
     * The custom asset autoloader is registered earlier (160), so class_exists() works.
     *
     * @return class-string<CommonDBTM>[]
     */
    public static function getItemtypesForInit(): array
    {
        $configured = json_decode((string) (self::getInstance()->fields['itemtypes'] ?? '[]'), true);
        if (!is_array($configured)) {
            $configured = [];
        }
        // Also every type that still has items in transit: removing a type from the
        // configuration (or deactivating a custom asset definition) must not silently unlock
        // items that are already shipped (P6 hardening).
        $itemtypes = array_unique(array_merge($configured, TransitLock::getLockedItemtypes()));
        return array_values(array_filter(
            $itemtypes,
            static fn($itemtype) => is_string($itemtype) && class_exists($itemtype) && is_a($itemtype, CommonDBTM::class, true)
        ));
    }

    /**
     * Shipping is refused until a transfer profile is configured (SPEC §3.4).
     */
    public function isReadyForShipping(): bool
    {
        return $this->getTransferProfile() !== null;
    }

    /**
     * The glpi_transfers profile used when a shipment is received, or null if none is set.
     */
    public function getTransferProfile(): ?Transfer
    {
        $transfers_id = (int) ($this->fields['transfers_id'] ?? 0);
        $transfer     = new Transfer();
        return $transfers_id > 0 && $transfer->getFromDB($transfers_id) ? $transfer : null;
    }

    /**
     * Peripheral types the transfer profile moves together with their host ("keep" for
     * direct connections, Transfer::simulateDirectConnections()). A host can only be shipped
     * and received together with its connected items of these types.
     *
     * @return class-string<CommonDBTM>[]
     */
    public function getConnectedTypesMovedWithHost(): array
    {
        $transfer = $this->getTransferProfile();
        if ($transfer === null) {
            return [];
        }
        $options = [
            Monitor::class    => 'keep_dc_monitor',
            Peripheral::class => 'keep_dc_peripheral',
            Phone::class      => 'keep_dc_phone',
            Printer::class    => 'keep_dc_printer',
        ];
        return array_keys(array_filter(
            $options,
            static fn(string $field) => (int) ($transfer->fields[$field] ?? 0) === 1
        ));
    }

    /**
     * Set when the last add/update input was rejected. Needed because CommonDBTM::update()
     * still returns true when prepareInputForUpdate() returns false (SPEC.md F7).
     */
    private bool $validation_failed = false;

    public function prepareInputForAdd($input)
    {
        return $this->validateInput($input);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validateInput($input);
    }

    public function hasValidationFailed(): bool
    {
        return $this->validation_failed;
    }

    /**
     * Server-side validation of every configurable field. Only known keys are kept.
     *
     * @return array|false
     */
    private function validateInput(array $input): array|false
    {
        $clean = [];
        $valid = true;

        if (isset($input['id'])) {
            $clean['id'] = (int) $input['id'];
        }

        if (array_key_exists('itemtypes', $input)) {
            $requested = $input['itemtypes'];
            if (is_string($requested)) {
                $decoded   = json_decode($requested, true);
                $requested = is_array($decoded) ? $decoded : [];
            }
            // Dropdown::showFromArray(multiple) posts an empty string when nothing is selected.
            $requested = array_values(array_filter(
                is_array($requested) ? $requested : [],
                static fn($value) => is_string($value) && $value !== ''
            ));

            $allowed  = array_keys(self::getAllowedItemtypes());
            $rejected = array_diff($requested, $allowed);
            if ($rejected !== []) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('These item types cannot be shipped: %s', 'transitmanager'),
                        implode(', ', $rejected)
                    )),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean['itemtypes'] = json_encode(array_values(array_intersect($requested, $allowed)));
        }

        if (array_key_exists('transfers_id', $input)) {
            $transfers_id = (int) $input['transfers_id'];
            if ($transfers_id < 0 || ($transfers_id > 0 && !(new Transfer())->getFromDB($transfers_id))) {
                Session::addMessageAfterRedirect(
                    __s('The selected transfer profile does not exist.', 'transitmanager'),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean['transfers_id'] = max(0, $transfers_id);
        }

        foreach (self::STATE_FIELDS as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $states_id = (int) $input[$field];
            if ($states_id > 0 && !self::isStateUsableEverywhere($states_id)) {
                Session::addMessageAfterRedirect(
                    __s('Statuses must be defined in the root entity and be visible in child entities.', 'transitmanager'),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean[$field] = max(0, $states_id);
        }

        if (array_key_exists('overdue_days', $input)) {
            $days = (int) $input['overdue_days'];
            if ($days < self::OVERDUE_DAYS_MIN || $days > self::OVERDUE_DAYS_MAX) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(
                        __('Overdue delay must be between %1$d and %2$d days.', 'transitmanager'),
                        self::OVERDUE_DAYS_MIN,
                        self::OVERDUE_DAYS_MAX
                    )),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean['overdue_days'] = $days;
        }

        if (array_key_exists('lookup_fields', $input)) {
            $requested = is_array($input['lookup_fields']) ? $input['lookup_fields'] : [];
            $clean['lookup_fields'] = json_encode(array_values(array_intersect(self::LOOKUP_FIELDS, $requested)));
        }

        foreach (['fields_container', 'fields_field'] as $name) {
            if (!array_key_exists($name, $input)) {
                continue;
            }
            $value = strtolower(trim((string) $input[$name]));
            if ($value !== '' && !preg_match(self::IDENTIFIER_PATTERN, $value)) {
                Session::addMessageAfterRedirect(
                    __s('Fields plugin container and field names may only contain lowercase letters, digits and underscores.', 'transitmanager'),
                    false,
                    ERROR
                );
                $valid = false;
            }
            $clean[$name] = $value;
        }

        if (array_key_exists('destination_mode', $input)) {
            $mode = (string) $input['destination_mode'];
            if (!isset(self::getDestinationModeChoices()[$mode])) {
                $valid = false;
            }
            $clean['destination_mode'] = $mode;
        }

        foreach (['allow_inventory_updates', 'require_item_update_right', 'use_fields_lookup'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $clean[$flag] = (int) (bool) $input[$flag];
            }
        }

        $this->validation_failed = !$valid;
        return $valid ? $clean : false;
    }

    /**
     * The in-transit / received / lost statuses are applied to assets of any entity, so the
     * State must live in the root entity and be recursive.
     */
    private static function isStateUsableEverywhere(int $states_id): bool
    {
        $state = new State();
        return $state->getFromDB($states_id)
            && (int) $state->fields['entities_id'] === 0
            && (int) $state->fields['is_recursive'] === 1;
    }

    /**
     * Render the configuration form (front/config.form.php).
     */
    public function showConfigForm(): void
    {
        $allowed = self::getAllowedItemtypes();

        TemplateRenderer::getInstance()->display('@transitmanager/config.html.twig', [
            'item'               => $this,
            'can_edit'           => self::canUpdate(),
            'allowed_itemtypes'  => $allowed,
            'itemtypes'          => $this->getItemtypes(),
            'ready_for_shipping' => $this->isReadyForShipping(),
            'overdue_days_min'   => self::OVERDUE_DAYS_MIN,
            'overdue_days_max'   => self::OVERDUE_DAYS_MAX,
            'lookup_choices'     => self::getLookupFieldChoices(),
            'lookup_fields'      => $this->getLookupFields(),
            'destination_modes'  => self::getDestinationModeChoices(),
            'destination_mode'   => $this->getDestinationMode(),
            'form_url'           => self::getConfigFormUrl(),
        ]);
    }

    public static function getConfigFormUrl(bool $full = true): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $path = '/plugins/transitmanager/front/config.form.php';
        return $full ? $CFG_GLPI['root_doc'] . $path : $path;
    }
}
