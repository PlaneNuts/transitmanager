# Changelog

## 0.4.0 (unreleased)

### Added
- P3: refuse, resolve and re-ship.
  - Receivers can refuse items, with a required reason. Refused items stay locked with the
    sender until the sender acknowledges the return.
  - Senders (the original sender, Ship holders of the source entity, or Cancel any) can, per
    item: acknowledge a return, cancel an item, mark it lost (configured "lost" status), or
    re-ship a missing item in a new shipment.
  - Server-side transition table (`Workflow`): every line action is checked against the line's
    current status, read under a claim on the shipment, so concurrent actions can't interleave.
  - Shipments close by themselves once every item is settled; *cancelled* when every item was
    cancelled.
- Line details on the shipment page: who changed the status, when, why, and the shipment a
  re-shipped item went out in.
- One *Shipments* list for incoming and outgoing shipments, with filters (direction, status,
  entity, text, overdue), sortable columns and paging. It replaces the *Outgoing shipments*
  (GLPI search) and *Incoming shipments* pages and their two sidebar entries; the old Incoming
  URL redirects to the list filtered on incoming.

### Changed
- Schema: `status_reason`, `users_id_status`, `date_status` and `reshipped_to` on shipment lines
  (added by the upgrade).
- Receive re-reads the shipment's lines after claiming it, and stops if a ticked item changed in
  the meantime (for example cancelled by the sender).
- Cancelling a whole shipment also returns any refused items.
- A re-shipped item keeps the status it had before its first shipment, so a later cancel or
  return restores that one.
- Shipment status labels: *Being processed* (was *Being received*), *Refused, awaiting return*.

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
