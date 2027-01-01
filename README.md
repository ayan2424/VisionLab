# VisionLab

VisionLab is a learning portal for coding labs. React and TypeScript render the public pages, authentication, dashboards, workspace frame and administration screens. Vite builds these assets. Laravel 12 handles routing, Inertia data, authorization, APIs, jobs, storage and the initial HTML document.

## Local portal

Use PHP 8.4 with GD, SQLite or MySQL, Composer 2, Node 22 and npm. Use a separate development database. Check the database target before running migrations. A fresh local checkout can start with SQLite.

```sh
test -e .env || cp .env.example .env
composer install
# Generate the key only for a new environment with an empty APP_KEY
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm ci
npm run typecheck
npm run build
php artisan serve --host=127.0.0.1
```

Use the setup key only once. Changing it later invalidates encrypted data. Start a worker with `php artisan queue:work` when the queue connection is asynchronous. Run `php artisan schedule:work` separately for background maintenance. Run `npm run dev` for hot reload. Offline fallback requires a production asset build and HTTPS or localhost.

For isolated tests use `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: php vendor/bin/phpunit`. Keep any example or seeded accounts in disposable development databases. Review old migrations before upgrading a populated environment. The revised July 13 migration preserves legacy records. See RUNBOOK.md for recovery drills and handling installations that previously ran the destructive version.

## Private preview with Docker only for the IDE

Use the local installation above with a dedicated preview database, a compiled frontend and a private, single-owner host. Set APP_URL to the owner-only HTTPS address or http://127.0.0.1:3000 for local testing. Set APP_DEBUG=false. The launcher runs the portal, database client, worker, scheduler and WebSocket gateway on the host. Stop any duplicate workers before starting it. Keep port 3000 behind authenticated access or a local firewall. The PHP development server and same-origin editor are for trusted preview projects only.

