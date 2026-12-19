# FortiForge

A dependency-free PHP starting point for a central FortiGate update and backup manager. The UI is intentionally minimal. Docker Compose runs PHP, PostgreSQL, Caddy and OpenBao in separate containers.

**Status: planning prototype, not a firewall management system.** You can add tenants, record devices manually, organize them into groups and tags, and save schedule drafts. Drafts never execute. The dashboard and optional Prometheus endpoint reflect only manually entered records. No connection to a FortiGate is made.

**Do not use this prototype to manage production firewalls.** Schedule execution, updates, rollback, backups, notifications, user profiles, OpenBao integration and token storage, release/CVE feeds, import/export, Grafana, connectors, AI, and tenant-level authorization are not implemented. OpenBao starts sealed and is not used by the application. No passwords, firewall tokens or other secrets should be entered into the inventory.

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

In **Settings**, create groups or tags containing devices across tenants. On **Schedules**, save an update or backup draft targeting any combination of devices, tenants, groups and tags. One-time dates and five-field cron expressions use UTC. For update drafts, a desired firmware version, before/after backup choices and an optional notification email can be recorded. A saved draft can be deleted. Group and tag membership cannot yet be changed.

These are inert records: no scheduler reads them, no target expansion occurs, and no updates, backups or notifications happen. Recurring cron accepts numeric fields with lists, ranges, `*` and `/` steps; named months, weekdays and cron shortcuts are not supported. The intended target set is the union of the selected devices and members of selected tenants, groups and tags, with duplicates removed; actual resolution and execution are not implemented.

### Upgrading an existing database

Initialization scripts run only for new PostgreSQL volumes. After backing up an existing database, recreate the database container to mount the migration and apply it before starting the updated app:

```sh
docker compose up -d db
docker compose exec -T db psql -v ON_ERROR_STOP=1 -U fortiforge -d fortiforge -f /docker-entrypoint-initdb.d/20-schedule-drafts.sql
docker compose up --build -d
```

The migration can be reapplied. Do not remove the PostgreSQL volume to upgrade.

## Metrics

Set `METRICS_ENABLED=true` in `.env` and recreate the containers to enable `/metrics`. It uses the same Basic Auth as the UI and exposes aggregate inventory counts only. Keep the endpoint on a trusted network; configure Prometheus `basic_auth` and HTTPS CA verification. Metrics are not live firewall or task status. Zabbix and VictoriaMetrics can consume Prometheus-compatible metrics via their respective scraping integrations; Uptime Kuma can monitor the HTTPS endpoint with Basic Auth. These integrations have not been configured or verified in this prototype.

To extend the exporter, add documented, low-cardinality metrics in `public/index.php`, escape label values according to the Prometheus text format, and keep the endpoint authenticated. Do not export tokens, URLs or tenant identifiers.

## Code and extending

`public/index.php` handles routes and forms; `src/inventory.php` and `src/schedules.php` contain validation and database access; `db/init.sql` and `db/migrations/` initialize PostgreSQL on a new volume; `docker/` contains container configuration. Fork the repository, make a branch and use `docker compose up --build` to try changes. The application uses PHP core and PDO PostgreSQL, without Composer or frontend dependencies.

Run the standalone checks with `php tests/inventory_test.php` and `php tests/schedules_test.php`. `tests/schedules_integration_test.php` additionally needs PDO PostgreSQL and the `POSTGRES_HOST`, `POSTGRES_DB`, `POSTGRES_USER`, and `POSTGRES_PASSWORD` environment variables. Run it only against a disposable test database: it creates and removes a uniquely named schema and requires schema-creation privileges.

Before adding device operations, design and review authentication and tenant isolation, least-privilege FortiGate API permissions, OpenBao policies and lifecycle, TLS verification, a durable and idempotent scheduler, encrypted backups and recovery, audit logging, and verified firmware/release data. Do not implement destructive firmware operations without a tested recovery plan.

Licensed under GPL-3.0-only; see [LICENSE](LICENSE).
