# Changelog

## 1.0.0 (2026-12-21)

First release. Ship GLPI assets from one entity to another without rights in the destination:
items stay locked in transit until a user with the Receive right in the destination confirms
receipt, and only then move, through GLPI's own transfer with an administrator-chosen transfer
profile. No user permissions change.

Everything below 1.0.0 was developed and tested in phases on a staging server; those versions
were never released separately. In short, 1.0.0 includes:
- shipping from the asset's Transit tab, bulk action, or by scanning barcodes, from the working
  entity and its sub-entities, one shipment per source entity, top-level destinations
  (configurable);
- asset lock while in transit (edits, deletion, transfers, connections), inventory-safe;
- receipt with location, user, group and technician, partial receipt, late receipt;
- refuse with reason, acknowledge return, cancel (whole shipment or items), mark lost, re-ship;
- one Shipments list for incoming and outgoing shipments, with filters;
- email notifications for eight events, and an hourly automatic action for overdue reminders;
- attachments served to everyone who can view the shipment;
- full history on shipments and assets, plus `files/_log/transitmanager.log`.

### Security (P6 review)
- Receiving is refused when a computer being received has a connected item that the transfer
  profile would move along but that is not part of the receipt (for example a monitor connected
  after shipping). Before, such an item moved with its host without being shipped or recorded.
- Connecting or disconnecting monitors, phones, printers and peripherals is blocked while either
  end is in transit (GLPI's transfer itself may still change them during a receipt).
- Shipping never reveals anything about an item outside the user's entities: such an item is
  reported as "not found", without its name or state; the scan lookup also skips item types the
  user can't read.
- GLPI's own search engine lists no shipments to users without a sender-side right (receivers
  use the Shipments list, which shows them only what is addressed to them).
- The original sender keeps authority over a shipment (cancel, resolve) only while they still
  hold the Ship right.
- Receipt line updates are conditional on the status read under the claim, so a receipt still
  running when the automatic action releases a stuck claim can't overwrite another one.
- Lock hooks stay registered for every item type that still has items in transit, even if that
  type is removed from the configuration or its custom asset definition is deactivated.

