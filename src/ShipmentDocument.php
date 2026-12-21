<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

use Document;
use Document_Item;
use Session;
use Throwable;
use Toolbox;

/**
 * Shipment attachments (SPEC.md §3.5, §8.7).
 *
 * Files are GLPI Documents linked to the shipment with Document_Item, in the source entity.
 * They are served only by front/document.send.php, which checks the shipment view rule
 * (§4.4) instead of core's Document right: receivers usually can't see the source entity,
 * so core's own download (front/document.send.php of GLPI) refuses them (⚠BP f). Documents
 * are never linked to the assets.
 */
final class ShipmentDocument
{
    /**
     * Attach the files uploaded on the ship form (GLPI upload field: _filename[], _prefix_filename[],
     * _tag_filename[], already in GLPI's temporary directory). With several shipments (one per
     * source entity) the Documents are created once, on the first one, and linked to the others.
     * Runs after the shipments are committed: an upload problem never cancels a shipment.
     *
     * @param Shipment[] $shipments
     * @param array<string, mixed> $posted
     * @return string|null warning to show, or null
     */
    public static function attachUploads(array $shipments, array $posted): ?string
    {
        $files = array_values(array_filter(
            is_array($posted['_filename'] ?? null) ? $posted['_filename'] : [],
            static fn($file) => is_string($file) && $file !== ''
        ));
        if ($files === [] || $shipments === []) {
            return null;
        }

        $first = reset($shipments);
        $input = [
            '_filename'        => $files,
            '_prefix_filename' => is_array($posted['_prefix_filename'] ?? null) ? array_values($posted['_prefix_filename']) : [],
            '_tag_filename'    => is_array($posted['_tag_filename'] ?? null) ? array_values($posted['_tag_filename']) : [],
        ];

        try {
            // addFiles() reads the prefixes from the object's input.
            $first->input = $input;
            $first->addFiles($input);
        } catch (Throwable $e) {
            Toolbox::logInFile('transitmanager', sprintf(
                "[attachments failed] %s: %s\n",
                $first->fields['name'],
                $e->getMessage()
            ));
        }

        $documents = self::getForShipment($first->getID());
        if (count($documents) < count($files)) {
            $warning = __('Some attachments could not be saved (file type or size not allowed?). The shipment was created.', 'transitmanager');
        }

        foreach ($shipments as $shipment) {
            if ($shipment->getID() !== $first->getID()) {
                foreach ($documents as $document) {
                    $link = new Document_Item();
                    $link->add([
                        'documents_id' => $document['id'],
                        'itemtype'     => Shipment::class,
                        'items_id'     => $shipment->getID(),
                    ]);
                }
            }
        }

        return $warning ?? null;
    }

    /**
     * Documents linked to a shipment, not in the trashbin.
     *
     * @return array<int, array{id: int, name: string, filename: string, mime: string, date: string|null, user: string}>
     */
    public static function getForShipment(int $shipments_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $documents = Document::getTable();
        $links     = Document_Item::getTable();
        $result    = [];
        foreach (
            $DB->request([
                'SELECT'     => ["$documents.id", "$documents.name", "$documents.filename", "$documents.mime", "$links.date_creation", "$links.users_id"],
                'FROM'       => $links,
                'INNER JOIN' => [
                    $documents => ['ON' => [$links => 'documents_id', $documents => 'id']],
                ],
                'WHERE'      => [
                    "$links.itemtype"       => Shipment::class,
                    "$links.items_id"       => $shipments_id,
                    "$documents.is_deleted" => 0,
                ],
                'ORDER'      => "$documents.id",
            ]) as $row
        ) {
            $result[] = [
                'id'       => (int) $row['id'],
                'name'     => (string) $row['name'],
                'filename' => (string) $row['filename'],
                'mime'     => (string) $row['mime'],
                'date'     => $row['date_creation'],
                'user'     => (int) $row['users_id'] > 0 ? getUserName((int) $row['users_id']) : '',
                'url'      => self::getDownloadUrl($shipments_id, (int) $row['id']),
            ];
        }
        return $result;
    }

    public static function isLinked(int $shipments_id, int $documents_id): bool
    {
        return countElementsInTable(Document_Item::getTable(), [
            'documents_id' => $documents_id,
            'itemtype'     => Shipment::class,
            'items_id'     => $shipments_id,
        ]) > 0;
    }

    public static function getDownloadUrl(int $shipments_id, int $documents_id, bool $full = true): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return ($full ? $CFG_GLPI['root_doc'] : '') . '/plugins/transitmanager/front/document.send.php?'
            . http_build_query(['shipments_id' => $shipments_id, 'documents_id' => $documents_id]);
    }

    /**
     * Audit line for a download through the plugin endpoint (files/_log/transitmanager.log):
     * these downloads bypass core's Document right, so who fetched what is recorded (⚠BP f).
     */
    public static function logDownload(Shipment $shipment, Document $document): void
    {
        Toolbox::logInFile('transitmanager', sprintf(
            "[download] %s: document %d (%s) by %s\n",
            $shipment->fields['name'],
            $document->getID(),
            $document->fields['filename'],
            $_SESSION['glpiname'] ?? ('#' . Session::getLoginUserID())
        ));
    }
}
