# Changelog

## 0.3.0 (unreleased)

### Added
- P2: receive. Incoming shipments list (Plugins > Transit > *Incoming shipments*), receive panel
  on the shipment page: tick the items that arrived, set location, user, group and technician
  (values from the destination entity), confirm. GLPI's transfer moves the items with the
  configured transfer profile; the result is checked item by item.
- Partial receipt: unticked items become *missing* and stay locked in the source; they can be
  received later while the shipment is *partially received*.
- Receive right resolved from the database across all of a user's profiles (`RightResolver`);
  receivers see shipments addressed to them, with snapshot data only.

### Changed
- When the transfer profile moves connected items with their host (`keep_dc_*`), those items
  are mandatory on the ship form and must be received together with their host.
- Without a configured "received" status, received items get back the status they had before
  shipping (instead of keeping the in-transit status).
- The Outgoing list now requires a sender-side right (Read, Ship, Cancel any or View all).
- Navigation: Plugins now shows separate sidebar entries *Outgoing shipments*, *Incoming
  shipments* and *Transit configuration* (each only with the matching right). Before, GLPI showed
  a single *Transit* entry and Incoming shipments was not reachable from the menu.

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