To use the unmodified upstream editor, extract the [code-server 4.101.2 Linux x64 release](https://github.com/coder/code-server/releases/download/v4.101.2/code-server-4.101.2-linux-amd64.tar.gz) into a private host directory outside the web root. Its bin/code-server must be executable by UID 1000. Configure the preview .env with the real absolute paths on your machine.

```dotenv
VISIONLAB_IDE_ENGINE=code-server
VISIONLAB_IDE_GATEWAY=true
VISIONLAB_DOCKER_BIN=/usr/local/bin/docker
VISIONLAB_CONTAINER_IMAGE=node:22-bookworm-slim
VISIONLAB_CODE_SERVER_PATH=/opt/code-server
```

Use a dedicated Docker daemon for IDE workloads. Create the visionlab-workspace-net bridge with inter-container communication disabled on a fresh setup. Preload node:22-bookworm-slim and alpine for the editor and its temporary volume initializer. Keep ports 9000–9999 restricted to loopback. The gateway checks the Laravel workspace policy before forwarding editor requests and rechecks open editor sockets every 20 seconds. Only run your own trusted code here. Verify network isolation and cgroup enforcement before considering any shared deployment.

```sh
docker network create --driver bridge --opt com.docker.network.bridge.enable_icc=false visionlab-workspace-net
docker pull node:22-bookworm-slim
docker pull alpine
node scripts/serve-preview.mjs "$(command -v php)"
```

Use Node 22 or newer. With an existing host Redis server, set REDIS_HOST and REDIS_PORT. For an ephemeral local Redis instance, set REDIS_HOST=127.0.0.1 and REDIS_PORT=16379 and pass an absolute redis-server path after the PHP path. Keep persistent queues and sessions on disk or in the database when using ephemeral Redis. To enable local Reverb, set BROADCAST_CONNECTION=reverb, REVERB_HOST=127.0.0.1, REVERB_PORT=18600 and REVERB_SCHEME=http with a unique app ID, key and secret. Check /healthz, sign in and open a personal JavaScript workspace. Save and run a file, restart the IDE and verify its contents.

The upstream path seeds starter files in empty projects. Git templates and the custom VisionLab extension stack require separate provisioning. For the native upgrade, back up the project volumes and database, stop the old IDE containers and switch VISIONLAB_IDE_ENGINE to visionlab. Configure the tested native image, restore the native authenticated proxy and disable VISIONLAB_IDE_GATEWAY. Recreate the containers against the existing vl_ws_{id}_data volumes, then verify file contents, permissions and access before removing the prior runtime.

## What each integration requires

| Area | Portal behavior and prerequisites |
| --- | --- |
| Coursework | Submission freezes saved text files from the assignment workspace. Save before submitting. Unsaved editor buffers, binary uploads, hidden and dependency directories are outside the text snapshot. Check the receipt and file list. |
| Exams and review | Exam mode restricts app-managed AI, calls and chat. It cannot lock down the student's computer. Telemetry needs a reporting client. Paste events alone do not identify the author. |
| AI | Enable the admin flag and supply the configured provider key and model. Execute Plan requires an approved plan. Review each proposed change separately. Provider and streaming tests use simulated responses. |
| Workspaces | Supply a tested native IDE image, protected Docker access, an authenticated IDE proxy, the workspace network and the helper image. The checked-in archives do not supply the complete source tree. Verify the editor opens, retains files and installs extensions before use. |
| Templates | The launch command creates a manual **VisionLab: Start project** task on first seed. Existing task files are preserved. Reserve port 8080 for the editor. Template JSON supports icon and light or dark theme for the template card. |
| Quotas | Memory and CPU apply at launch. Disk size is advisory by default. Only set VISIONLAB_QUOTA_VOLUME_DRIVER for a persistent driver supporting the size option in megabytes. A conflicting existing volume fails boot and needs a backed-up migration. Verify enforcement on that driver. |
| Collaboration | Workspace chat persists messages. The portal reads recent messages and polls for updates. Reverb carries presence and events to compatible clients. Multi-user document editing still requires native client validation. |
| Jitsi | Use a trusted JWT-enabled host, VISIONLAB_JITSI_DOMAIN, VISIONLAB_JITSI_APP_ID, VISIONLAB_JITSI_JWT_SECRET of at least 32 bytes and the video admin flag. Opening a room issues a short-lived join token. Closing a workspace call stops portal access. Media termination, attendance and capture require the conferencing service. |
| Recordings | Import authorized Jibri output with `php artisan recordings:import ROOM_UUID /private/path/video.mp4`. WebM is also accepted. Run the worker. Admin review is linked from the inbox. Approved video playback requires workspace access. Automatic Jibri ingestion is pending. |
| Notifications | Grade alerts persist in the portal inbox. Browser delivery requires VAPID keys and consent. Outbound event hooks need an HTTPS destination and an asynchronous worker for retries. Set a secret to enable the X-VisionLab-Signature header. |
| Observability | /up reports process liveness. /healthz and /api/health check database, Redis, storage and active Reverb. AI and Jitsi credentials are configuration indicators. |

[OpenAPI route inventory](public/api-docs/openapi.yaml) covers health endpoints and Sanctum routes. Run `php artisan api:contract > public/api-docs/openapi.yaml` after changing those routes. The test suite checks for drift.

## Legacy container release workflow (unused by the private preview)

Build the backend and web targets from the same revision. The optional BuildKit secret build_ca supplies an environment-specific CA bundle during dependency installation. No environment file, storage tree or cached Laravel configuration belongs in the image.

```sh
docker build --target backend -t visionlab-local:review .
docker build --target web -t visionlab-web:review .
docker compose -f docker-compose.prod.yml config --quiet
```

The Compose check requires APP_KEY, DB_PASSWORD and MYSQL_ROOT_PASSWORD. Configure a separate application user, MySQL database, Redis, Reverb credentials, HTTPS URL and TLS files under docker/nginx/ssl. The workspace profile creates an isolated network. Provision a restricted Docker endpoint separately. The portal has no default host socket mount. Run `bash scripts/check-workspaces.sh` against the workspace daemon. The packaged editor must support the readiness probe and the authenticated proxy before enabling workspaces.

Pushes to main run portal checks. Publishing requires manual workflow dispatch on main. Review the two SHA-256 image references in the release artifact and export VISIONLAB_IMAGE and VISIONLAB_WEB_IMAGE. Validate them with `bash scripts/check-release.sh`. Only on an approved release host, with a verified backup, the matching revision and VISIONLAB_PUBLIC_URL set, run `bash scripts/deploy-release.sh`. The script checks the running image references, readiness and asset manifest. Keep the previous digests and a database recovery procedure available.

Inbound deployment is disabled by default. The optional GitHub webhook needs GITHUB_WEBHOOK_SECRET and an absolute executable VISIONLAB_DEPLOY_RUNNER on an operator-controlled host. The runner receives one validated main commit SHA and must verify its approval, resolve the immutable release pair and return zero only after verifying deployment. Do not point this variable at a checkout script. No deployment credentials are needed for local tests.
