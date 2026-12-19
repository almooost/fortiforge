<?php
declare(strict_types=1);
require __DIR__ . '/../src/inventory.php';
require __DIR__ . '/../src/schedules.php';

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
    if ($method !== 'GET' && !($method === 'POST' && in_array($path, ['/settings', '/schedule'], true))) {
        header('Allow: ' . (in_array($path, ['/settings', '/schedule'], true) ? 'GET, POST' : 'GET'));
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
            if ($path === '/settings' && $action === 'tenant') {
                addTenant($db, $_POST);
            } elseif ($path === '/settings' && $action === 'device') {
                addDevice($db, $_POST);
            } elseif ($path === '/settings' && $action === 'collection') {
                addCollection($db, $_POST);
            } elseif ($path === '/schedule' && $action === 'draft') {
                addScheduleDraft($db, $_POST);
            } elseif ($path === '/schedule' && $action === 'delete') {
                $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    throw new InvalidArgumentException('Invalid draft.');
                }
                $statement = $db->prepare('DELETE FROM schedule_drafts WHERE id = :id');
                $statement->execute(['id' => $id]);
                if ($statement->rowCount() !== 1) {
                    throw new InvalidArgumentException('Draft does not exist.');
                }
            } else {
                throw new InvalidArgumentException('Unknown action.');
            }
            header('Location: ' . $path, true, 303);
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
    if ($path === '/schedule') {
        $drafts = $db->query("SELECT id, name, operation, firmware, timing, to_char(execute_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') AS execute_at, cron, CASE WHEN backup_before THEN 'yes' ELSE 'no' END AS backup_before, CASE WHEN backup_after THEN 'yes' ELSE 'no' END AS backup_after, email FROM schedule_drafts ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $targets = $db->query("SELECT sd.schedule_id, 'Device: ' || t.name || ' / ' || d.name AS target FROM schedule_draft_devices sd JOIN devices d ON d.id = sd.device_id JOIN tenants t ON t.id = d.tenant_id
            UNION ALL SELECT st.schedule_id, 'Tenant: ' || t.name FROM schedule_draft_tenants st JOIN tenants t ON t.id = st.tenant_id
            UNION ALL SELECT sc.schedule_id, initcap(c.kind) || ': ' || c.name FROM schedule_draft_collections sc JOIN collections c ON c.id = sc.collection_id ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($targets as $target) {
            $draftTargets[$target['schedule_id']][] = $target['target'];
        }
    }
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
    <p class="notice">Prototype: inventory is entered manually. Schedule drafts never run; firewall operations and live status are not implemented.</p>
    <?php if ($error !== ''): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif; ?>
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
        <section>
            <h2>Groups and tags</h2>
            <p>Groups and tags can include devices from multiple tenants. Membership cannot be edited yet.</p>
            <?php if ($collections): ?><ul><?php foreach ($collections as $collection): ?><li><?= h(ucfirst($collection['kind'])) ?>: <?= h($collection['name']) ?> (<?= (int) $collection['members'] ?> devices)</li><?php endforeach; ?></ul><?php endif; ?>
            <?php if (!$devices): ?><p>Add a device first.</p><?php else: ?>
            <form method="post" action="/settings">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="collection">
                <label>Type <select name="kind"><option value="group">Group</option><option value="tag">Tag</option></select></label>
                <label>Name <input name="name" maxlength="120" required></label>
                <fieldset><legend>Devices</legend>
                    <?php foreach ($devices as $device): ?><label class="choice"><input type="checkbox" name="devices[]" value="<?= h((string) $device['id']) ?>"> <?= h($device['tenant'] . ' / ' . $device['name']) ?></label><?php endforeach; ?>
                </fieldset>
                <button type="submit">Add group or tag</button>
            </form>
            <?php endif; ?>
        </section>
        <section><h2>Connectors</h2><p>Credentials, connectors and OpenBao integration are not implemented. Do not enter secrets.</p></section>
    <?php elseif ($path === '/schedule'): ?>
        <section>
            <h2>Schedule drafts</h2>
            <p>Drafts are saved for planning only. There is no scheduler, execution, backup or email delivery. All dates and cron expressions are UTC.</p>
            <?php if (!$drafts): ?><p>No schedule drafts.</p><?php else: ?>
                <?php foreach ($drafts as $draft): ?>
                    <article class="draft">
                        <h3><?= h($draft['name']) ?> <small>draft / never runs</small></h3>
                        <p><?= h(ucfirst($draft['operation'])) ?><?= $draft['firmware'] !== null ? ' to ' . h($draft['firmware']) : '' ?>;
                            <?= $draft['timing'] === 'once' ? h($draft['execute_at']) . ' UTC' : h($draft['cron']) . ' UTC' ?></p>
                        <p>Targets: <?= h(implode(', ', $draftTargets[$draft['id']] ?? [])) ?></p>
                        <?php if ($draft['operation'] === 'update'): ?><p>Backup before: <?= h($draft['backup_before']) ?>; after: <?= h($draft['backup_after']) ?></p><?php endif; ?>
                        <?php if ($draft['email'] !== null): ?><p>Notification address (not active): <?= h($draft['email']) ?></p><?php endif; ?>
                        <form method="post" action="/schedule">
                            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= h((string) $draft['id']) ?>">
                            <button type="submit">Delete draft</button>
                        </form>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
        <section>
            <h2>Create draft</h2>
            <?php if (!$devices): ?><p>Add a device in settings first.</p><?php else: ?>
            <form method="post" action="/schedule">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="draft">
                <label>Name <input name="name" maxlength="120" required></label>
                <label>Operation <select name="operation"><option value="update">Update</option><option value="backup">Backup</option></select></label>
                <label>Target firmware (required for updates) <input name="firmware" maxlength="120"></label>
                <label>Timing <select name="timing"><option value="once">One time</option><option value="cron">Recurring cron</option></select></label>
                <label>One-time date and time (UTC) <input type="datetime-local" name="execute_at"></label>
                <label>Recurring cron (UTC; minute hour day month weekday) <input name="cron" maxlength="120" placeholder="0 2 * * 0"></label>
                <label class="choice"><input type="checkbox" name="backup_before"> Backup before update</label>
                <label class="choice"><input type="checkbox" name="backup_after"> Backup after update</label>
                <label>Notification email (not active) <input type="email" name="email" maxlength="254"></label>
                <fieldset><legend>Target devices</legend>
                    <?php foreach ($devices as $device): ?><label class="choice"><input type="checkbox" name="devices[]" value="<?= h((string) $device['id']) ?>"> <?= h($device['tenant'] . ' / ' . $device['name']) ?></label><?php endforeach; ?>
                </fieldset>
                <fieldset><legend>Target entire tenants</legend>
                    <?php foreach ($tenants as $tenant): ?><label class="choice"><input type="checkbox" name="tenants[]" value="<?= h((string) $tenant['id']) ?>"> <?= h($tenant['name']) ?></label><?php endforeach; ?>
                </fieldset>
                <?php if ($collections): ?><fieldset><legend>Target groups and tags</legend>
                    <?php foreach ($collections as $collection): ?><label class="choice"><input type="checkbox" name="collections[]" value="<?= h((string) $collection['id']) ?>"> <?= h(ucfirst($collection['kind']) . ': ' . $collection['name']) ?></label><?php endforeach; ?>
                </fieldset><?php endif; ?>
                <button type="submit">Save draft</button>
            </form>
            <?php endif; ?>
        </section>
    <?php elseif ($path === '/information'): ?>
        <section><h2>FortiOS releases and advisories</h2><p>Release notes, recommendations and CVE feeds are not implemented. Consult Fortinet's official sources.</p></section>
    <?php else: ?>
        <section><h2>Personal settings</h2><p>Personal accounts and profiles are not implemented. Access is shared through the proxy.</p></section>
    <?php endif; ?>
</main>
<footer>fortiforge / inventory prototype</footer>
</body>
</html>
