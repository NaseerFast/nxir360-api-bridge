<?php
// C:\laragon\www\nxir360-api\api.php

// 1. CORS Headers (Allows Google AI Studio, tunnels, and localhost Vite to connect)
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS");
// header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Tenant-ID");
header("Content-Type: application/json; charset=UTF-8");
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Tenant-ID, ngrok-skip-browser-warning');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// 2. Laragon Default MySQL Credentials
$host = '127.0.0.1';
$db   = 'nxir360_connect';
$user = 'root';
$pass = ''; // Laragon default root password is empty
$charset = 'utf8mb4';

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$db;charset=$charset",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'MySQL connection failed: ' . $e->getMessage()]);
    exit();
}

// 3. Route & Tenant Resolution
$route = $_GET['route'] ?? 'health';
$tenantId = $_SERVER['HTTP_X_TENANT_ID'] ?? ($_GET['tenantId'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true) ?? [];

function requireTenant(?string $tenantId): void {
    if (!$tenantId) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Missing X-Tenant-ID header']);
        exit();
    }
}

switch ($route) {
    // Health Check Ping (Used by NXIR360 Connect header indicator)
    case 'health':
        echo json_encode([
            'ok' => true,
            'service' => 'NXIR360 Laragon MySQL Bridge',
            'timestamp' => date('c')
        ]);
        break;

    // Sync or Fetch Tenants
    case 'tenants':
        if ($method === 'GET') {
            $stmt = $pdo->query("SELECT * FROM tenants ORDER BY created_at DESC");
            echo json_encode(['ok' => true, 'data' => $stmt->fetchAll()]);
        } elseif ($method === 'POST') {
            $stmt = $pdo->prepare("
                INSERT INTO tenants (id, name, sector_type, code)
                VALUES (:id, :name, :sector_type, :code)
                ON DUPLICATE KEY UPDATE name = VALUES(name), sector_type = VALUES(sector_type), code = VALUES(code)
            ");
            $stmt->execute([
                ':id' => $input['id'],
                ':name' => $input['name'],
                ':sector_type' => $input['sectorType'] ?? 'GOVERNMENT',
                ':code' => $input['code'] ?? null,
            ]);
            echo json_encode(['ok' => true]);
        }
        break;

    // Sync or Fetch Projects (Tenant Isolated)
    case 'projects':
        requireTenant($tenantId);
        if ($method === 'GET') {
            $stmt = $pdo->prepare("SELECT * FROM projects WHERE tenant_id = :tid ORDER BY updated_at DESC");
            $stmt->execute([':tid' => $tenantId]);
            echo json_encode(['ok' => true, 'data' => $stmt->fetchAll()]);
        } elseif ($method === 'POST') {
            $stmt = $pdo->prepare("
                INSERT INTO projects (id, tenant_id, title, reference_no, state_or_region, lga_or_zone, status, contract_value, weighted_progress, health_score)
                VALUES (:id, :tid, :title, :ref, :state, :lga, :status, :val, :prog, :health)
                ON DUPLICATE KEY UPDATE
                  title = VALUES(title), status = VALUES(status), contract_value = VALUES(contract_value),
                  weighted_progress = VALUES(weighted_progress), health_score = VALUES(health_score)
            ");
            $stmt->execute([
                ':id' => $input['id'],
                ':tid' => $tenantId,
                ':title' => $input['title'],
                ':ref' => $input['referenceNo'] ?? null,
                ':state' => $input['state'] ?? null,
                ':lga' => $input['lga'] ?? null,
                ':status' => $input['status'] ?? 'Active',
                ':val' => $input['contractValue'] ?? 0,
                ':prog' => $input['weightedProgress'] ?? 0,
                ':health' => $input['healthScore'] ?? 100,
            ]);
            echo json_encode(['ok' => true]);
        }
        break;

    // Receive Field Reports (Deduplicated via client_request_id)
    case 'field-reports':
        requireTenant($tenantId);
        if ($method === 'GET') {
            $stmt = $pdo->prepare("SELECT * FROM field_reports WHERE tenant_id = :tid ORDER BY submitted_at DESC LIMIT 200");
            $stmt->execute([':tid' => $tenantId]);
            echo json_encode(['ok' => true, 'data' => $stmt->fetchAll()]);
        } elseif ($method === 'POST') {
            $stmt = $pdo->prepare("
                INSERT INTO field_reports (id, client_request_id, tenant_id, project_id, site_id, submitted_by, role, weather, latitude, longitude, review_status, payload_json, submitted_at)
                VALUES (:id, :req_id, :tid, :pid, :sid, :by, :role, :weather, :lat, :lng, :status, :payload, :sub_at)
                ON DUPLICATE KEY UPDATE review_status = VALUES(review_status), payload_json = VALUES(payload_json)
            ");
            $stmt->execute([
                ':id' => $input['id'],
                ':req_id' => $input['clientRequestId'] ?? $input['id'],
                ':tid' => $tenantId,
                ':pid' => $input['projectId'],
                ':sid' => $input['siteId'] ?? null,
                ':by' => $input['submittedBy'] ?? 'Unknown',
                ':role' => $input['role'] ?? 'Site Engineer',
                ':weather' => $input['weather'] ?? null,
                ':lat' => $input['latitude'] ?? null,
                ':lng' => $input['longitude'] ?? null,
                ':status' => $input['reviewStatus'] ?? 'Pending',
                ':payload' => json_encode($input),
                ':sub_at' => date('Y-m-d H:i:s', strtotime($input['submittedAt'] ?? 'now')),
            ]);
            echo json_encode(['ok' => true]);
        }
        break;

    // Commercial Records (IPCs & Variations)
    case 'commercial':
        requireTenant($tenantId);
        if ($method === 'GET') {
            $stmt = $pdo->prepare("SELECT * FROM commercial_records WHERE tenant_id = :tid ORDER BY created_at DESC");
            $stmt->execute([':tid' => $tenantId]);
            echo json_encode(['ok' => true, 'data' => $stmt->fetchAll()]);
        } elseif ($method === 'POST') {
            $stmt = $pdo->prepare("
                INSERT INTO commercial_records (id, tenant_id, project_id, record_type, reference_code, amount, status, metadata_json)
                VALUES (:id, :tid, :pid, :type, :ref, :amt, :status, :meta)
                ON DUPLICATE KEY UPDATE amount = VALUES(amount), status = VALUES(status), metadata_json = VALUES(metadata_json)
            ");
            $stmt->execute([
                ':id' => $input['id'],
                ':tid' => $tenantId,
                ':pid' => $input['projectId'],
                ':type' => $input['recordType'], // 'IPC' or 'VARIATION'
                ':ref' => $input['referenceCode'],
                ':amt' => $input['amount'],
                ':status' => $input['status'],
                ':meta' => json_encode($input),
            ]);
            echo json_encode(['ok' => true]);
        }
        break;

    // Append-Only Audit Logs
    case 'audit-logs':
        requireTenant($tenantId);
        if ($method === 'GET') {
            $stmt = $pdo->prepare("SELECT * FROM audit_logs WHERE tenant_id = :tid ORDER BY created_at DESC LIMIT 200");
            $stmt->execute([':tid' => $tenantId]);
            echo json_encode(['ok' => true, 'data' => $stmt->fetchAll()]);
        } elseif ($method === 'POST') {
            $stmt = $pdo->prepare("
                INSERT INTO audit_logs (tenant_id, actor_email, actor_role, action, entity_type, entity_id, details_json)
                VALUES (:tid, :email, :role, :action, :etype, :eid, :details)
            ");
            $stmt->execute([
                ':tid' => $tenantId,
                ':email' => $input['actorEmail'] ?? 'system@nxir360.local',
                ':role' => $input['actorRole'] ?? 'System',
                ':action' => $input['action'],
                ':etype' => $input['entityType'],
                ':eid' => $input['entityId'],
                ':details' => json_encode($input['details'] ?? []),
            ]);
            echo json_encode(['ok' => true]);
        }
        break;

    default:
        $authRoutesFile = __DIR__ . '/auth_routes.php';
        if (file_exists($authRoutesFile)) {
            require_once $authRoutesFile;
            if (handle_nxir360_auth_route($pdo, $route, $method, $input)) {
                break;
            }
        }
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Unknown route']);
}