### Added
- Translation template `locales/transitmanager.pot` and its generator `tools/extract_pot.php`.
- Plugin metadata: homepage, `csp_compliant` (the plugin's pages use no inline scripts).

### Changed
- README is self-contained: known caveats, deliberate differences from GLPI's usual rules, and
  what to re-test after a GLPI upgrade.

## Development versions

### 0.7.0 (development, not released)

#### Added
- P5: attachments. The ship form has an upload field (packing list, delivery note, photos…).
  Files become GLPI documents in the source entity, linked to the shipment (to every shipment
  when one Ship click creates several). The shipment page lists them.
- Download endpoint `front/document.send.php?shipments_id=…&documents_id=…`: anyone who can
  view the shipment can download its attachments, including receivers without rights in the
  source entity; a document of another shipment (or any other document) is refused. Every
  download is written to `files/_log/transitmanager.log`.

#### Changed
- Uninstall removes the links between documents and shipments (the documents stay in GLPI).

### 0.6.0 (development, not released)

#### Added
- P4: email notifications through GLPI's notification framework (Setup > Notifications), with
  default notifications and English templates installed for eight events:

  | Event | Default recipients |
  |---|---|
  | Items shipped | Receivers of the destination, sender |
  | Shipment or items cancelled (whole shipment or single items) | Receivers, sender |
  | Shipment received / partially received | Sender, Ship holders of the source |
  | Items refused | Sender |
  | Return of refused items acknowledged | Receivers |
  | Items marked lost | Receivers, Cancel-any supervisors |
  | Shipment overdue | Receivers, sender, supervisors |

  Recipient types *Sender*, *Users with Receive for the destination*, *Users with Ship for the
  source* and *Users with Cancel any* are resolved from the database across all profiles, like
  the Receive right, so receivers get mail even without any right in the source entity.
  Templates only use shipment data and item snapshots.
- Automatic action *TransitOverdue* (hourly): flags overdue shipments (past the expected date,
  or the configured number of days after shipping), sends one reminder per day while they stay
  overdue, clears the flag when they no longer are, and releases shipments stuck in *Being
  processed* for more than 15 minutes.

#### Changed
- Install is idempotent for notifications: templates are matched by name, notifications by
  event, and existing ones (possibly edited by an administrator) are never touched. Uninstall
  removes them, their queued mails and the automatic action.

### 0.5.0 (development, not released)

#### Added
- Scan to ship: the ship form (*Shipments* > *Ship to another entity*) opens with a scan field.
  Each scanned code is looked up as you go; found items are added to the list, several matches
  are offered as choices, and problems are shown under the field, which keeps the focus.
- Configurable scan matching (configuration > *Scanning*): serial number, inventory number and
  immobilization number (all on by default), plus an optional Fields plugin field (default
  container `legacyinventoryids`, field `legacyidfield`, as in Item Loans; skipped for item types
  without that container).
- One Ship click can create several shipments: items from different entities (for example the
  departments of one office) give one shipment per source entity, all with the same destination
  and details. Either all are created or none.
- Allowed destinations setting (configuration > *Destinations*): top-level entities only (direct
  children of the root entity, the default) or any entity. With top-level only, the office the
  items are in is never offered.

#### Changed
- Ship scope: you can ship items of the entity you are working in **and all its sub-entities**
  your profile covers, without selecting "+" (sub-entities) in the entity selector. The same
  scope applies to the Transit tab, the bulk action, the outgoing side of the Shipments list and
  sender-side actions (cancel, resolve).
- The scan lookup only ever searches inside that scope, using the entity tree. Unlike the Item
  Loans lookup it is based on, an entity whose name starts like another one's no longer matches
  the other one, items outside your entities are never listed, and deleted items and templates
  are ignored.
- A connected item that the transfer profile moves with its host must be in the host's entity
  (it has to travel in the same shipment).
- Schema: `lookup_fields`, `use_fields_lookup`, `fields_container`, `fields_field`,
  `destination_mode` in the configuration (added by the upgrade).

### 0.4.0 (development, not released)

#### Added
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

#### Changed
- Schema: `status_reason`, `users_id_status`, `date_status` and `reshipped_to` on shipment lines
  (added by the upgrade).
- Receive re-reads the shipment's lines after claiming it, and stops if a ticked item changed in
  the meantime (for example cancelled by the sender).
- Cancelling a whole shipment also returns any refused items.
- A re-shipped item keeps the status it had before its first shipment, so a later cancel or
  return restores that one.
- Shipment status labels: *Being processed* (was *Being received*), *Refused, awaiting return*.

### 0.3.0 (development, not released)

#### Added
- P2: receive. Incoming shipments list (Plugins > Transit > *Incoming shipments*), receive panel
  on the shipment page: tick the items that arrived, set location, user, group and technician
  (values from the destination entity), confirm. GLPI's transfer moves the items with the
  configured transfer profile; the result is checked item by item.
- Partial receipt: unticked items become *missing* and stay locked in the source; they can be
  received later while the shipment is *partially received*.
- Receive right resolved from the database across all of a user's profiles (`RightResolver`);
  receivers see shipments addressed to them, with snapshot data only.

#### Changed
- When the transfer profile moves connected items with their host (`keep_dc_*`), those items
  are mandatory on the ship form and must be received together with their host.
- Without a configured "received" status, received items get back the status they had before
  shipping (instead of keeping the in-transit status).
- The Outgoing list now requires a sender-side right (Read, Ship, Cancel any or View all).
- Navigation: Plugins now shows separate sidebar entries *Outgoing shipments*, *Incoming
  shipments* and *Transit configuration* (each only with the matching right). Before, GLPI showed
  a single *Transit* entry and Incoming shipments was not reachable from the menu.

### 0.2.0 (development, not released)

#### Added
- P1: ship assets to another entity (asset tab and bulk action), connected peripherals offered
  pre-ticked, configurable in-transit status, outgoing shipments list, shipment page, cancel.
- Asset lock while in transit: edits, deletion and transfers are blocked (transfers roll back
  completely); inventory may update hardware data only.
- CSP-safe confirmation dialogs (`public/js/transitmanager.js`).

#### Changed
- Schema: `applied_states_id` on shipment lines (added by the upgrade).

### 0.1.0

#### Added
- P0 skeleton: plugin registration (GLPI 11.0.x), install / uninstall, database schema
  (shipments, shipment lines, locks, configuration), plugin rights with a Profile tab,
  configuration page and Plugins > Transit menu entry.
