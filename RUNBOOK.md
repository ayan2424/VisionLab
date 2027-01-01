# VisionLab Enterprise Runbook

This document details the operational procedures for deploying, maintaining, monitoring, and scaling the VisionLab Enterprise application in a production environment.

## 1. System Architecture

VisionLab operates as a containerized microservice stack:
- **visionlab-app**: PHP 8.4 FPM running Laravel 12.
- **visionlab-queue**: Laravel Horizon worker for asynchronous job processing.
- **visionlab-reverb**: WebSocket server for real-time presence and AI cursor tracking.
- **visionlab-scheduler**: Cron job container for scheduled commands.
- **visionlab-nginx**: Reverse proxy handling TLS 1.3 termination and serving static assets.
- **visionlab-mysql**: MySQL 8.0 Primary Database.
- **visionlab-redis**: Redis 7 cache and session store.
- **visionlab-jitsi**: Embedded real-time video conferencing (JWT-authenticated).

## 2. Deployment Procedures

### 2.1 First-time Server Setup
1. Ensure Docker and Docker Compose are installed.
2. Clone the repository to the production server.
3. Configure `.env` using `.env.example` as a template.
   - **Crucial:** Set `APP_ENV=production` and `APP_DEBUG=false`.
   - Setup Jitsi keys: `JITSI_APP_ID`, `JITSI_APP_SECRET`.
   - Set up Anthropic Keys: `CLAUDE_API_KEY`.
4. Generate SSL Certificates via Let's Encrypt or your Certificate Authority. Place them in `docker/nginx/ssl/server.crt` and `docker/nginx/ssl/server.key`.
5. Run deployment:
   ```bash
   docker compose -f docker-compose.prod.yml up -d --build
   docker compose -f docker-compose.prod.yml exec visionlab-app php artisan key:generate
   docker compose -f docker-compose.prod.yml exec visionlab-app php artisan migrate --force
   ```

### 2.2 Routine CI/CD Deployments
Deployment is fully automated via GitHub Actions (`.github/workflows/deploy.yml`).
The pipeline builds the Docker image, pushes it to GHCR, and executes a remote SSH deployment script that handles:
- Code pull.
- Image pull.
- `docker compose up -d`.
- `php artisan migrate --force`.
- Cache clearing and route optimization.

### 2.3 Rollback Procedure
If a deployment fails or introduces critical bugs:
1. Revert the commit in GitHub to trigger a fresh CI/CD run.
2. OR, SSH into the server and rollback manually:
   ```bash
   git fetch
   git checkout <previous_commit_hash>
   docker compose -f docker-compose.prod.yml build
   docker compose -f docker-compose.prod.yml up -d
   docker compose -f docker-compose.prod.yml exec visionlab-app php artisan migrate:rollback --step=1
   ```

## 3. Operations & Observability

### 3.1 Structured Logging (ELK/Datadog)
Laravel is configured to use the `Monolog\Formatter\JsonFormatter` for standard logs (`storage/logs/laravel.log`). This ensures that logs are structured correctly for external log aggregators.

### 3.2 System Health Monitoring
VisionLab exposes an endpoint for UptimeRobot/Datadog:
- **Endpoint:** `GET /api/health`
- **Output:** Returns JSON containing 6 dependency probes (Database, Redis, Reverb, Storage, AI Config, Jitsi Config).
- **Behavior:** Returns HTTP 200 if OK, HTTP 503 if Database/Redis is down.

### 3.3 Worker & Queue Health
- Navigate to `https://<domain>/horizon` to monitor queues.
- If Horizon is paused or failed, restart the worker container:
  ```bash
  docker compose -f docker-compose.prod.yml restart visionlab-queue
  ```

## 4. Disaster Recovery & Troubleshooting

### 4.1 OOM Crashes (Out of Memory)
Docker containers are configured with `restart: unless-stopped`. If `CodeServerManager` detects a child IDE crash (`SIGABRT`/OOM), the user interface will display "Workspace Connection Lost". 
**Fix:** The backend will automatically reboot the Docker workspace. No manual intervention is needed.

### 4.2 WebSockets Disconnected
If users report they cannot see each other typing or AI patches aren't streaming:
1. Verify `visionlab-reverb` is running: `docker compose ps`
2. Restart it: `docker compose -f docker-compose.prod.yml restart visionlab-reverb`

### 4.3 Offline backup and clean-host recovery

Use Python 3.10+, Git, GnuPG, Docker and the local Alpine image on a dedicated lab host. The scripts assume one installation per Docker host and the Compose volume layout in this repository. Use an encrypted scratch disk with enough space for a complete unencrypted restore. Set TMPDIR to a private directory on that disk. Keep a random passphrase of at least 32 characters in a mode 600 file outside the checkout and backup. Escrow it, the application key, release image digests, environment settings and provider keys separately.

1. Disable incoming writes. Drain workers and pending jobs. Stop all lab containers and all project services except visionlab-mysql. Check workspace IDs against the host volume inventory and record any labs using external storage. External services and Redis sessions or queued jobs are outside the snapshot.
2. Run the following from the release checkout with the actual Compose project name. The script captures a transactional MySQL dump, application storage including private recordings, extensions and every local lab volume matching vl_ws_NUMBER_data. Incomplete archives lack a final encrypted manifest. Keep a verified off-host copy under institutional retention policy.

~~~sh
scripts/backup.sh /encrypted/backups/snapshot-01 --project visionlab --key-file /secure/backup.key
~~~

3. Use a fresh isolated host and start only the MySQL service with an empty database. Restore the original application key from escrow. Use the same project name for a real recovery. For a same-host drill supply a different project, a unique --extensions volume name and --lab-prefix drill_ to isolate restored files from the original volumes. Test prefixes are for inspection only.

~~~sh
scripts/restore.sh /encrypted/backups/snapshot-01 --project visionlab --key-file /secure/backup.key
~~~

4. The restore verifies the encrypted manifest, every component digest and archive readability before writes. It refuses populated databases and existing volumes. A failure during extraction requires another clean target. Retain the prior host and backup. The scripts never prune copies or overwrite previous installations.
5. Compare migration history, roster counts, saved source, submission revisions, grades and private recording checksums. Recreate lab containers against the restored volumes and reconcile queued work before reopening traffic. Test user sign-in and a new submission. Record elapsed time, latest recovered receipt and any gap. If validation fails, keep writes paused and return to the prior known-good host.

Before any upgrade, take and rehearse a backup of populated data. The July 13 migration now preserves legacy tables in place. If the old version already ran, recover the pre-upgrade backup into a separate database and reconcile missing records there before any controlled merge. Recreating an empty table cannot restore records.

### 4.4 Accounts and existing imports

New course imports create seven-day invitations. Students set their own passwords through single-use signed links. Existing verified students accept on their dashboard. Configure a trusted APP_URL, real mail transport and queue workers before using external invitations. A local mail log is for disposable data only.

Historical rows do not identify their import source. Reconcile approved rosters with account IDs privately. Check that the owner controls the mailbox and recovery works. Use php artisan accounts:retire-import ID in dry-run mode for one reviewed record, then repeat with --apply to invalidate its password, sessions and API tokens. The owner can use Forgot password. No automatic bulk reset is performed.

Students use the course dashboard, instructors manage their own courses and administrators manage the campus. Subscribers land on account settings pending role assignment. Staff can enable authenticator verification under Account Settings. Store the single-use recovery code securely. Recovery resets authenticator enrollment and revokes other sessions. Set up a new authenticator immediately afterwards. Protect the application key and keep server clocks synchronized.
