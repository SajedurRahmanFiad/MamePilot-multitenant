<?php
declare(strict_types=1);

/** File uploads into storage/uploads/{subfolder}. Returns public-ish URL path. */
final class Uploads
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    public const ALLOWED = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'mp3', 'ogg', 'oga', 'opus', 'wav', 'm4a', 'flac', 'aac', 'aiff', 'aif', 'amr', 'caf', 'weba', 'mp4', 'webm', 'mov'];
    private const PLAYGROUND_ALLOWED = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'csv', 'tsv', 'txt', 'md', 'json', 'xml', 'yaml', 'yml', 'html', 'htm', 'log', 'eml', 'rtf', 'ppt', 'pptx', 'odp', 'mp3', 'ogg', 'oga', 'opus', 'wav', 'm4a', 'flac', 'aac', 'aiff', 'aif', 'amr', 'caf', 'weba', 'mp4', 'webm', 'mov'];

    public static function store(array $file, string $subfolder = 'misc'): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name']) || empty($file['name'])) {
            Response::error('Choose a file to upload', 422);
        }
        if ($file['size'] > self::MAX_BYTES) Response::error('File exceeds 20MB limit', 422);
        $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
        $allowed = ($subfolder === 'playground' || str_starts_with($subfolder, 'playground/')) ? self::PLAYGROUND_ALLOWED : self::ALLOWED;
        if ($ext !== '' && !in_array($ext, $allowed, true)) Response::error("File type .$ext is not allowed", 422);
        if ($ext === '') $ext = 'bin';

        $dir = Config::get('APP_BASE_PATH') . '/storage/uploads/' . trim($subfolder, '/');
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $name = Util::id('f') . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name) && !@rename($file['tmp_name'], $dir . '/' . $name)) {
            Response::error('Failed to store uploaded file', 500);
        }
        return "/storage/uploads/" . trim($subfolder, '/') . '/' . $name;
    }

    /** Detect a file's MIME type while preferring unambiguous audio/video extensions. */
    public static function mimeType(string $path, string $filename = ''): string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = is_file($path) ? ($finfo->file($path) ?: 'application/octet-stream') : 'application/octet-stream';
        return self::normalizeMimeType($detected, $filename !== '' ? $filename : $path);
    }

    public static function normalizeMimeType(string $detected, string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $known = [
            'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'mp4a' => 'audio/mp4',
            'wav' => 'audio/wav', 'flac' => 'audio/flac', 'aac' => 'audio/aac',
            'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg',
            'aiff' => 'audio/aiff', 'aif' => 'audio/aiff', 'amr' => 'audio/amr',
            'caf' => 'audio/x-caf', 'weba' => 'audio/webm',
            'mp4' => 'video/mp4', 'm4v' => 'video/x-m4v', 'mov' => 'video/quicktime',
            'ogv' => 'video/ogg', 'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo',
        ];
        if (isset($known[$extension])) return $known[$extension];
        return trim(explode(';', strtolower($detected), 2)[0]) ?: 'application/octet-stream';
    }

    public static function mediaType(string $mime): string
    {
        $mime = strtolower(trim(explode(';', $mime, 2)[0]));
        if (str_starts_with($mime, 'audio/')) return 'audio';
        if (str_starts_with($mime, 'video/')) return 'video';
        if (str_starts_with($mime, 'image/')) return 'image';
        if (in_array($mime, ['application/pdf', 'text/plain', 'text/csv', 'application/json', 'application/xml', 'text/xml'], true)) return 'document';
        return 'file';
    }
}
