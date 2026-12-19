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
            <h2>Recent runs</h2>
            <p>Shows up to 100 runs and 500 recent notes. No executor is implemented; runs appear here only when a future executor records them. Do not put credentials in notes.</p>
            <?php if (!$runs): ?><p>No recorded runs.</p><?php else: ?>
                <?php foreach ($runs as $run): ?>
                    <article class="draft">
                        <h3>Run #<?= (int) $run['id'] ?> / <?= h($run['status']) ?></h3>
                        <p><?= h($run['schedule']) ?>; <?= h($run['tenant'] . ' / ' . $run['device']) ?>; <?= h($run['started_at']) ?> UTC</p>
                        <?php foreach ($runNotes[$run['id']] ?? [] as $note): ?><p><?= h($note['time']) ?> UTC / <?= h($note['author']) ?>: <?= nl2br(h($note['body'])) ?></p><?php endforeach; ?>
                        <form method="post" action="/schedule">
                            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                            <input type="hidden" name="action" value="note">
                            <input type="hidden" name="run_id" value="<?= (int) $run['id'] ?>">
                            <label>Run note <textarea name="note" maxlength="4000" required></textarea></label>
                            <button type="submit">Add note</button>
                        </form>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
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
    <?php elseif ($path === '/logs'): ?>
        <section>
            <h2>Recent logs</h2>
            <p>Up to 200 recent entries. Tenant and device filters exclude events without a target, including proxy and external syslog entries.</p>
            <?php if (!$syslogConfigured): ?><p>External syslog input is not configured.</p><?php endif; ?>
            <form method="get" action="/logs">
                <label>Category <select name="category">
                    <?php foreach (['all' => 'All logs', 'audit' => 'Audit', 'schedule' => 'Schedule', 'syslog' => 'External syslog'] as $value => $label): ?><option value="<?= h($value) ?>"<?= $logCategory === $value ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                </select></label>
                <label>Tenant <select name="tenant"><option value="">All tenants</option>
                    <?php foreach ($tenants as $tenant): ?><option value="<?= (int) $tenant['id'] ?>"<?= $logTenant === (int) $tenant['id'] ? ' selected' : '' ?>><?= h($tenant['name']) ?></option><?php endforeach; ?>
                </select></label>
                <label>FortiGate <select name="device"><option value="">All devices</option>
                    <?php foreach ($devices as $device): ?><option value="<?= (int) $device['id'] ?>"<?= $logDevice === (int) $device['id'] ? ' selected' : '' ?>><?= h($device['tenant'] . ' / ' . $device['name']) ?></option><?php endforeach; ?>
                </select></label>
                <button type="submit">Filter</button>
            </form>
            <?php if ($proxyUnavailable): ?><p class="error" role="status">Proxy access log is unavailable; authentication failures cannot be displayed.</p><?php endif; ?>
            <?php if ($syslogUnavailable): ?><p class="error" role="status">Configured syslog input is unavailable.</p><?php endif; ?>
            <?php if (!$logs): ?><p>No matching entries.</p><?php else: ?>
                <div class="table-wrap"><table>
                    <thead><tr><th>UTC</th><th>Category</th><th>Actor</th><th>Event</th></tr></thead>
                    <tbody><?php foreach ($logs as $entry): ?><tr><td><?= h($entry['time']) ?></td><td><?= h($entry['category']) ?></td><td><?= h($entry['actor']) ?></td><td><?= h($entry['message']) ?></td></tr><?php endforeach; ?></tbody>
                </table></div>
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
