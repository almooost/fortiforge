<?php
declare(strict_types=1);
require __DIR__ . '/../src/inventory.php';

session_set_cookie_params(['secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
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

    $pages = ['/' => 'Overview', '/settings' => 'Settings', '/schedule' => 'Schedules', '/information' => 'Information', '/profile' => 'Profile'];
    if (!isset($pages[$path])) {
        http_response_code(404);
        exit('Not found');
    }
    if ($method !== 'GET' && !($method === 'POST' && $path === '/settings')) {
        header('Allow: ' . ($path === '/settings' ? 'GET, POST' : 'GET'));
        http_response_code(405);
        exit('Method not allowed');
    }

    $db = db();
    $error = '';
    if ($method === 'POST') {
        $token = $_POST['csrf'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
            http_response_code(403);
            exit('Invalid request token.');
        }
        try {
            $action = $_POST['action'] ?? '';
            if ($action === 'tenant') {
                addTenant($db, $_POST);
            } elseif ($action === 'device') {
                addDevice($db, $_POST);
            } else {
                throw new InvalidArgumentException('Unknown action.');
            }
            header('Location: /settings', true, 303);
            exit;
        } catch (InvalidArgumentException $exception) {
            http_response_code(422);
            $error = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23505') {
                http_response_code(409);
                $error = 'That name already exists.';
            } elseif ($exception->getCode() === '23503') {
                http_response_code(422);
                $error = 'The selected tenant does not exist.';
            } else {
                throw $exception;
            }
        }
    }
    $tenants = $db->query('SELECT id, name FROM tenants ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    $devices = $db->query('SELECT d.name, d.model, d.firmware, d.management_url, t.name AS tenant FROM devices d JOIN tenants t ON t.id = d.tenant_id ORDER BY t.name, d.name')->fetchAll(PDO::FETCH_ASSOC);
    $versions = [];
    foreach ($devices as $device) {
        $versions[$device['firmware']] = ($versions[$device['firmware']] ?? 0) + 1;
    }
    arsort($versions);
} catch (Throwable $exception) {
    error_log((string) $exception);
    http_response_code(500);
    exit('The application could not process the request. Check server logs.');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($pages[$path]) ?> | FortiForge</title>
    <link rel="stylesheet" href="/style.css">
</head>
<body>
<header>
    <a class="brand" href="/">fortiforge <span>~</span></a>
    <nav aria-label="Main navigation">
        <?php foreach ($pages as $url => $label): ?>
            <a href="<?= h($url) ?>"<?= $path === $url ? ' aria-current="page"' : '' ?>><?= h(strtolower($label)) ?></a>
        <?php endforeach; ?>
    </nav>
</header>
<main>
    <p class="prompt">operator@fortiforge:~$ <?= h(strtolower($pages[$path])) ?></p>
    <h1><?= h($pages[$path]) ?></h1>
    <p class="notice">Inventory prototype. Values are entered manually; firewall operations and live status are not implemented.</p>
    <?php if ($path === '/'): ?>
        <section>
            <h2>Devices <span><?= count($devices) ?></span></h2>
            <?php if (!$devices): ?><p>No devices recorded. Add one in settings.</p>
            <?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>Tenant</th><th>Device</th><th>Model</th><th>Firmware</th></tr></thead>
                    <tbody><?php foreach ($devices as $device): ?><tr>
                        <td><?= h($device['tenant']) ?></td><td><?= h($device['name']) ?></td><td><?= h($device['model']) ?></td><td><?= h($device['firmware']) ?></td>
                    </tr><?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <section>
            <h2>Recorded firmware distribution</h2>
            <?php if (!$versions): ?><p>No firmware data available.</p>
            <?php else: ?>
                <?php $colors = ['#76d7c4', '#e8b86d', '#a6a4ef', '#e88e91', '#86b9e8', '#b6d685']; $offset = 0.0; ?>
                <div class="distribution">
                    <svg viewBox="0 0 42 42" role="img" aria-label="Firmware distribution; details follow">
                        <?php $i = 0; foreach ($versions as $version => $count): $percent = $count * 100 / count($devices); ?>
                            <circle cx="21" cy="21" r="15.9155" fill="none" stroke="<?= $colors[$i % count($colors)] ?>" stroke-width="8" stroke-dasharray="<?= sprintf('%.4F %.4F', $percent, 100 - $percent) ?>" stroke-dashoffset="<?= sprintf('%.4F', -$offset) ?>" transform="rotate(-90 21 21)"/>
                        <?php $offset += $percent; $i++; endforeach; ?>
                    </svg>
                    <ul><?php $i = 0; foreach ($versions as $version => $count): ?>
                        <li><svg viewBox="0 0 10 10" aria-hidden="true"><rect width="10" height="10" fill="<?= $colors[$i % count($colors)] ?>"/></svg> <?= h((string) $version) ?>: <?= $count ?></li>
                    <?php $i++; endforeach; ?></ul>
                </div>
            <?php endif; ?>
        </section>
        <section><h2>Recent runs</h2><p>Task execution is not implemented.</p></section>
        <section><h2>Mature releases &amp; CVEs</h2><p>No release or advisory feed is configured.</p></section>
    <?php elseif ($path === '/settings'): ?>
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif; ?>
        <section>
            <h2>Add tenant</h2>
            <form method="post" action="/settings">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="tenant">
                <label>Name <input name="name" maxlength="120" required></label>
                <button type="submit">Add tenant</button>
            </form>
        </section>
        <section>
            <h2>Add FortiGate</h2>
            <?php if (!$tenants): ?><p>Create a tenant first.</p><?php else: ?>
            <form method="post" action="/settings">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="device">
                <label>Tenant <select name="tenant_id" required><?php foreach ($tenants as $tenant): ?><option value="<?= h((string) $tenant['id']) ?>"><?= h($tenant['name']) ?></option><?php endforeach; ?></select></label>
                <label>Name <input name="name" maxlength="120" required></label>
                <label>Management URL <input type="url" name="management_url" maxlength="2048" placeholder="https://firewall.example" required></label>
                <label>Model <input name="model" maxlength="120" required></label>
                <label>Firmware <input name="firmware" maxlength="120" required></label>
                <button type="submit">Add device</button>
            </form>
            <?php endif; ?>
        </section>
        <section><h2>Connectors</h2><p>Credentials, connectors and OpenBao integration are not implemented. Do not enter secrets.</p></section>
    <?php elseif ($path === '/schedule'): ?>
        <section><h2>Update and backup schedules</h2><p>Scheduling, updates, backups and notifications are not implemented.</p></section>
    <?php elseif ($path === '/information'): ?>
        <section><h2>FortiOS releases and advisories</h2><p>Release notes, recommendations and CVE feeds are not implemented. Consult Fortinet's official sources.</p></section>
    <?php else: ?>
        <section><h2>Personal settings</h2><p>Personal accounts and profiles are not implemented. Access is shared through the proxy.</p></section>
    <?php endif; ?>
</main>
<footer>fortiforge / inventory prototype</footer>
</body>
</html>
