<?php
declare(strict_types=1);

function logActor(): string
{
    $actor = $_SERVER['REMOTE_USER'] ?? '';
    return is_string($actor) && $actor !== '' && strlen($actor) <= 120 ? $actor : 'shared-proxy';
}

function recordLog(PDO $db, string $category, string $message, string $actor): array
{
    $statement = $db->prepare('INSERT INTO log_entries (category, actor, message) VALUES (:category, :actor, :message) RETURNING id');
    $statement->execute(['category' => $category, 'actor' => $actor, 'message' => $message]);
    return ['id' => (int) $statement->fetchColumn(), 'category' => $category, 'actor' => $actor, 'message' => $message];
}

function emitLogs(array $events): void
{
    foreach ($events as $event) {
        error_log(json_encode(['source' => 'fortiforge', 'time' => gmdate('c')] + $event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}

function attachLogTargets(PDO $db, int $logId, array $devices = [], array $tenants = []): void
{
    $device = $db->prepare('INSERT INTO log_entry_devices (log_id, device_id) VALUES (:log, :device) ON CONFLICT DO NOTHING');
    $tenantFromDevice = $db->prepare('INSERT INTO log_entry_tenants (log_id, tenant_id) SELECT :log, tenant_id FROM devices WHERE id = :device ON CONFLICT DO NOTHING');
    foreach ($devices as $id) {
        $device->execute(['log' => $logId, 'device' => $id]);
        $tenantFromDevice->execute(['log' => $logId, 'device' => $id]);
    }
    $tenant = $db->prepare('INSERT INTO log_entry_tenants (log_id, tenant_id) VALUES (:log, :tenant) ON CONFLICT DO NOTHING');
    foreach ($tenants as $id) {
        $tenant->execute(['log' => $logId, 'tenant' => $id]);
    }
}

function attachScheduleTargets(PDO $db, int $logId, int $scheduleId): void
{
    $statement = $db->prepare('INSERT INTO log_entry_devices (log_id, device_id)
        SELECT :log, targets.id FROM (
            SELECT device_id AS id FROM schedule_draft_devices WHERE schedule_id = :direct
            UNION SELECT d.id FROM schedule_draft_tenants st JOIN devices d ON d.tenant_id = st.tenant_id WHERE st.schedule_id = :tenants
            UNION SELECT cd.device_id FROM schedule_draft_collections sc JOIN collection_devices cd ON cd.collection_id = sc.collection_id WHERE sc.schedule_id = :collections
        ) targets ON CONFLICT DO NOTHING');
    $statement->execute(['log' => $logId, 'direct' => $scheduleId, 'tenants' => $scheduleId, 'collections' => $scheduleId]);
    $statement = $db->prepare('INSERT INTO log_entry_tenants (log_id, tenant_id)
        SELECT :log, targets.id FROM (
            SELECT tenant_id AS id FROM schedule_draft_tenants WHERE schedule_id = :schedule
            UNION SELECT d.tenant_id FROM log_entry_devices ld JOIN devices d ON d.id = ld.device_id WHERE ld.log_id = :device_log
        ) targets ON CONFLICT DO NOTHING');
    $statement->execute(['log' => $logId, 'schedule' => $scheduleId, 'device_log' => $logId]);
}

function addRunNote(PDO $db, array $input, string $actor): int
{
    $runId = filter_var($input['run_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($runId === false) {
        throw new InvalidArgumentException('Invalid run.');
    }
    $body = requiredText($input, 'note', 4000);
    $statement = $db->prepare('INSERT INTO schedule_run_notes (run_id, author, body) VALUES (:run, :author, :body) RETURNING id');
    $statement->execute(['run' => $runId, 'author' => $actor, 'body' => $body]);
    return $runId;
}

function readLogEntries(PDO $db, string $category, ?int $tenant, ?int $device): array
{
    $where = [];
    $params = [];
    if ($category !== 'all') {
        $where[] = 'e.category = :category';
        $params['category'] = $category;
    }
    if ($tenant !== null) {
        $where[] = 'EXISTS (SELECT 1 FROM log_entry_tenants t WHERE t.log_id = e.id AND t.tenant_id = :tenant)';
        $params['tenant'] = $tenant;
    }
    if ($device !== null) {
        $where[] = 'EXISTS (SELECT 1 FROM log_entry_devices d WHERE d.log_id = e.id AND d.device_id = :device)';
        $params['device'] = $device;
    }
    $sql = "SELECT e.id, e.category, e.actor, e.message, extract(epoch FROM e.occurred_at) AS timestamp,
        to_char(e.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS time
        FROM log_entries e" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY e.occurred_at DESC, e.id DESC LIMIT 200';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function readProxyEntries(string $path, bool $failuresOnly): ?array
{
    if ($path === '' || !is_readable($path)) {
        return null;
    }

    $file = fopen($path, 'rb');
    if ($file === false) {
        return null;
    }
    try {
        $stat = fstat($file);
        if ($stat === false) {
            return null;
        }
        $size = $stat['size'];
        $offset = max(0, $size - 524288);
        if (fseek($file, $offset) !== 0) {
            return null;
        }
        if ($offset > 0) {
            $partial = fgets($file, 524289);
            if ($partial === false || !str_ends_with($partial, "\n")) {
                return [];
            }
        }
        $entries = [];
        while (($line = fgets($file, 16384)) !== false) {
            $event = json_decode($line, true);
            if (!is_array($event) || !is_numeric($event['ts'] ?? null) || !is_int($event['status'] ?? null)
                || $event['status'] < 100 || $event['status'] > 599) {
                continue;
            }
            if ($failuresOnly && $event['status'] !== 401) {
                continue;
            }
            $timestamp = (float) $event['ts'];
            $entries[] = [
                'id' => 0,
                'category' => $event['status'] === 401 ? 'audit' : 'proxy',
                'actor' => 'caddy',
                'message' => $event['status'] === 401 ? 'Authentication rejected (HTTP 401)' : 'HTTPS response ' . $event['status'],
                'timestamp' => $timestamp,
                'time' => gmdate('Y-m-d H:i:s', (int) $timestamp),
            ];
        }
        return array_slice($entries, -200);
    } finally {
        fclose($file);
    }
}

function readSyslogEntries(string $path): ?array
{
    if ($path === '' || !is_readable($path)) {
        return null;
    }
    $file = fopen($path, 'rb');
    if ($file === false) {
        return null;
    }
    try {
        $stat = fstat($file);
        if ($stat === false) {
            return null;
        }
        $offset = max(0, $stat['size'] - 524288);
        if (fseek($file, $offset) !== 0) {
            return null;
        }
        if ($offset > 0) {
            $partial = fgets($file, 524289);
            if ($partial === false || !str_ends_with($partial, "\n")) {
                return [];
            }
        }
        $data = stream_get_contents($file, 524288);
        if ($data === false) {
            return null;
        }
        $lines = explode("\n", $data);
        array_pop($lines);
        $entries = [];
        foreach (array_slice($lines, -200) as $line) {
            $line = rtrim($line, "\r");
            if ($line === '') {
                continue;
            }
            $timestamp = false;
            if (preg_match('/^(?:[0-9]+ )?<\d{1,3}>1\s+(\S+)/', $line, $match)) {
                $timestamp = strtotime($match[1]);
            }
            $entries[] = [
                'id' => 0,
                'category' => 'syslog',
                'actor' => 'syslog',
                'message' => substr($line, 0, 4096),
                'timestamp' => $timestamp === false ? (int) $stat['mtime'] : $timestamp,
                'time' => $timestamp === false ? 'unknown' : gmdate('Y-m-d H:i:s', $timestamp),
            ];
        }
        return $entries;
    } finally {
        fclose($file);
    }
}
