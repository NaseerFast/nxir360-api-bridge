<?php
/**
 * NXIR360 Connect — Laragon PHP Authentication Routes
 *
 * Setup steps on your local PC:
 * 1. Run laragon-setup/auth_schema.sql in your Laragon MySQL database (nxir360_connect).
 * 2. Ensure C:\laragon\www\nxir360-api\api.php allows ngrok-skip-browser-warning in CORS headers:
 *      header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Tenant-ID, ngrok-skip-browser-warning');
 * 3. Require this file in the `default:` branch of api.php:
 *      $authRoutesFile = __DIR__ . '/auth_routes.php';
 *      if (file_exists($authRoutesFile)) {
 *          require_once $authRoutesFile;
 *          if (handle_nxir360_auth_route($pdo, $route, $method, $input)) {
 *              break;
 *          }
 *      }
 */

function nxir360_json(int $status, array $payload): void {
  http_response_code($status);
  header('Content-Type: application/json; charset=UTF-8');
  echo json_encode($payload);
}

function nxir360_bearer_token(): ?string {
  $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
  if (!$header && function_exists('apache_request_headers')) {
    $all = apache_request_headers();
    $header = $all['Authorization'] ?? $all['authorization'] ?? '';
  }
  if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($header), $m)) {
    return $m[1];
  }
  return null;
}

function nxir360_public_user(array $row): array {
  $assigned = [];
  if (!empty($row['assigned_project_ids'])) {
    $decoded = json_decode($row['assigned_project_ids'], true);
    if (is_array($decoded)) $assigned = array_values($decoded);
  }
  return [
    'uid' => $row['uid'],
    'tenantId' => $row['tenant_id'] ?: 'tenant-gov-ng',
    'name' => $row['name'],
    'email' => $row['email'],
    'role' => $row['role'],
    'organisation' => $row['organisation'] ?: 'NXIR360 Infrastructure Ltd',
    'accountStatus' => $row['account_status'],
    'assignedProjectIds' => $assigned,
    'lastLoginAt' => $row['last_login_at'] ? gmdate('c', strtotime($row['last_login_at'])) : null,
    'createdAt' => $row['created_at'] ? gmdate('c', strtotime($row['created_at'])) : null,
    'updatedAt' => $row['updated_at'] ? gmdate('c', strtotime($row['updated_at'])) : null,
  ];
}

function nxir360_issue_session(PDO $pdo, string $userId, int $ttlHours = 12): string {
  $token = bin2hex(random_bytes(32));
  $tokenHash = hash('sha256', $token);
  $expiresAt = gmdate('Y-m-d H:i:s', time() + ($ttlHours * 3600));

  $stmt = $pdo->prepare(
    'INSERT INTO user_sessions (user_id, token_hash, expires_at) VALUES (:uid, :hash, :exp)'
  );
  $stmt->execute([
    ':uid' => $userId,
    ':hash' => $tokenHash,
    ':exp' => $expiresAt,
  ]);
  return $token;
}

