# FortiForge

A dependency-free PHP starting point for a central FortiGate update and backup manager. The UI is intentionally minimal. Docker Compose runs PHP, PostgreSQL, Caddy and OpenBao in separate containers.

**Status: planning prototype, not a firewall management system.** You can add tenants, record devices manually, organize them into groups and tags, save schedule drafts, and inspect local audit and schedule logs. Drafts never execute. The dashboard and optional Prometheus endpoint reflect only manually entered records. No connection to a FortiGate is made.

**Do not use this prototype to manage production firewalls.** Schedule execution, updates, rollback, backups, notifications, user profiles, OpenBao integration and token storage, release/CVE feeds, import/export, Grafana, connectors, AI, and tenant-level authorization are not implemented. OpenBao starts sealed and is not used by the application. No passwords, firewall tokens or other secrets should be entered into the inventory.

## Screenshots

These screenshots use fictional inventory and logs. The example run was manually seeded for illustration; FortiForge does not execute schedules. Information and profile pages are placeholders.

![Overview with sample devices and firmware distribution](docs/screenshots/overview.png)

<details>
<summary>Settings</summary>

![Settings page with sample groups and tags](docs/screenshots/settings.png)
</details>

<details>
<summary>Schedules</summary>

![Schedule drafts and an illustrative run](docs/screenshots/schedules.png)
</details>

<details>
<summary>Logs</summary>

![Log viewer with fictional audit and schedule entries](docs/screenshots/logs.png)
</details>

<details>
<summary>Information</summary>

![Information page placeholder](docs/screenshots/information.png)
</details>

<details>
<summary>Profile</summary>

![Profile page placeholder](docs/screenshots/profile.png)
</details>

## Start

Requirements: Docker with the Compose plugin, and ports 80 and 443 available. All users of this prototype share one Caddy Basic Auth account and can see and modify all tenants.

1. Copy `.env.example` to `.env`. Set a long, unique `POSTGRES_PASSWORD`.
2. Generate a Caddy password hash with `docker run --rm -it caddy:2-alpine caddy hash-password`. Paste it as the single-quoted `CADDY_PASSWORD_HASH` value in `.env`, and set `CADDY_USERNAME`. Keep `.env` private.
3. Set `SITE_ADDRESS` to a hostname pointing at this host. `localhost` uses Caddy's local CA; other hostnames use Caddy's automatic HTTPS and require publicly reachable ports 80 and 443. Trust Caddy's local CA on clients if using `localhost`; do not bypass certificate validation.
4. Run `docker compose up --build -d`. Visit the HTTPS site and authenticate.

`docker compose down` stops the services without removing their named volumes. Back up the database and Caddy volumes using your own tested procedures; the project does not yet provide encrypted application backups. `.env` is ignored by Git, but is plaintext on disk: restrict its permissions and protect host and volume backups. OpenBao requires independent initialization, unsealing, access policies and secure transport before any future integration; its default container is isolated on the internal network, sealed and has no provisioned credentials.

## Inventory

In **Settings**, create a tenant, then add a device with its HTTPS management URL, model and current firmware version. Values are operator-supplied and may become stale. There is no edit or delete operation yet. Do not include credentials in URLs. A firewall's management interface should never be exposed publicly just for this prototype.

## Schedule drafts

In **Settings**, create groups or tags containing devices across tenants. On **Schedules**, save an update or backup draft targeting any combination of devices, tenants, groups and tags. One-time dates and five-field cron expressions use UTC. For update drafts, a desired firmware version, before/after backup choices and an optional notification email can be recorded. A saved draft can be deleted. Group and tag membership cannot yet be changed. Notes can be attached to recorded runs, but no runs can be generated until an executor exists. Notes are stored unencrypted in PostgreSQL; do not enter credentials or secrets.

These are inert records: no scheduler reads them, no target expansion occurs, and no updates, backups or notifications happen. Recurring cron accepts numeric fields with lists, ranges, `*` and `/` steps; named months, weekdays and cron shortcuts are not supported. The intended target set is the union of the selected devices and members of selected tenants, groups and tags, with duplicates removed; actual resolution and execution are not implemented.

### Upgrading an existing database

Initialization scripts run only for new PostgreSQL volumes. After backing up an existing database, recreate the database container to mount the migration and apply it before starting the updated app:

```sh
docker compose up -d db
docker compose exec -T db psql -v ON_ERROR_STOP=1 -U fortiforge -d fortiforge -f /docker-entrypoint-initdb.d/20-schedule-drafts.sql
docker compose exec -T db psql -v ON_ERROR_STOP=1 -U fortiforge -d fortiforge -f /docker-entrypoint-initdb.d/30-logging.sql
docker compose up --build -d
```

These migrations can be reapplied in order. Do not remove the PostgreSQL volume to upgrade.

## Logging

The **Logs** page shows up to 200 recent application, proxy, and optionally external syslog entries, with audit, schedule and syslog categories and tenant and device filters. Schedule targets are recorded as a snapshot at the time of the action, including members of selected groups and tenants; later membership changes do not rewrite history. Filters exclude events without a target, such as authentication failures and external syslog.

