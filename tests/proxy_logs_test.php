<?php
declare(strict_types=1);
require __DIR__ . '/../src/logging.php';

$path = tempnam(sys_get_temp_dir(), 'fortiforge-log-');
try {
    file_put_contents($path, "{\"ts\":1730000000,\"status\":200}\ninvalid\n{\"ts\":1730000001,\"status\":401}\n");
    $all = readProxyEntries($path, false);
    $failures = readProxyEntries($path, true);
    if (count($all) !== 2 || count($failures) !== 1 || $failures[0]['message'] !== 'Authentication rejected (HTTP 401)') {
        throw new RuntimeException('Proxy log parsing or audit filtering failed.');
    }
} finally {
    unlink($path);
}
if (readProxyEntries($path, false) !== null) {
    throw new RuntimeException('Missing proxy logs must be reported as unavailable.');
}
$path = tempnam(sys_get_temp_dir(), 'fortiforge-syslog-');
try {
    file_put_contents($path, "<34>1 2026-01-02T03:04:05Z host app - - - <untrusted>\nplain syslog line\nincomplete");
    $syslog = readSyslogEntries($path);
    if (count($syslog) !== 2 || $syslog[0]['time'] !== '2026-01-02 03:04:05'
        || $syslog[1]['time'] !== 'unknown' || !str_contains($syslog[0]['message'], '<untrusted>')) {
        throw new RuntimeException('External syslog parsing failed.');
    }
} finally {
    unlink($path);
}
echo "Proxy log parsing passed.\n";
