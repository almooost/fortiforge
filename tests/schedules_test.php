<?php
declare(strict_types=1);
require __DIR__ . '/../src/inventory.php';
require __DIR__ . '/../src/schedules.php';

function expectInvalidSchedule(callable $fn): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException('Expected an invalid argument.');
}

foreach (['0 2 * * 0', '*/15 0-23/2 1,15 1-12 0-7', '59 23 31 12 7'] as $cron) {
    if (!validCron($cron)) {
        throw new RuntimeException("Valid cron rejected: $cron");
    }
}
foreach (['* * * *', '60 * * * *', '* 24 * * *', '* * 0 * *', '* * * 13 *', '* * * * 8', '*/0 * * * *', '10-2 * * * *', '@daily', '1,,2 * * * *', '1/999 * * * *'] as $cron) {
    if (validCron($cron)) {
        throw new RuntimeException("Invalid cron accepted: $cron");
    }
}

$now = new DateTimeImmutable('2030-01-01 00:00:00', new DateTimeZone('UTC'));
$base = ['name' => 'Maintenance', 'operation' => 'update', 'firmware' => '7.4.5', 'timing' => 'once', 'execute_at' => '2030-01-02T03:04', 'devices' => ['1', '1'], 'tenants' => ['2'], 'collections' => ['3'], 'backup_before' => 'on', 'email' => 'operator@example.test'];
$result = scheduleValues($base, $now);
if ($result['devices'] !== [1] || $result['tenants'] !== [2] || $result['collections'] !== [3]
    || $result['execute_at'] !== '2030-01-02 03:04:00+00:00'
    || $result['backup_before'] !== 'true' || $result['backup_after'] !== 'false') {
    throw new RuntimeException('Schedule fields were not normalized correctly.');
}
expectInvalidSchedule(fn() => scheduleValues(array_replace($base, ['execute_at' => '2029-12-31T23:59']), $now));
expectInvalidSchedule(fn() => scheduleValues(array_replace($base, ['execute_at' => '2030-02-30T00:00']), $now));
expectInvalidSchedule(fn() => scheduleValues(array_replace($base, ['devices' => [], 'tenants' => [], 'collections' => []]), $now));
expectInvalidSchedule(fn() => scheduleValues(array_replace($base, ['devices' => ['no']]), $now));
expectInvalidSchedule(fn() => scheduleValues(array_replace($base, ['email' => 'not-an-email']), $now));
expectInvalidSchedule(fn() => scheduleValues(array_replace($base, ['firmware' => '']), $now));
expectInvalidSchedule(fn() => scheduleValues(array_replace($base, ['operation' => 'backup']), $now));
$backupInput = array_replace($base, ['operation' => 'backup', 'timing' => 'cron', 'cron' => '0 2 * * 0']);
unset($backupInput['backup_before']);
$backup = scheduleValues($backupInput, $now);
if ($backup['firmware'] !== null || $backup['execute_at'] !== null || $backup['cron'] !== '0 2 * * 0' || $backup['backup_before'] !== 'false') {
    throw new RuntimeException('Backup draft fields were not normalized correctly.');
}
echo "Schedule draft validation passed.\n";
