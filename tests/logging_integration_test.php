<?php
declare(strict_types=1);
require __DIR__ . '/../src/inventory.php';
require __DIR__ . '/../src/schedules.php';
require __DIR__ . '/../src/logging.php';

$db = db();
$schema = 'fortiforge_log_test_' . bin2hex(random_bytes(6));
$db->exec("CREATE SCHEMA $schema");
try {
    $db->exec("SET search_path TO $schema");
    foreach (['/../db/init.sql', '/../db/migrations/001_schedule_drafts.sql'] as $file) {
        $db->exec(file_get_contents(__DIR__ . $file));
    }
    $tenantA = addTenant($db, ['name' => 'A']);
    $db->exec(file_get_contents(__DIR__ . '/../db/migrations/002_logging.sql'));
    $db->exec(file_get_contents(__DIR__ . '/../db/migrations/002_logging.sql'));
    if ((int) $db->query('SELECT count(*) FROM tenants')->fetchColumn() !== 1) {
        throw new RuntimeException('Logging migration did not preserve existing inventory.');
    }
    $tenantB = addTenant($db, ['name' => 'B']);
    $deviceA = addDevice($db, ['tenant_id' => $tenantA, 'name' => 'A1', 'management_url' => 'https://a.example', 'model' => 'Test', 'firmware' => '7']);
    $deviceB = addDevice($db, ['tenant_id' => $tenantB, 'name' => 'B1', 'management_url' => 'https://b.example', 'model' => 'Test', 'firmware' => '7']);
    $group = addCollection($db, ['kind' => 'group', 'name' => 'both', 'devices' => [$deviceA, $deviceB]]);
    $draft = addScheduleDraft($db, ['name' => 'Draft', 'operation' => 'backup', 'timing' => 'cron', 'cron' => '0 2 * * *', 'collections' => [$group]]);
    $event = recordLog($db, 'schedule', 'Created draft', 'test');
    attachScheduleTargets($db, $event['id'], $draft);
    if (count(readLogEntries($db, 'schedule', $tenantA, $deviceA)) !== 1
        || count(readLogEntries($db, 'schedule', $tenantB, $deviceB)) !== 1
        || count(readLogEntries($db, 'audit', $tenantA, null)) !== 0) {
        throw new RuntimeException('Schedule log target filtering failed.');
    }
    $run = $db->query("INSERT INTO schedule_runs (schedule_id, device_id, status) VALUES ($draft, $deviceB, 'failed') RETURNING id")->fetchColumn();
    transactional($db, function () use ($db, $run, $deviceB): void {
        addRunNote($db, ['run_id' => $run, 'note' => '<private note>'], 'test');
        $event = recordLog($db, 'schedule', "Added note to schedule run #$run", 'test');
        attachLogTargets($db, $event['id'], [$deviceB]);
    });
    $entries = readLogEntries($db, 'schedule', $tenantB, $deviceB);
    if (count($entries) !== 2 || str_contains(json_encode($entries), '<private note>')) {
        throw new RuntimeException('Run note audit or privacy failed.');
    }
    try {
        transactional($db, function () use ($db): void {
            addTenant($db, ['name' => 'rollback']);
            recordLog($db, 'audit', 'Should roll back', 'test');
            throw new RuntimeException('expected');
        });
        throw new RuntimeException('Expected transaction failure.');
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== 'expected') {
            throw $exception;
        }
    }
    if ((int) $db->query("SELECT count(*) FROM tenants WHERE name = 'rollback'")->fetchColumn() !== 0
        || (int) $db->query("SELECT count(*) FROM log_entries WHERE message = 'Should roll back'")->fetchColumn() !== 0) {
        throw new RuntimeException('Action and audit entry did not roll back together.');
    }
    $db->exec("DELETE FROM schedule_drafts WHERE id = $draft");
    if (count(readLogEntries($db, 'schedule', $tenantA, $deviceA)) !== 1) {
        throw new RuntimeException('Log targets did not survive draft deletion.');
    }
    echo "Logging database integration passed.\n";
} finally {
    $db->exec("DROP SCHEMA $schema CASCADE");
}
