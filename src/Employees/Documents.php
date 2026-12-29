<?php
declare(strict_types=1);

namespace Dwell\Employees;

use Dwell\Core\AppError;
use Dwell\Core\Audit;
use Dwell\Core\Db;
use Dwell\Core\Time;
use Dwell\Core\Util;

/**
 * Employee records and documents: letters, agreements, forms. Confidential, like the separation record
 * they usually belong to: only people with that access can add, list or open them. Files are stored under
 * random names in storage/documents, outside the web folder, and are only ever sent as downloads by
 * public/document.php, which checks access and records each one.
 */
final class Documents
{
    private const MAX_BYTES = 20_000_000;

    /** extension => [content type, how the file must begin (null = not checked)] */
    private const TYPES = [
        'pdf'  => ['application/pdf', '%PDF'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', "PK\x03\x04"],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', "PK\x03\x04"],
        'doc'  => ['application/msword', "\xD0\xCF\x11\xE0"],
        'xls'  => ['application/vnd.ms-excel', "\xD0\xCF\x11\xE0"],
        'msg'  => ['application/vnd.ms-outlook', "\xD0\xCF\x11\xE0"],
        'jpg'  => ['image/jpeg', "\xFF\xD8\xFF"],
        'jpeg' => ['image/jpeg', "\xFF\xD8\xFF"],
        'png'  => ['image/png', "\x89PNG"],
        'heic' => ['image/heic', null],
        'txt'  => ['text/plain', null],
        'rtf'  => ['application/rtf', '{\rtf'],
        'eml'  => ['message/rfc822', null],
    ];

    public static function dir(): string
    {
        return DC_ROOT . '/storage/documents';
    }

    /** The largest file accepted: our limit, or the web server's when that is lower. */
    public static function maxBytes(): int
    {
        $limits = [self::MAX_BYTES];
        foreach (['upload_max_filesize', 'post_max_size'] as $k) {
            $v = trim((string) ini_get($k));
            $n = (int) $v * (['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3][strtolower(substr($v, -1))] ?? 1); // "8M"
            if ($n > 0) {
                $limits[] = $n;
            }
        }
        return min($limits);
    }

    public static function list(int $employeeId): array
    {
        return array_map(static fn ($d) => [
            'id'          => (int) $d['id'],
            'title'       => $d['title'],
            'file_name'   => $d['file_name'],
            'size'        => (int) $d['size'],
            'uploaded_by' => $d['uploaded_by_name'],
            'created_at'  => $d['created_at'],
            'url'         => 'document.php?id=' . (int) $d['id'],
        ], Db::all('SELECT d.*, u.name AS uploaded_by_name FROM employee_documents d LEFT JOIN users u ON u.id = d.uploaded_by
                    WHERE d.employee_id = ? ORDER BY d.id DESC', [$employeeId]));
    }

    public static function upload(array $user, int $employeeId, array $file, string $title): int
    {
        $r = Employees::row($employeeId);
        if (!$r) {
            throw AppError::notFound();
        }
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        $limit = round(self::maxBytes() / 1_000_000) . ' MB';
        if ($error === UPLOAD_ERR_INI_SIZE || ($file['size'] ?? 0) > self::maxBytes()) {
            throw new AppError("That file is too large ($limit maximum).", 400, 'file');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp))) {
            throw new AppError('Please choose a file. If you did, the upload didn’t arrive: try again.', 400, 'file');
        }
        $name = Util::cleanText(basename(str_replace('\\', '/', (string) ($file['name'] ?? ''))), 190);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset(self::TYPES[$ext])) {
            throw new AppError('Please upload a PDF, Word, Excel, image, email or text file.', 400, 'file');
        }
        [$mime, $begins] = self::TYPES[$ext];
        if (!filesize($tmp)) {
            throw new AppError('That file is empty.', 400, 'file');
        }
        if ($begins !== null && !str_starts_with((string) file_get_contents($tmp, false, null, 0, 16), $begins)) {
            throw new AppError('That doesn’t look like a real .' . $ext . ' file. Please open it and save it again.', 400, 'file');
        }
        $title = Util::cleanText($title, 160) ?: Util::cleanText(pathinfo($name, PATHINFO_FILENAME), 160) ?: 'Document';

        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0750);
        }
        $stored = bin2hex(random_bytes(16));
        $saved = is_dir($dir) && is_writable($dir)
            && (PHP_SAPI === 'cli' ? copy($tmp, "$dir/$stored") : move_uploaded_file($tmp, "$dir/$stored"));
        if (!$saved) {
            throw new AppError('The file couldn’t be saved: storage/documents must be writable by the web server.');
        }
        @chmod("$dir/$stored", 0640);
        $id = Db::insert('employee_documents', [
            'employee_id' => $employeeId,
            'title'       => $title,
            'file_name'   => $name,
            'stored_as'   => $stored,
            'mime'        => $mime,
            'size'        => (int) filesize("$dir/$stored"),
            'uploaded_by' => $user['id'],
            'created_at'  => Time::nowDb(),
        ]);
        // No titles in the log: administrators without this access can read it.
        Audit::log('document_upload', 'employee', $employeeId, 'Document added to the record of ' . Employees::displayName($r));
        return $id;
    }

    /** A document and its file, or null when either is missing. */
    public static function find(int $id): ?array
    {
        $d = $id ? Db::one('SELECT * FROM employee_documents WHERE id = ?', [$id]) : null;
        if (!$d || !preg_match('/^[a-f0-9]{32}$/', $d['stored_as'])) {
            return null;
        }
        $path = self::dir() . '/' . $d['stored_as'];
        return is_file($path) ? $d + ['path' => $path] : null;
    }

    public static function logOpened(array $d): void
    {
        $r = Employees::row((int) $d['employee_id']);
        Audit::log('document_open', 'employee', (int) $d['employee_id'], 'Document opened from the record of ' . ($r ? Employees::displayName($r) : '#' . $d['employee_id']));
    }

    /** Remove a document uploaded by mistake (the file is erased). */
    public static function delete(int $id): int
    {
        $d = Db::one('SELECT * FROM employee_documents WHERE id = ?', [$id]);
        if (!$d) {
            throw AppError::notFound();
        }
        Db::run('DELETE FROM employee_documents WHERE id = ?', [$id]);
        $path = self::dir() . '/' . $d['stored_as'];
        if (preg_match('/^[a-f0-9]{32}$/', $d['stored_as']) && is_file($path)) {
            @unlink($path);
        }
        $r = Employees::row((int) $d['employee_id']);
        Audit::log('document_delete', 'employee', (int) $d['employee_id'], 'Document removed from the record of ' . ($r ? Employees::displayName($r) : '#' . $d['employee_id']));
        return (int) $d['employee_id'];
    }
}
