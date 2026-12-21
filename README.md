# Transit manager (GLPI plugin)

Ship assets from your entity to another entity, even one where you have no rights.
The items stay **in transit**: locked, still in your entity. A user with the **Receive**
right in the destination entity then confirms receipt, and only at that point does GLPI's own
transfer logic move them. Nobody's permissions change.

The design specification (`SPEC.md`, referenced by section in comments) is kept outside this repository.

- GLPI 11.0.x (tested target: 11.0.14), PHP 8.2+
- Status: **1.0.0**: ship, scan, receive, refuse, resolve, notifications, overdue reminders,
  attachments, audit.

## Install

Copy the folder to `glpi/plugins/transitmanager`, then:

```sh
php bin/console plugin:install transitmanager --username=<admin login>
php bin/console plugin:activate transitmanager
```

or use Setup > Plugins.

On first install, the installing profile gets the plugin's *Configuration* right (when installed
from the web UI; from the CLI no profile is changed). Grant everything else under
Administration > Profiles > *Transit manager*.

Reinstalling or upgrading **keeps** existing rights grants and configuration.
Uninstalling removes the plugin's tables, rights and history rows.

## Rights

| Right | Meaning |
|---|---|
| Shipments: Read | See shipments of my entities |
| Shipments: Ship | Ship assets from my entities; cancel shipments of my entities |
| Shipments: Receive | Receive or refuse shipments addressed to entities this profile covers |
| Shipments: Cancel any | Supervisor: cancel or resolve any shipment touching my entities |
| Shipments: View all | Audit: every shipment whose source or destination is in my entities |
| Configuration: Read / Update | Plugin configuration page |

**Receive** is evaluated on *every* profile the user holds for the destination entity (or a
recursive parent), not only on the active profile. This is deliberate; see *Known caveats*.

## Configuration (Setup > Plugins > Transit manager, or Plugins > Transit configuration)

- **Item types that can be shipped**: core hardware and active custom asset definitions.
- **Transfer profile**: the Administration > Transfer profile applied on receipt. It decides
  what happens to linked tickets, contracts, documents, software and connections. **Shipping is
  disabled until one is selected.**
- **Statuses** for in transit, received and lost. They must belong to the root entity and be
  visible in child entities.
- **Overdue after (days)**: used when a shipment has no expected date.
- **Allow inventory updates while in transit**: hardware data only. The entity, status,
  location and assignment never change.
- **Require update right on the item to ship it**: off by default, as requested. Turning it on
  is recommended (see *Known caveats*).
- **Destinations**: top-level entities only (default) or any entity.
- **Scanning**: which identifiers a scanned code matches (serial, inventory, immobilization
  number), and an optional Fields plugin container and field (default `legacyinventoryids` /
  `legacyidfield`; the table looked up is `glpi_plugin_fields_<itemtype><container>`).

## Using it

- **Scan to ship:** *Shipments* > *Ship to another entity*, scan each item (serial, inventory
  or immobilization number, or the configured Fields plugin field), pick the destination, *Ship*.
  You can scan items of the entity you are working in and all its sub-entities your profile
  covers (no need for "+" in the entity selector). Items from several entities (for example the
  departments of an office) become one shipment per entity, all to the same destination.
- **Destinations:** by default only top-level entities (offices directly under the root), never
  the office the items are already in. Configurable.
- **Ship one asset:** open the asset, *Transit* tab, *Ship to another entity*.
- **Ship several:** select them in an asset list, bulk action *Ship to another entity*.
  Peripherals connected to a shipped computer are offered pre-ticked.
- **Navigation:** under Plugins, *Shipments* and *Transit configuration* (each shown only with
  the matching right). *Add* (or *Ship to another entity* on the list) opens the ship form.
- **Follow shipments:** *Shipments* lists incoming and outgoing shipments in one table. Filter
  by direction, status (open by default), entity on either side, text (reference, carrier,
  tracking) and overdue; sort by reference, status, shipped or expected date. Each row is marked
  *Out*, *In*, or both.
- **Cancel:** open the shipment. The sender, anyone with *Ship* in the source entity, or a
  *Cancel any* supervisor can cancel. Items get their previous status back.
- **Receive:** *Shipments* (direction *Incoming*), open the shipment, tick what arrived,
  optionally set location, user, group and technician, then *Confirm receipt*. Ticked items are
  transferred to your entity with the configured transfer profile. Unticked items are marked
  *missing*, stay locked with the sender, and can still be received later.
- **Connected items:** if the transfer profile moves monitors, peripherals, phones or printers
  with their computer, those connected items must be shipped and received together with it.
- **Refuse (receiver):** on the shipment, *Refuse items*, tick them and give a reason. Refused
  items are not transferred; they stay locked with the sender until the sender acknowledges the
  return.
- **Resolve (sender):** on the shipment, *Resolve items*:
  - *Acknowledge return*: a refused item is back. Previous status restored, unlocked.
  - *Cancel items*: take single items out of the shipment. Previous status restored, unlocked.
  - *Mark lost*: the configured "lost" status is set (or, without one, the previous status is
    restored), and the item is unlocked, still in your entity.
  - *Re-ship…*: send missing items again. Opens the ship form with them (and the old destination
    preselected); the old lines become *Re-shipped* and link to the new shipment.
