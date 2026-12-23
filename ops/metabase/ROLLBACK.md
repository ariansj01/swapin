# Metabase deployment rollback

This procedure preserves the Swaapin PHP application and its MariaDB data. Do not restore the production `swapin` database unless a separate data-corruption incident requires it.

1. Set `BACKUP_DIR` to the verified pre-change backup directory under `/root/swaapin-metabase-preflight/`.
2. Stop Metabase and PostgreSQL with `docker compose -f /opt/swaapin-metabase/docker-compose.yml stop metabase postgres`. Do not remove the PostgreSQL volume.
3. Restore the saved Nginx site config from `$BACKUP_DIR/nginx-active.conf` to `/etc/nginx/sites-available/swaapin.ir`. Keep backups outside `sites-enabled`.
4. Run `nginx -t`. Reload Nginx only if the test succeeds. If the test fails, immediately copy the backup again and investigate without reloading.
5. Confirm `https://swaapin.ir/`, `/auth/login`, `/listings/`, `/blog/`, and `/sitemap.xml` behave as before. Run all four repository SEO and production guard scripts.
6. Revert the Metabase Git commit in the authoritative repository once the live service is restored. The pre-change Git SHA is in `$BACKUP_DIR/git-head.txt`.
7. Optionally remove the dedicated `metabase_ro` account after verifying no other service uses it. No business data or MariaDB bind configuration needs to change for this deployment.

Swap and Docker can remain installed after a route rollback. They are isolated from Swaapin's application routing and MariaDB contents.

## Metabase image upgrade rollback

Use this section only for a Metabase image/configuration upgrade. It does not change Nginx, PHP, MariaDB or the Swaapin application. A lower Metabase version may not open an application database migrated by a newer image, so restoring the verified pre-upgrade PostgreSQL dump is required. Any Metabase edits made after that dump will be lost; record and review them before rollback.

1. Keep the pre-upgrade Compose file and root-only `pg_dump -Fc` archive under `/opt/swaapin-metabase/backups/manual/`. Confirm the archive with `pg_restore -l` and the existing `scripts/restore-test.sh` before starting the upgrade.
2. Stop only the Metabase service: `cd /opt/swaapin-metabase && docker compose stop metabase`. Leave PostgreSQL and Swaapin running.
3. Use the verified archive to restore `metabaseappdb`: terminate remaining connections to that application database, drop and recreate only that database as `metabase_app`, then `pg_restore --no-owner --no-acl` the archive. Confirm its dashboard, card and user counts before restarting. Never restore the business `swapin` database for an image rollback.
4. Restore the saved pre-upgrade Compose file with the old pinned image and run `docker compose up -d metabase`. Check `/api/health`, 15 Swaapin dashboards, 95 active questions, login, logout and the public `/meta/base/` route.
5. If any count or auth check fails, keep Metabase stopped and investigate the archived dump; the Swaapin site remains independent.

The 2026-12-23 isolated rehearsal migrated a restored 95-card/16-dashboard clone to `v0.64.13`, then restored the original dump and reopened the clone with `v0.64.3`. The live application database was not used for this rehearsal.
