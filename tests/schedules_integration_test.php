<?php
declare(strict_types=1);
require __DIR__ . '/../src/inventory.php';
require __DIR__ . '/../src/schedules.php';

$db = db();
$schema = 'fortiforge_test_' . bin2hex(random_bytes(6));
$db->exec("CREATE SCHEMA $schema");
try {
    $db->exec("SET search_path TO $schema");
    $db->exec(file_get_contents(__DIR__ . '/../db/init.sql'));
    addTenant($db, ['name' => 'Tenant A']);
    $migration = file_get_contents(__DIR__ . '/../db/migrations/001_schedule_drafts.sql');
    $db->exec($migration);
    $db->exec($migration);

    if ((int) $db->query('SELECT count(*) FROM tenants')->fetchColumn() !== 1) {
        throw new RuntimeException('Migration did not preserve existing inventory.');
    }
    addTenant($db, ['name' => 'Tenant B']);
    $tenants = $db->query('SELECT id FROM tenants ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tenants as $index => $tenant) {
        addDevice($db, ['tenant_id' => $tenant, 'name' => 'Device ' . $index, 'management_url' => 'https://firewall.example', 'model' => 'Test', 'firmware' => '7.4']);
    }
    $devices = $db->query('SELECT id FROM devices ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    addCollection($db, ['kind' => 'group', 'name' => 'Cross-tenant', 'devices' => $devices]);
    $collection = $db->query('SELECT id FROM collections')->fetchColumn();
    if ((int) $db->query('SELECT count(*) FROM collection_devices')->fetchColumn() !== 2) {
        throw new RuntimeException('Cross-tenant group membership was not saved.');
    }
    $input = ['name' => 'Maintenance', 'operation' => 'update', 'firmware' => '7.4.5', 'timing' => 'cron', 'cron' => '0 2 * * 0', 'devices' => [$devices[0]], 'tenants' => [$tenants[1]], 'collections' => [$collection], 'backup_before' => 'on'];
    addScheduleDraft($db, $input);
    $row = $db->query("SELECT cron, CASE WHEN backup_before AND NOT backup_after THEN 'correct' ELSE 'wrong' END AS backups FROM schedule_drafts")->fetch(PDO::FETCH_ASSOC);
    if ($row['cron'] !== '0 2 * * 0' || $row['backups'] !== 'correct') {
        throw new RuntimeException('Schedule details were not saved.');
    }
    foreach (['schedule_draft_devices', 'schedule_draft_tenants', 'schedule_draft_collections'] as $table) {
        if ((int) $db->query("SELECT count(*) FROM $table")->fetchColumn() !== 1) {
            throw new RuntimeException("Target was not saved in $table.");
        }
    }
    try {
        addScheduleDraft($db, array_replace($input, ['devices' => ['999999999']]));
        throw new RuntimeException('A nonexistent device was accepted.');
    } catch (PDOException $exception) {
        if ($exception->getCode() !== '23503') {
            throw $exception;
        }
    }
    if ((int) $db->query('SELECT count(*) FROM schedule_drafts')->fetchColumn() !== 1) {
        throw new RuntimeException('Failed schedule was not rolled back.');
    }
    try {
        addCollection($db, ['kind' => 'tag', 'name' => 'Invalid', 'devices' => ['999999999']]);
        throw new RuntimeException('A nonexistent group member was accepted.');
    } catch (PDOException $exception) {
        if ($exception->getCode() !== '23503') {
            throw $exception;
        }
    }
    if ((int) $db->query('SELECT count(*) FROM collections')->fetchColumn() !== 1) {
        throw new RuntimeException('Failed group was not rolled back.');
    }
    echo "Schedule database integration passed.\n";
} finally {
    $db->exec("DROP SCHEMA $schema CASCADE");
}