function handle_nxir360_auth_route(PDO $pdo, string $route, string $method, ?array $body): bool {
  if ($route === 'auth/register' && $method === 'POST') {
    $name = trim((string)($body['name'] ?? ''));
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');
    $organisation = trim((string)($body['organisation'] ?? 'NXIR360 Infrastructure Ltd'));
    $tenantId = (string)($body['tenantId'] ?? 'tenant-gov-ng');

    if ($name === '' || strlen($name) > 160) {
      nxir360_json(400, ['ok' => false, 'error' => 'Please enter your full name.']);
      return true;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 200) {
      nxir360_json(400, ['ok' => false, 'error' => 'Please enter a valid email address.']);
      return true;
    }
    if (strlen($password) < 8) {
      nxir360_json(400, ['ok' => false, 'error' => 'Password must be at least 8 characters long.']);
      return true;
    }
    if (!preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $tenantId)) {
      $tenantId = 'tenant-gov-ng';
    }

    $check = $pdo->prepare('SELECT uid FROM users WHERE email = :email LIMIT 1');
    $check->execute([':email' => $email]);
    if ($check->fetch()) {
      nxir360_json(409, ['ok' => false, 'error' => 'An account with this email already exists.']);
      return true;
    }

    // First account in an empty database becomes Administrator; subsequent accounts start as Site Engineer
    $countStmt = $pdo->query('SELECT COUNT(*) AS cnt FROM users');
    $isFirstUser = ((int)($countStmt->fetch()['cnt'] ?? 0)) === 0;
    $role = $isFirstUser ? 'Administrator' : 'Site Engineer';

    $uid = 'usr_' . bin2hex(random_bytes(8));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $now = gmdate('Y-m-d H:i:s');

    $ins = $pdo->prepare(
      'INSERT INTO users (uid, tenant_id, name, email, password_hash, role, organisation, account_status, assigned_project_ids, last_login_at, created_at, updated_at)
       VALUES (:uid, :tenant, :name, :email, :hash, :role, :org, :status, :assigned, :login, :created, :updated)'
    );
    $ins->execute([
      ':uid' => $uid,
      ':tenant' => $tenantId,
      ':name' => $name,
      ':email' => $email,
      ':hash' => $hash,
      ':role' => $role,
      ':org' => $organisation !== '' ? substr($organisation, 0, 160) : 'NXIR360 Infrastructure Ltd',
      ':status' => 'Active',
      ':assigned' => json_encode([]),
      ':login' => $now,
      ':created' => $now,
      ':updated' => $now,
    ]);

    $userStmt = $pdo->prepare('SELECT * FROM users WHERE uid = :uid LIMIT 1');
    $userStmt->execute([':uid' => $uid]);
    $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);
    $token = nxir360_issue_session($pdo, $uid);

    nxir360_json(201, [
      'ok' => true,
      'data' => [
        'token' => $token,
        'user' => nxir360_public_user($userRow),
      ],
    ]);
    return true;
  }

  if ($route === 'auth/login' && $method === 'POST') {
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
      nxir360_json(400, ['ok' => false, 'error' => 'Email and password are required.']);
      return true;
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
    $stmt->execute([':email' => $email]);
    $userRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$userRow || !password_verify($password, $userRow['password_hash'])) {
      nxir360_json(401, ['ok' => false, 'error' => 'Invalid email or password.']);
      return true;
    }

    if ($userRow['account_status'] !== 'Active') {
      nxir360_json(403, [
        'ok' => false,
        'error' => 'Your account is currently ' . $userRow['account_status'] . '. Contact an Administrator.',
      ]);
      return true;
    }

    $now = gmdate('Y-m-d H:i:s');
    $upd = $pdo->prepare('UPDATE users SET last_login_at = :now, updated_at = :now WHERE uid = :uid');
    $upd->execute([':now' => $now, ':uid' => $userRow['uid']]);
    $userRow['last_login_at'] = $now;

    $token = nxir360_issue_session($pdo, $userRow['uid']);
    nxir360_json(200, [
      'ok' => true,
      'data' => [
        'token' => $token,
        'user' => nxir360_public_user($userRow),
      ],
    ]);
    return true;
  }

  if ($route === 'auth/me' && $method === 'GET') {
    $token = nxir360_bearer_token();
    if (!$token) {
      nxir360_json(401, ['ok' => false, 'error' => 'Missing Bearer token.']);
      return true;
    }
    $hash = hash('sha256', $token);
    $stmt = $pdo->prepare(
      'SELECT u.* FROM user_sessions s
       JOIN users u ON u.uid = s.user_id
       WHERE s.token_hash = :hash AND s.expires_at > UTC_TIMESTAMP()
       LIMIT 1'
    );
    $stmt->execute([':hash' => $hash]);
    $userRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$userRow) {
      nxir360_json(401, ['ok' => false, 'error' => 'Session expired or invalid.']);
      return true;
    }

    nxir360_json(200, [
      'ok' => true,
      'data' => ['user' => nxir360_public_user($userRow)],
    ]);
    return true;
  }

  if ($route === 'auth/logout' && $method === 'POST') {
    $token = nxir360_bearer_token();
    if ($token) {
      $hash = hash('sha256', $token);
      $del = $pdo->prepare('DELETE FROM user_sessions WHERE token_hash = :hash');
      $del->execute([':hash' => $hash]);
    }
    nxir360_json(200, ['ok' => true]);
    return true;
  }

  return false;
}