Audit entries record authenticated browser sessions, rejected CSRF or invalid requests, and successful inventory and draft changes. Schedule draft changes and added run notes also have schedule entries. The application stores these entries transactionally with successful changes in PostgreSQL. Run note contents are not copied into logs. Caddy records failed HTTP authentication as 401s; the log viewer reads only its current access log. An authenticated session is not an individual login: all users share the same proxy account, and metrics scrapes are not recorded as browser sessions. Caddy authentication happens on every request.

Caddy access logs omit request details and response headers, rotate at 10 MiB with three retained files, and are stored in the `access_logs` volume; the viewer reads only the last 512 KiB of the current file. Database logs have no automatic retention yet. Protect all log volumes and their backups, restrict access to the shared account, and arrange retention and monitoring appropriate to your environment. These logs are not tamper-proof. Application errors and container diagnostics are available through Docker logs but not all appear in the UI.

### Shipping to rsyslog or another collector

The optional Docker syslog logging driver can forward the app's event and diagnostic stream and Caddy's service diagnostics to an rsyslog or compatible collector. Configure a TLS-enabled receiver and a certificate matching its hostname, then set `SYSLOG_ADDRESS` to `tcp+tls://hostname:6514` and `SYSLOG_CA_CERT` to the CA certificate's **absolute path on the Docker daemon host**. Start with:

```sh
docker compose -f compose.yaml -f compose.syslog.yaml up --build -d
```

The Docker daemon needs network access to the receiver and permission to read the CA file. The sample does not configure mutual TLS. Driver or receiver failures can prevent startup or delivery; monitor the collector and Docker. Delivery is not guaranteed by the application, while committed application events remain in PostgreSQL. To revert, recreate the services with `docker compose -f compose.yaml up -d --force-recreate`.

The syslog driver does **not** forward Caddy's separate access file. To ship that file, configure rsyslog's `imfile` input or a compatible file shipper on the Docker host. Find the volume name with `docker compose config --volumes` and its host path with `docker volume inspect`; follow the shipper's rotation and TLS guidance. Avoid running a shipper with broader host access than needed. Do not expose an unauthenticated syslog listener to untrusted networks.

### Viewing external syslog

The optional `compose.syslog-input.yaml` mounts an `incoming_logs` volume read-only in the app. Start with `docker compose -f compose.yaml -f compose.syslog-input.yaml up --build -d`, find that volume's host path using `docker volume inspect`, and configure a host rsyslog `omfile` action or another trusted collector to append newline-delimited syslog messages to `syslog.log` there. The PHP image's `www-data` user is UID/GID 82: grant it read access with a restricted owner or group and traversable directories, rather than making logs world-readable. The collector, not FortiForge, is responsible for authenticating senders, transport security, rotation and retention. Avoid forwarding the same input back into itself.

The viewer reads at most the last 512 KiB and 200 complete lines of the current file, truncating displayed lines to 4096 bytes. RFC 5424 timestamps are shown in UTC; other timestamps are shown as unknown and sorted by the file's modification time. External messages are untrusted, may include sensitive content, and cannot be filtered by FortiForge tenant or device. Restrict collector inputs and access to the shared UI account. The input and output Compose overrides may be combined.

## Metrics

Set `METRICS_ENABLED=true` in `.env` and recreate the containers to enable `/metrics`. It uses the same Basic Auth as the UI and exposes aggregate inventory counts only. Keep the endpoint on a trusted network; configure Prometheus `basic_auth` and HTTPS CA verification. Metrics are not live firewall or task status. Zabbix and VictoriaMetrics can consume Prometheus-compatible metrics via their respective scraping integrations; Uptime Kuma can monitor the HTTPS endpoint with Basic Auth. These integrations have not been configured or verified in this prototype.

To extend the exporter, add documented, low-cardinality metrics in `public/index.php`, escape label values according to the Prometheus text format, and keep the endpoint authenticated. Do not export tokens, URLs or tenant identifiers.

## Code and extending

`public/index.php` handles requests and loads `src/view.php`; `src/actions.php` performs audited form actions; `src/inventory.php`, `src/schedules.php` and `src/logging.php` contain validation, database access and log readers. `db/init.sql` and `db/migrations/` initialize PostgreSQL on a new volume; `docker/` contains container configuration. Fork the repository, make a branch and use `docker compose up --build` to try changes. The application uses PHP core and PDO PostgreSQL, without Composer or frontend dependencies.

Run standalone checks with `php tests/inventory_test.php`, `php tests/schedules_test.php`, and `php tests/proxy_logs_test.php`. The `tests/*_integration_test.php` checks additionally need PDO PostgreSQL and the `POSTGRES_HOST`, `POSTGRES_DB`, `POSTGRES_USER`, and `POSTGRES_PASSWORD` environment variables. Run them only against a disposable test database: they create and remove uniquely named schemas and require schema-creation privileges.

Before adding device operations, design and review authentication and tenant isolation, least-privilege FortiGate API permissions, OpenBao policies and lifecycle, TLS verification, a durable and idempotent scheduler, encrypted backups and recovery, audit logging, and verified firmware/release data. Do not implement destructive firmware operations without a tested recovery plan.

Licensed under GPL-3.0-only; see [LICENSE](LICENSE).
