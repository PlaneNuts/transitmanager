# Changelog

## 0.2.0 (unreleased)

### Added
- P1: ship assets to another entity (asset tab and bulk action), connected peripherals offered
  pre-ticked, configurable in-transit status, outgoing shipments list, shipment page, cancel.
- Asset lock while in transit: edits, deletion and transfers are blocked (transfers roll back
  completely); inventory may update hardware data only.
- CSP-safe confirmation dialogs (`public/js/transitmanager.js`).

### Changed
- Schema: `applied_states_id` on shipment lines (added by the upgrade).

## 0.1.0

### Added
- P0 skeleton: plugin registration (GLPI 11.0.x), install / uninstall, database schema
  (shipments, shipment lines, locks, configuration), plugin rights with a Profile tab,
  configuration page and Plugins > Transit menu entry.
