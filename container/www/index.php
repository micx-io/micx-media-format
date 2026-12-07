<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Micx\MediaFormat\Server\Converter;
use Micx\MediaFormat\Server\ConversionException;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] === 'GET' && parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/health') {
    header('Content-Type: application/json');
    echo '{"status":"ok"}';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/convert') {
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"error":"Use POST /convert"}';
    exit;
}

ignore_user_abort(true);
$dir = sys_get_temp_dir() . '/media-format-' . bin2hex(random_bytes(16));
$filename = '';
try {
    $request = json_decode($_POST['request'] ?? '', true, flags: JSON_THROW_ON_ERROR);
    $filename = is_string($request['filename'] ?? null) ? $request['filename'] : '';
    $file = $_FILES['source'] ?? null;
    if (!is_array($request) || !is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
        || !is_int($file['size']) || $file['size'] < 1 || $file['size'] > 50 * 1024 * 1024) {
        throw new ConversionException('Invalid upload or 50 MiB limit exceeded', 'upload');
    }
    if (!mkdir($dir, 0700)) {
        throw new \RuntimeException('Cannot allocate conversion workspace');
    }
    $zip = (new Converter($dir))->convert($file['tmp_name'], $request);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="media.zip"');
    header('Content-Length: ' . filesize($zip));
    readfile($zip);
} catch (ConversionException | \InvalidArgumentException | \JsonException $e) {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'error' => $e->getMessage(), 'sourceFilename' => $filename,
        'targetFilename' => $e instanceof ConversionException ? $e->targetFilename : null,
        'operation' => $e instanceof ConversionException ? $e->operation : 'validate',
        'exitCode' => $e instanceof ConversionException ? $e->exitCode : null,
        'detail' => $e instanceof ConversionException ? $e->detail : null,
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    error_log('Media Format ' . json_encode($filename) . ': ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Internal conversion error', 'sourceFilename' => $filename, 'operation' => 'server']);
} finally {
    if (is_dir($dir)) {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($dir);
    }
}
