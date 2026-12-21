<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Shipment attachment download (SPEC.md §8.7, ⚠BP f).
 *
 *   GET ?shipments_id=N&documents_id=M
 *
 * Served instead of core's front/document.send.php because receivers usually have no right on
 * the source entity, where the document lives. Access rule: the user can view the shipment
 * (Shipment::canViewItem(), SPEC §4.4) AND the document is linked to THIS shipment. A document
 * id from another shipment, or any other document, is refused. Every download is logged.
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\HttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Transitmanager\Shipment;
use GlpiPlugin\Transitmanager\ShipmentDocument;

use function Safe\sha1_file;

if (!Plugin::isPluginActive('transitmanager')) {
    throw new AccessDeniedHttpException();
}

$shipments_id = (int) ($_GET['shipments_id'] ?? 0);
$documents_id = (int) ($_GET['documents_id'] ?? 0);

$shipment = new Shipment();
if ($shipments_id <= 0 || !$shipment->getFromDB($shipments_id)) {
    throw new NotFoundHttpException();
}
if (!$shipment->canViewItem()) {
    throw new AccessDeniedHttpException();
}

// Only documents of this shipment: never a way to fetch arbitrary documents.
$document = new Document();
if (
    $documents_id <= 0
    || !ShipmentDocument::isLinked($shipments_id, $documents_id)
    || !$document->getFromDB($documents_id)
    || (int) $document->fields['is_deleted'] === 1
) {
    throw new AccessDeniedHttpException();
}

$path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
if (empty($document->fields['filepath']) || !is_file($path)) {
    $exception = new NotFoundHttpException();
    $exception->setMessageToDisplay(sprintf(__('File %s not found.'), $document->fields['filename']));
    throw $exception;
}
if (!empty($document->fields['sha1sum']) && $document->fields['sha1sum'] !== sha1_file($path)) {
    $exception = new HttpException(500);
    $exception->setMessageToDisplay(__('File is altered (bad checksum)'));
    throw $exception;
}

ShipmentDocument::logDownload($shipment, $document);

return $document->getAsResponse();
