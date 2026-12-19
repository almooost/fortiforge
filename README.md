# FortiForge

A dependency-free PHP starting point for a central FortiGate update and backup manager. The UI is intentionally minimal. Docker Compose runs PHP, PostgreSQL, Caddy and OpenBao in separate containers.

**Status: inventory prototype, not a firewall management system.** You can add tenants and record device addresses, models and firmware versions manually. The dashboard and optional Prometheus endpoint reflect only these manually entered records. No connection to a FortiGate is made.

**Do not use this prototype to manage production firewalls.** Scheduling, updates, rollback, backups, notifications, user profiles, OpenBao integration and token storage, release/CVE feeds, import/export, Grafana, connectors, AI, and tenant-level authorization are not implemented. OpenBao starts sealed and is not used by the application. No passwords, firewall tokens or other secrets should be entered into the inventory.

## Start

Requirements: Docker with the Compose plugin, and ports 80 and 443 available. All users of this prototype share one Caddy Basic Auth account and can see and modify all tenants.

1. Copy `.env.example` to `.env`. Set a long, unique `POSTGRES_PASSWORD`.
2. Generate a Caddy password hash with `docker run --rm -it caddy:2-alpine caddy hash-password`. Paste it as the single-quoted `CADDY_PASSWORD_HASH` value in `.env`, and set `CADDY_USERNAME`. Keep `.env` private.
3. Set `SITE_ADDRESS` to a hostname pointing at this host. `localhost` uses Caddy's local CA; other hostnames use Caddy's automatic HTTPS and require publicly reachable ports 80 and 443. Trust Caddy's local CA on clients if using `localhost`; do not bypass certificate validation.
4. Run `docker compose up --build -d`. Visit the HTTPS site and authenticate.

`docker compose down` stops the services without removing their named volumes. Back up the database and Caddy volumes using your own tested procedures; the project does not yet provide encrypted application backups. `.env` is ignored by Git, but is plaintext on disk: restrict its permissions and protect host and volume backups. OpenBao requires independent initialization, unsealing, access policies and secure transport before any future integration; its default container is isolated on the internal network, sealed and has no provisioned credentials.

## Inventory

In **Settings**, create a tenant, then add a device with its HTTPS management URL, model and current firmware version. Values are operator-supplied and may become stale. There is no edit or delete operation yet. Do not include credentials in URLs. A firewall's management interface should never be exposed publicly just for this prototype.

## Metrics

Set `METRICS_ENABLED=true` in `.env` and recreate the containers to enable `/metrics`. It uses the same Basic Auth as the UI and exposes aggregate inventory counts only. Keep the endpoint on a trusted network; configure Prometheus `basic_auth` and HTTPS CA verification. Metrics are not live firewall or task status. Zabbix and VictoriaMetrics can consume Prometheus-compatible metrics via their respective scraping integrations; Uptime Kuma can monitor the HTTPS endpoint with Basic Auth. These integrations have not been configured or verified in this prototype.

To extend the exporter, add documented, low-cardinality metrics in `public/index.php`, escape label values according to the Prometheus text format, and keep the endpoint authenticated. Do not export tokens, URLs or tenant identifiers.

## Code and extending

`public/index.php` handles routes and forms; `src/inventory.php` contains validation and database access; `db/init.sql` initializes PostgreSQL on a new volume; `docker/` contains container configuration. Fork the repository, make a branch and use `docker compose up --build` to try changes. The application uses PHP core and PDO PostgreSQL, without Composer or frontend dependencies.

Before adding device operations, design and review authentication and tenant isolation, least-privilege FortiGate API permissions, OpenBao policies and lifecycle, TLS verification, a durable and idempotent scheduler, encrypted backups and recovery, audit logging, and verified firmware/release data. Do not implement destructive firmware operations without a tested recovery plan.

Licensed under GPL-3.0-only; see [LICENSE](LICENSE).