- A shipment closes by itself once every item is settled (received, cancelled, lost, returned
  or re-shipped).

While in transit an asset cannot be edited, deleted or transferred (including through core
transfers, the API and bulk actions). Inventory can still update hardware data, but never its
entity, status, location or assignment. Blocked attempts are written to the asset's history and
to `files/_log/transitmanager.log`.

## Attachments and audit

- **Attachments:** add files on the ship form. They are listed on the shipment page and can be
  downloaded by everyone who can view the shipment, receivers included. Files are stored as GLPI
  documents in the source entity; GLPI's own document download still follows GLPI's rights.
- **Audit trail:** the shipment's *Historical* tab records every step with user and date
  (shipped, received, refused, cancelled, lost, returned, re-shipped, overdue, attachments).
  Each asset's history records ship, receive, refuse, cancel, lost and return, plus blocked
  edits while in transit. Blocked edits and transfers, failed actions and attachment downloads
  are also written to `files/_log/transitmanager.log`.

## Notifications

Installed active, in English, under Setup > Notifications (type *Shipment*). Edit the templates
or recipients there; reinstalling never overwrites them. Mail goes out only if GLPI
notifications and email followups are enabled (Setup > Notifications).

| Event | Default recipients |
|---|---|
| Items shipped | Receivers of the destination, sender |
| Shipment or items cancelled | Receivers, sender |
| Shipment received / partially received | Sender, Ship holders of the source |
| Items refused | Sender |
| Return of refused items acknowledged | Receivers |
| Items marked lost | Receivers, Cancel-any supervisors |
| Shipment overdue (daily) | Receivers, sender, supervisors |

The automatic action **TransitOverdue** (Setup > Automatic actions) runs hourly. It flags
overdue shipments, sends at most one reminder per shipment per day, and releases shipments stuck
in *Being processed*. Like every GLPI automatic action it needs GLPI's cron (or the internal
mode) to be running.

## Known caveats

**How the lock works, and its limits**
- The lock is enforced by plugin hooks on each shippable item type. It covers every path that
  goes through GLPI's item layer: forms, bulk actions, both APIs, core transfers and inventory.
  It does not cover direct SQL or direct database edits.
- Direct connections (monitor, phone, printer, peripheral to a computer) can't be changed while
  either end is in transit, because GLPI's transfer moves connected items with their host. Other
  sub-objects are not locked: components, network ports, disks, software installations,
  financial information, contracts and documents are separate item types. An inventory run that
  tries to connect a device to an item in transit is refused and logged.
- **If the plugin is disabled or uninstalled while shipments are open, the items are no longer
  locked.** Re-enabling it restores the locks (they are stored in the database).
- A blocked edit still makes GLPI's form show "Item updated" next to the plugin's warning,
  and webhooks may receive an empty `update`: GLPI reports success even when a plugin vetoes the
  change. Core's transfer page also prints "Operation successful" after a refused, rolled-back
  transfer; the plugin's message explains the refusal.
- Removing an item type from the configuration, or deactivating a custom asset definition,
  does not unlock items of that type that are already in transit. A custom asset definition
  created or activated while users are logged in is picked up from their next page load.

**Deliberate differences from GLPI's usual rules** (each one was decided for this plugin)
- Receivers trigger a transfer they could not run in core (no `transfer` right, no rights in the
  source entity). They can only move the locked items of that shipment, to its fixed
  destination, with the administrator's fixed transfer profile, and everything is logged. The
  transfer profile decides what linked data (tickets, contracts, documents…) moves along:
  choose it carefully.
- The Receive right is read from **all** of a user's profiles, not only the active one. A user
  whose active profile is Self-Service can still receive through another profile they hold.
- Shipping needs the plugin's Ship right and READ on the item type, not UPDATE on the item,
  unless *Require update right on the item to ship it* is turned on (recommended).
- Senders see the names of possible destination entities, even ones they have no access to.
- Shipping covers the active entity and all its sub-entities the profile covers, even without
  "+" in the entity selector.
- Attachments are served by the plugin to everyone who can view the shipment, bypassing GLPI's
  Document right; only the shipment's own documents are served, and downloads are logged.
  Uploading them doesn't require GLPI's Document right either (as with ticket attachments).
- After a receipt, notifications switched off by GLPI's transfer code are switched back on for
  the rest of the request, so the receipt mail is sent.

**GLPI version**
- Requires GLPI 11.0.x. Several GLPI internals the plugin depends on (transfer error handling,
  notifications disabled by transfers, hook matching by exact item type, update veto) are not
  public API: re-test receiving, cancelling a core transfer of an item in transit, and the
  receipt notification after each GLPI upgrade.
- Scan lookup on a Fields plugin container assumes the Fields plugin's table naming
  `glpi_plugin_fields_<itemtype><container>` (for custom assets, the class name without
  namespace separators). Item types without that table are skipped.

## Translations

`locales/transitmanager.pot` is the translation template, generated with
`php tools/extract_pot.php` (no gettext tools needed). Create `locales/<lang>.po` from it with a
PO editor and compile it to `locales/<lang>.mo`.
