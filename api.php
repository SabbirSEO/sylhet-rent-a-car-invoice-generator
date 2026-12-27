<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$dataDir = __DIR__ . '/data';
$dataFile = $dataDir . '/invoices.json';

if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0755, true);
}

$htaccessFile = $dataDir . '/.htaccess';
if (!file_exists($htaccessFile)) {
    @file_put_contents($htaccessFile, "Require all denied\nDeny from all\n");
}

if (!file_exists($dataFile)) {
    @file_put_contents($dataFile, "[]");
}

function read_invoices(string $file): array {
    $fp = @fopen($file, 'r');
    if (!$fp) return [];
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $decoded = json_decode($raw ?: '[]', true);
    return is_array($decoded) ? $decoded : [];
}

function write_invoices(string $file, array $list): bool {
    $fp = @fopen($file, 'c+');
    if (!$fp) return false;
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }
    ftruncate($fp, 0);
    rewind($fp);
    $ok = fwrite($fp, json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false;
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $ok;
}

$action = $_GET['action'] ?? 'list';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'list') {
    echo json_encode(['ok' => true, 'invoices' => read_invoices($dataFile)]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawBody = file_get_contents('php://input');
    $body = json_decode($rawBody ?: '{}', true);
    if (!is_array($body)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
        exit;
    }

    if ($action === 'save') {
        $id = isset($body['id']) ? (string)$body['id'] : '';
        if ($id === '') {
            $id = 'inv_' . round(microtime(true) * 1000) . '_' . bin2hex(random_bytes(2));
        }
        $body['id'] = $id;
        $list = read_invoices($dataFile);
        $found = false;
        foreach ($list as $i => $item) {
            if (($item['id'] ?? '') === $id) {
                $list[$i] = array_merge($item, $body);
                $found = true;
                break;
            }
        }
        if (!$found) {
            array_unshift($list, $body);
        }
        if (!write_invoices($dataFile, $list)) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Failed to write storage']);
            exit;
        }
        echo json_encode(['ok' => true, 'invoice' => $body, 'invoices' => $list]);
        exit;
    }

    if ($action === 'delete') {
        $id = (string)($body['id'] ?? '');
        $list = array_values(array_filter(read_invoices($dataFile), fn($x) => ($x['id'] ?? '') !== $id));
        if (!write_invoices($dataFile, $list)) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Failed to write storage']);
            exit;
        }
        echo json_encode(['ok' => true, 'invoices' => $list]);
        exit;
    }

    if ($action === 'clear') {
        if (!write_invoices($dataFile, [])) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Failed to clear storage']);
            exit;
        }
        echo json_encode(['ok' => true, 'invoices' => []]);
        exit;
    }
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Unsupported action']);
