<?php
/**
 * ZHL Selbst-Rückgabe — geschützter Foto-Stream (SPEC-SELBSTRUECKGABE).
 *
 * Liefert ein Ablage-Foto (?photo=<foto_id>, alte Links ?id=<self_return_id>). Die Fotos liegen PRIVAT
 * unter <root>/uploads/zhl-return/ (root-uploads trägt „deny from all") und sind nur über diesen
 * Endpunkt erreichbar — und nur für das ZHL-Team (Admin) ODER den Eigentümer der Rückgabe.
 *
 * ADDITIV. SecurePage (Login Pflicht). Gibt das Bild oder 403/404 zurück.
 */

declare(strict_types=1);

define('ROOT_DIR', '../');
require_once(ROOT_DIR . 'Pages/SecurePage.php');
require_once(__DIR__ . '/zhl-return-lib.php');

class ZhlReturnPhotoPage extends SecurePage
{
    public function __construct()
    {
        parent::__construct('');
    }

    public function PageLoad()
    {
        $session = $this->server->GetUserSession();
        $isStaff = $session->IsAdmin || $session->IsResourceAdmin
            || $session->IsScheduleAdmin || $session->IsGroupAdmin;

        // ?photo=<zhl_self_return_photo.id> (seit Migration 040, mehrere Fotos je Abgabe) oder
        // ?id=<zhl_self_return.id> (alte Links aus Mails und der Geräteseite).
        $photoId = filter_var($this->GetQuerystring('photo'), FILTER_VALIDATE_INT);
        $id = filter_var($this->GetQuerystring('id'), FILTER_VALIDATE_INT);
        $row = null;
        if ($photoId !== false && $photoId > 0) {
            $row = zhl_return_photo_get((int)$photoId);
        } elseif ($id !== false && $id > 0) {
            $row = zhl_return_get((int)$id);
        }
        if ($row === null) {
            http_response_code(404);
            echo 'Nicht gefunden.';
            return;
        }

        $isOwner = (int)($row['user_id'] ?? 0) > 0 && (int)$row['user_id'] === (int)$session->UserId;
        if (!$isStaff && !$isOwner) {
            http_response_code(403);
            echo 'Kein Zugriff.';
            return;
        }

        $abs = zhl_return_photo_abs_path((string)($row['photo_path'] ?? ''));
        if ($abs === null) {
            http_response_code(404);
            echo 'Foto nicht vorhanden.';
            return;
        }

        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($abs);
        if (strpos($mime, 'image/') !== 0) {
            $mime = 'application/octet-stream';
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string)filesize($abs));
        header('Cache-Control: private, no-store');
        header('Content-Disposition: inline; filename="abgabe-' . (int)$row['id'] . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($abs);
    }
}

$page = new ZhlReturnPhotoPage();
$page->PageLoad();
