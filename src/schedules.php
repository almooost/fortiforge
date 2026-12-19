<?php
declare(strict_types=1);

function selectedIds(array $input, string $key): array
{
    $values = $input[$key] ?? [];
    if (!is_array($values) || count($values) > 1000) {
        throw new InvalidArgumentException('Invalid target selection.');
    }
    $ids = [];
    foreach ($values as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Invalid target selection.');
        }
        $ids[$id] = $id;
    }
    return array_values($ids);
}

function validCron(string $expression): bool
{
    $fields = preg_split('/\s+/', trim($expression));
    if (count($fields) !== 5) {
        return false;
    }
    $limits = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];
    foreach ($fields as $index => $field) {
        [$min, $max] = $limits[$index];
        foreach (explode(',', $field) as $part) {
            if (!preg_match('/^(\*|[0-9]{1,2}(?:-[0-9]{1,2})?)(?:\/([0-9]{1,3}))?$/D', $part, $match)) {
                return false;
            }
            if (isset($match[2]) && ((int) $match[2] < 1 || (int) $match[2] > $max - $min + 1)) {
                return false;
            }
            if ($match[1] !== '*') {
                $bounds = array_map('intval', explode('-', $match[1]));
                if ($bounds[0] < $min || $bounds[0] > $max
                    || (isset($bounds[1]) && ($bounds[1] < $bounds[0] || $bounds[1] > $max))) {
                    return false;
                }
            }
        }
    }
    return true;
}

function scheduleValues(array $input, ?DateTimeImmutable $now = null): array
{
    $operation = $input['operation'] ?? null;
    $timing = $input['timing'] ?? null;
    if (!in_array($operation, ['update', 'backup'], true) || !in_array($timing, ['once', 'cron'], true)) {
        throw new InvalidArgumentException('Choose an operation and timing.');
    }
    if ($operation === 'backup' && (isset($input['backup_before']) || isset($input['backup_after']))) {
        throw new InvalidArgumentException('Before and after backups apply only to updates.');
    }
    $firmware = $operation === 'update' ? requiredText($input, 'firmware') : null;
    $executeAt = null;
    $cron = null;
    if ($timing === 'once') {
        $raw = requiredText($input, 'execute_at', 16);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i') !== $raw || $date <= ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))) {
            throw new InvalidArgumentException('Enter a future date and time in UTC.');
        }
        $executeAt = $date->format('Y-m-d H:i:sP');
    } else {
        $cron = requiredText($input, 'cron', 120);
        if (!validCron($cron)) {
            throw new InvalidArgumentException('Enter a valid five-field cron expression.');
        }
    }
    $email = $input['email'] ?? '';
    if (!is_string($email) || strlen(trim($email)) > 254 || (trim($email) !== '' && !filter_var(trim($email), FILTER_VALIDATE_EMAIL))) {
        throw new InvalidArgumentException('Enter a valid notification email.');
    }
    $devices = selectedIds($input, 'devices');
    $tenants = selectedIds($input, 'tenants');
    $collections = selectedIds($input, 'collections');
    if (!$devices && !$tenants && !$collections) {
        throw new InvalidArgumentException('Select at least one target.');
    }
    return [
        'name' => requiredText($input, 'name'),
        'operation' => $operation,
        'firmware' => $firmware,
        'timing' => $timing,
        'execute_at' => $executeAt,
        'cron' => $cron,
        'backup_before' => $operation === 'update' && isset($input['backup_before']) ? 'true' : 'false',
        'backup_after' => $operation === 'update' && isset($input['backup_after']) ? 'true' : 'false',
        'email' => trim($email) === '' ? null : trim($email),
        'devices' => $devices,
        'tenants' => $tenants,
        'collections' => $collections,
    ];
}

function addCollection(PDO $db, array $input): void
{
    $kind = $input['kind'] ?? null;
    if (!in_array($kind, ['group', 'tag'], true)) {
        throw new InvalidArgumentException('Choose a group or tag.');
    }
    $name = requiredText($input, 'name');
    $devices = selectedIds($input, 'devices');
    if (!$devices) {
        throw new InvalidArgumentException('Select at least one device.');
    }
    $db->beginTransaction();
    try {
        $statement = $db->prepare('INSERT INTO collections (kind, name) VALUES (:kind, :name) RETURNING id');
        $statement->execute(['kind' => $kind, 'name' => $name]);
        $collection = $statement->fetchColumn();
        $statement = $db->prepare('INSERT INTO collection_devices (collection_id, device_id) VALUES (:collection, :device)');
        foreach ($devices as $device) {
            $statement->execute(['collection' => $collection, 'device' => $device]);
        }
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollBack();
        throw $exception;
    }
}

function addScheduleDraft(PDO $db, array $input): void
{
    $values = scheduleValues($input);
    $devices = $values['devices'];
    $tenants = $values['tenants'];
    $collections = $values['collections'];
    unset($values['devices'], $values['tenants'], $values['collections']);
    $db->beginTransaction();
    try {
        $statement = $db->prepare('INSERT INTO schedule_drafts (name, operation, firmware, timing, execute_at, cron, backup_before, backup_after, email)
            VALUES (:name, :operation, :firmware, :timing, :execute_at, :cron, :backup_before, :backup_after, :email) RETURNING id');
        $statement->execute($values);
        $schedule = $statement->fetchColumn();
        foreach ([
            ['INSERT INTO schedule_draft_devices (schedule_id, device_id) VALUES (:schedule, :target)', $devices],
            ['INSERT INTO schedule_draft_tenants (schedule_id, tenant_id) VALUES (:schedule, :target)', $tenants],
            ['INSERT INTO schedule_draft_collections (schedule_id, collection_id) VALUES (:schedule, :target)', $collections],
        ] as [$query, $targets]) {
            $statement = $db->prepare($query);
            foreach ($targets as $target) {
                $statement->execute(['schedule' => $schedule, 'target' => $target]);
            }
        }
        $db->commit();
    } catch (Throwable $exception) {
        $db->rollBack();
        throw $exception;
    }
}
