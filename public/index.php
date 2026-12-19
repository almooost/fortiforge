<?php
declare(strict_types=1);
require __DIR__ . '/../src/inventory.php';
require __DIR__ . '/../src/schedules.php';
require __DIR__ . '/../src/logging.php';
require __DIR__ . '/../src/actions.php';

session_set_cookie_params(['secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
if (!session_start()) {
    error_log('Failed to start browser session.');
    http_response_code(500);
    exit('The application could not start a session. Check server logs.');
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($path === '/metrics') {
        if ($method !== 'GET' || getenv('METRICS_ENABLED') !== 'true') {
            http_response_code(404);
            exit('Not found');
        }
        $db = db();
        $tenants = (int) $db->query('SELECT count(*) FROM tenants')->fetchColumn();
        $devices = (int) $db->query('SELECT count(*) FROM devices')->fetchColumn();
        header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
        echo "# HELP fortiforge_tenants_total Number of recorded tenants.\n# TYPE fortiforge_tenants_total gauge\nfortiforge_tenants_total $tenants\n";
        echo "# HELP fortiforge_devices_total Number of recorded devices.\n# TYPE fortiforge_devices_total gauge\nfortiforge_devices_total $devices\n";
        exit;
    }

    $pages = ['/' => 'Overview', '/settings' => 'Settings', '/schedule' => 'Schedules', '/logs' => 'Logs', '/information' => 'Information', '/profile' => 'Profile'];
    if (!isset($pages[$path])) {
        http_response_code(404);
        exit('Not found');
    }
    if ($method !== 'GET' && !($method === 'POST' && in_array($path, ['/settings', '/schedule'], true))) {
        header('Allow: ' . (in_array($path, ['/settings', '/schedule'], true) ? 'GET, POST' : 'GET'));
        http_response_code(405);
        exit('Method not allowed');
    }

    $db = db();
    $actor = logActor();
    if (($_SESSION['audit_actor'] ?? null) !== $actor) {
        $event = recordLog($db, 'audit', 'Authenticated browser session', $actor);
        $_SESSION['audit_actor'] = $actor;
        emitLogs([$event]);
    }
    $error = '';
    if ($method === 'POST') {
        $token = $_POST['csrf'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
            emitLogs([recordLog($db, 'audit', 'Request rejected: invalid CSRF token', $actor)]);
            http_response_code(403);
            exit('Invalid request token.');
        }
        try {
            $events = performAction($db, $path, $_POST, $actor);
            emitLogs($events);
            header('Location: ' . $path, true, 303);
            exit;
        } catch (InvalidArgumentException $exception) {
            emitLogs([recordLog($db, 'audit', 'Request rejected: invalid input', $actor)]);
            http_response_code(422);
            $error = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23505') {
                emitLogs([recordLog($db, 'audit', 'Request rejected: duplicate value', $actor)]);
                http_response_code(409);
                $error = 'That name already exists.';
            } elseif ($exception->getCode() === '23503') {
                emitLogs([recordLog($db, 'audit', 'Request rejected: target does not exist', $actor)]);
                http_response_code(422);
                $error = 'A selected target no longer exists.';
            } else {
                throw $exception;
            }
        }
    }
    $tenants = $db->query('SELECT id, name FROM tenants ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    $devices = $db->query('SELECT d.id, d.name, d.model, d.firmware, d.management_url, t.name AS tenant FROM devices d JOIN tenants t ON t.id = d.tenant_id ORDER BY t.name, d.name')->fetchAll(PDO::FETCH_ASSOC);
    $collections = $db->query('SELECT c.id, c.kind, c.name, count(cd.device_id) AS members FROM collections c LEFT JOIN collection_devices cd ON cd.collection_id = c.id GROUP BY c.id ORDER BY c.kind, c.name')->fetchAll(PDO::FETCH_ASSOC);
    $drafts = [];
    $draftTargets = [];
    $runs = [];
    $runNotes = [];
    if ($path === '/schedule') {
        $drafts = $db->query("SELECT id, name, operation, firmware, timing, to_char(execute_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') AS execute_at, cron, CASE WHEN backup_before THEN 'yes' ELSE 'no' END AS backup_before, CASE WHEN backup_after THEN 'yes' ELSE 'no' END AS backup_after, email FROM schedule_drafts ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $targets = $db->query("SELECT sd.schedule_id, 'Device: ' || t.name || ' / ' || d.name AS target FROM schedule_draft_devices sd JOIN devices d ON d.id = sd.device_id JOIN tenants t ON t.id = d.tenant_id
            UNION ALL SELECT st.schedule_id, 'Tenant: ' || t.name FROM schedule_draft_tenants st JOIN tenants t ON t.id = st.tenant_id
            UNION ALL SELECT sc.schedule_id, initcap(c.kind) || ': ' || c.name FROM schedule_draft_collections sc JOIN collections c ON c.id = sc.collection_id ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($targets as $target) {
            $draftTargets[$target['schedule_id']][] = $target['target'];
        }
        $runs = $db->query("SELECT r.id, r.status, to_char(r.started_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS started_at, COALESCE(s.name, '[deleted draft]') AS schedule, d.name AS device, t.name AS tenant
            FROM schedule_runs r JOIN devices d ON d.id = r.device_id JOIN tenants t ON t.id = d.tenant_id LEFT JOIN schedule_drafts s ON s.id = r.schedule_id ORDER BY r.started_at DESC, r.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        $notes = $db->query("SELECT run_id, author, body, to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS time
            FROM schedule_run_notes WHERE run_id IN (SELECT id FROM schedule_runs ORDER BY started_at DESC, id DESC LIMIT 100) ORDER BY created_at DESC, id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($notes as $note) {
            $runNotes[$note['run_id']][] = $note;
        }
    }
    $logCategory = 'all';
    $logTenant = null;
    $logDevice = null;
    $logs = [];
    $proxyUnavailable = false;
    $syslogUnavailable = false;
    $syslogConfigured = (getenv('SYSLOG_INPUT_PATH') ?: '') !== '';
    if ($path === '/logs') {
        $logCategory = $_GET['category'] ?? 'all';
        $tenantValue = $_GET['tenant'] ?? '';
        $deviceValue = $_GET['device'] ?? '';
        if (!is_string($logCategory) || !in_array($logCategory, ['all', 'audit', 'schedule', 'syslog'], true)
            || !is_string($tenantValue) || !is_string($deviceValue)) {
            http_response_code(400);
            exit('Invalid log filter.');
        }
        $logTenant = $tenantValue === '' ? null : filter_var($tenantValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $logDevice = $deviceValue === '' ? null : filter_var($deviceValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($logTenant === false || $logDevice === false) {
            http_response_code(400);
            exit('Invalid log filter.');
        }
        $logs = readLogEntries($db, $logCategory, $logTenant, $logDevice);
        if (in_array($logCategory, ['all', 'audit'], true) && $logTenant === null && $logDevice === null) {
            $proxy = readProxyEntries(getenv('ACCESS_LOG_PATH') ?: '', $logCategory === 'audit');
            $proxyUnavailable = $proxy === null;
            $logs = array_merge($logs, $proxy ?? []);
        }
        if (in_array($logCategory, ['all', 'syslog'], true) && $logTenant === null && $logDevice === null && $syslogConfigured) {
            $syslog = readSyslogEntries(getenv('SYSLOG_INPUT_PATH'));
            $syslogUnavailable = $syslog === null;
            $logs = array_merge($logs, $syslog ?? []);
        }
        if ($logTenant === null && $logDevice === null) {
            usort($logs, fn(array $a, array $b): int => (float) $b['timestamp'] <=> (float) $a['timestamp']);
            $logs = array_slice($logs, 0, 200);
        }
    }
    $versions = [];
    foreach ($devices as $device) {
        $versions[$device['firmware']] = ($versions[$device['firmware']] ?? 0) + 1;
    }
    arsort($versions);
} catch (Throwable $exception) {
    error_log('Request failed: ' . get_class($exception) . ' (code ' . $exception->getCode() . ')');
    http_response_code(500);
    exit('The application could not process the request. Check server logs.');
}
require __DIR__ . '/../src/view.php';
