<?php
declare(strict_types=1);
require __DIR__ . '/../src/inventory.php';
require __DIR__ . '/../src/schedules.php';
require __DIR__ . '/../src/logging.php';
require __DIR__ . '/../src/actions.php';

$db = db();
$schema = 'fortiforge_action_test_' . bin2hex(random_bytes(6));
$db->exec("CREATE SCHEMA $schema");
try {
    $db->exec("SET search_path TO $schema");
    foreach (['/../db/init.sql', '/../db/migrations/001_schedule_drafts.sql', '/../db/migrations/002_logging.sql'] as $file) {
        $db->exec(file_get_contents(__DIR__ . $file));
    }

    $event = performAction($db, '/settings', ['action' => 'tenant', 'name' => 'Tenant'], 'operator');
    $tenant = (int) $db->query('SELECT id FROM tenants')->fetchColumn();
    if (count($event) !== 1 || $event[0]['message'] !== "Created tenant #$tenant") {
        throw new RuntimeException('Tenant action was not audited.');
    }
    performAction($db, '/settings', ['action' => 'device', 'tenant_id' => $tenant, 'name' => 'Device', 'management_url' => 'https://device.example', 'model' => 'Test', 'firmware' => '7.4'], 'operator');
    $device = (int) $db->query('SELECT id FROM devices')->fetchColumn();
    performAction($db, '/settings', ['action' => 'collection', 'kind' => 'group', 'name' => 'Group', 'devices' => [$device]], 'operator');
    $collection = (int) $db->query('SELECT id FROM collections')->fetchColumn();
    $events = performAction($db, '/schedule', ['action' => 'draft', 'name' => 'Draft', 'operation' => 'backup', 'timing' => 'cron', 'cron' => '0 2 * * *', 'collections' => [$collection]], 'operator');
    $draft = (int) $db->query('SELECT id FROM schedule_drafts')->fetchColumn();
    if (array_column($events, 'category') !== ['audit', 'schedule']
        || count(readLogEntries($db, 'schedule', $tenant, $device)) !== 1) {
        throw new RuntimeException('Draft action did not record both categories and targets.');
    }
    $run = $db->query("INSERT INTO schedule_runs (schedule_id, device_id, status) VALUES ($draft, $device, 'failed') RETURNING id")->fetchColumn();
    $events = performAction($db, '/schedule', ['action' => 'note', 'run_id' => $run, 'note' => 'Private note'], 'operator');
    if (array_column($events, 'category') !== ['audit', 'schedule'] || str_contains(json_encode($events), 'Private note')) {
        throw new RuntimeException('Note action did not preserve audit categories or privacy.');
    }
    performAction($db, '/schedule', ['action' => 'delete', 'id' => $draft], 'operator');
    if ((int) $db->query('SELECT count(*) FROM schedule_drafts')->fetchColumn() !== 0
        || count(readLogEntries($db, 'schedule', $tenant, $device)) !== 3) {
        throw new RuntimeException('Draft deletion did not preserve target history.');
    }

    try {
        performAction($db, '/settings', ['action' => 'tenant', 'name' => 'Must roll back'], str_repeat('x', 121));
        throw new RuntimeException('Expected an audit write failure.');
    } catch (PDOException $exception) {
        if ($exception->getCode() !== '22001') {
            throw $exception;
        }
    }
    if ((int) $db->query("SELECT count(*) FROM tenants WHERE name = 'Must roll back'")->fetchColumn() !== 0) {
        throw new RuntimeException('Action was not rolled back when auditing failed.');
    }
    try {
        performAction($db, '/settings', ['action' => 'draft'], 'operator');
        throw new RuntimeException('An action was accepted on the wrong page.');
    } catch (InvalidArgumentException $exception) {
        if ($exception->getMessage() !== 'Unknown action.') {
            throw $exception;
        }
    }
    echo "Action and audit integration passed.\n";
} finally {
    $db->exec("DROP SCHEMA $schema CASCADE");
}
