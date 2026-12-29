<?php
declare(strict_types=1);

// Employee documents are confidential: only people with access to separation records get the file,
// always as a download, and every one is recorded.
require dirname(__DIR__) . '/src/bootstrap.php';

use Dwell\Core\Access;
use Dwell\Core\Auth;
use Dwell\Employees\Documents;

try {
    $user = Auth::current();
    $doc = $user && Access::can($user, 'separations.view') ? Documents::find((int) ($_GET['id'] ?? 0)) : null;
    if (!$doc) {
        http_response_code(404);
        exit('Not found.');
    }
    Documents::logOpened($doc);
    $plain = trim(preg_replace('/[^A-Za-z0-9._ -]+/', '_', $doc['file_name']) ?? '') ?: 'document';
    header('Content-Type: ' . $doc['mime']);
    header('Content-Length: ' . filesize($doc['path']));
    header('Content-Disposition: attachment; filename="' . $plain . '"; filename*=UTF-8\'\'' . rawurlencode($doc['file_name']));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    readfile($doc['path']);
} catch (Throwable $e) {
    http_response_code(500);
}
