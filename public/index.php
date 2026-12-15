<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Connection;
use App\Database\SchemaManager;
use App\Import\CsvStreamReader;
use App\Import\EnrolmentRepository;
use App\Import\RowValidator;
use App\Import\SyncEngine;

// CORS & JSON headers
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $pdo = Connection::createFromEnv();
    (new SchemaManager($pdo))->createSchema();

    // 1. GET /api/health
    if ($method === 'GET' && $uri === '/api/health') {
        jsonResponse(['status' => 'ok', 'timestamp' => gmdate('c')]);
    }

    // 2. GET /api/stats
    if ($method === 'GET' && $uri === '/api/stats') {
        $stats = [
            'total_users' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
            'total_courses' => (int) $pdo->query('SELECT COUNT(*) FROM courses')->fetchColumn(),
            'total_enrolments' => (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn(),
            'active_enrolments' => (int) $pdo->query("SELECT COUNT(*) FROM enrolments WHERE status = 'active'")->fetchColumn(),
            'has_rejects_file' => is_file(__DIR__ . '/../storage/rejects.csv'),
        ];
        jsonResponse($stats);
    }

    // 3. GET /api/enrolments
    if ($method === 'GET' && $uri === '/api/enrolments') {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = min(100, max(5, (int) ($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        $search = trim((string) ($_GET['search'] ?? ''));
        $status = trim((string) ($_GET['status'] ?? ''));
        $role = trim((string) ($_GET['role'] ?? ''));

        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = '(u.email ILIKE :search OR u.first_name ILIKE :search OR u.last_name ILIKE :search OR c.course_code ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status !== '') {
            $where[] = 'e.status = :status';
            $params[':status'] = $status;
        }
        if ($role !== '') {
            $where[] = 'e.role = :role';
            $params[':role'] = $role;
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM enrolments e
            INNER JOIN users u ON u.id = e.user_id
            INNER JOIN courses c ON c.id = e.course_id
            {$whereSql}
        ");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $dataStmt = $pdo->prepare("
            SELECT
                e.id,
                u.email,
                u.first_name,
                u.last_name,
                c.course_code,
                e.role,
                e.status,
                e.starts_at,
                e.ends_at,
                e.source_updated_at,
                e.notes
            FROM enrolments e
            INNER JOIN users u ON u.id = e.user_id
            INNER JOIN courses c ON c.id = e.course_id
            {$whereSql}
            ORDER BY e.updated_at DESC, e.id DESC
            LIMIT :limit OFFSET :offset
        ");
        foreach ($params as $key => $val) {
            $dataStmt->bindValue($key, $val);
        }
        $dataStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $dataStmt->execute();

        jsonResponse([
            'data' => $dataStmt->fetchAll(),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ]);
    }

    // 4. POST /api/sync
    if ($method === 'POST' && $uri === '/api/sync') {
        $dryRun = filter_var($_POST['dry_run'] ?? $_GET['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $rejectsPath = __DIR__ . '/../storage/rejects.csv';

        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            jsonResponse(['error' => 'Please upload a valid CSV file in the "file" field.'], 422);
        }

        $tmpPath = $_FILES['file']['tmp_name'];
        $tz = getenv('DEFAULT_TIMEZONE') ?: 'Pacific/Auckland';

        $engine = new SyncEngine(
            new CsvStreamReader(),
            new RowValidator($tz),
            new EnrolmentRepository($pdo)
        );

        $summary = $engine->run($tmpPath, $dryRun, $rejectsPath);
        jsonResponse($summary);
    }

    // 5. GET /api/rejects
    if ($method === 'GET' && $uri === '/api/rejects') {
        $rejectsPath = __DIR__ . '/../storage/rejects.csv';
        if (!is_file($rejectsPath)) {
            jsonResponse(['error' => 'No rejects file available yet.'], 404);
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rejects.csv"');
        readfile($rejectsPath);
        exit;
    }

    jsonResponse(['error' => 'Not Found'], 404);
} catch (Throwable $e) {
    jsonResponse(['error' => $e->getMessage()], 500);
}