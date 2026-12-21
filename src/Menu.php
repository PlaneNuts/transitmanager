<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use CommonGLPI;
use Session;

/**
 * Plugins > Transit menu entry (SPEC.md §8.10): Outgoing, Incoming, Configuration.
 */
class Menu extends CommonGLPI
{
    public static function getMenuName()
    {
        return __('Transit', 'transitmanager');
    }

    public static function getIcon()
    {
        return Shipment::getIcon();
    }

    public static function canView(): bool
    {
        return Shipment::canView() || Session::haveRight(Config::$rightname, READ);
    }

    public static function getIncomingUrl(bool $full = true): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return ($full ? $CFG_GLPI['root_doc'] : '') . '/plugins/transitmanager/front/incoming.php';
    }

    /**
     * Buttons in the page header (same pattern as the itemloans plugin): GLPI's sidebar shows
     * one entry per menu class, so the plugin's pages are reached from these buttons. Keys
     * other than GLPI's reserved ones (add, search, config...) are rendered as raw HTML by
     * templates/layout/parts/context_links.html.twig, hence the escaping here.
     *
     * @return array<string, string>
     */
    private static function getHeaderLinks(): array
    {
        $button = static fn(string $icon, string $label): string
            => "<i class='" . htmlescape($icon) . " me-1'></i>" . htmlescape($label);

        $links = [];
        if (Shipment::canViewOutgoing()) {
            $links[$button(Shipment::getIcon(), __('Outgoing shipments', 'transitmanager'))] = Shipment::getSearchURL(false);
        }
        if (Shipment::canViewIncoming()) {
            $links[$button('ti ti-package-import', __('Incoming shipments', 'transitmanager'))] = self::getIncomingUrl(false);
        }
        if (Shipment::canShip()) {
            $links[$button('ti ti-plus', __('Ship items', 'transitmanager'))] = Shipment::getFormURL(false) . '?ship=1';
        }
        if (Session::haveRight(Config::$rightname, READ)) {
            // Reserved key: GLPI renders it as its own "Setup" button.
            $links['config'] = Config::getConfigFormUrl(false);
        }
        return $links;
    }

    public static function getMenuContent()
    {
        if (!self::canView()) {
            return false;
        }

        $links   = self::getHeaderLinks();
        $options = [];

        // Options only give each page its breadcrumb; every page shows the same buttons.
        if (Shipment::canViewOutgoing()) {
            $options['outgoing'] = [
                'title' => __('Outgoing shipments', 'transitmanager'),
                'page'  => Shipment::getSearchURL(false),
                'icon'  => Shipment::getIcon(),
                'links' => $links,
            ];
        }
        if (Shipment::canViewIncoming()) {
            $options['incoming'] = [
                'title' => __('Incoming shipments', 'transitmanager'),
                'page'  => self::getIncomingUrl(false),
                'icon'  => 'ti ti-package-import',
                'links' => $links,
            ];
        }
        if (Session::haveRight(Config::$rightname, READ)) {
            $options['config'] = [
                'title' => __('Configuration'),
                'page'  => Config::getConfigFormUrl(false),
                'icon'  => Config::getIcon(),
                'links' => $links,
            ];
        }

        if ($options === []) {
            return false;
        }
        $first = reset($options);

        return [
            'title'   => self::getMenuName(),
            'page'    => $first['page'],
            'icon'    => self::getIcon(),
            'links'   => $links,
            'options' => $options,
        ];
    }
}
