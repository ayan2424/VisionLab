# vision.dev release guide

The portal runs directly on the host. Docker runs the editor and initializes its project volume. The preview is intended for a single trusted owner. See [the portal instructions](../README.md) for the gateway, worker and host database.

## Source and updates

The complete editable Linux x64 fork lives under [ide/source](../ide/source). The server and editor started from these official upstream revisions. The identifiers in ide/upstream.json record provenance. They are not download instructions.

| Component | Revision |
| --- | --- |
| coder/code-server v4.151.0 | `65ea9ef6762a592e3cf1bf0d5ca810d8d86b86f4` |
| microsoft/vscode 1.151.0 | `b0a88f1ae0e77a6c2f8c67a67ff4f514ab307a97` |

The browser server is in `ide/source/src/node`. The editor, built-ins and workbench live directly in `ide/source/lib/vscode`. Neither is a Git submodule. The original private modifications that were lost cannot be recovered from public repositories. These files contain the vision.dev implementation maintained in this repository.

The import excludes the upstream code-server patch series, submodule metadata, two Copilot SQLite test caches and a CSS test fixture under node_modules. The upstream Foundry pnpm modification is removed and its dependency lock regenerated. Sample diff files inside the unused Copilot test corpus are inert test data. No source transformations or editor patches are applied at build or launch.

Use a regular Git clone. Edit these files directly and stage changes under ide/source before a local build. The release exports the Git index for that folder, refuses unstaged edits to tracked IDE files, and ignores untracked files. It never fetches either source repository. Use `git rev-parse HEAD:ide/source` after committing to compare the tree with `source.vision` in the runtime ledger. Network access is required for locked build inputs. Use the repository root script below for builds, not the upstream development scripts. Carry upstream fixes forward by reviewing the changes against the pinned revisions and editing the fork explicitly.

### What the build produces

| Component | Origin |
| --- | --- |
| Server CLI, browser workbench, workers and extension hosts | Compiled from the single local Git tree including product configuration |
| Built-in tools | Local extension sources and static themes. The build runs each selected extension’s esbuild entries, including the browser and notebook targets, before bundling the workbench |
| Native dependencies | node-gyp compiles the terminal, watcher, SQLite, logging, watchdog, password hashing and authentication modules against the release Node headers |
| Node.js | Official Linux x64 distribution verified against the pinned SHA-256 in the script |
| JavaScript debugger and profile table | Two separate upstream VSIX releases checked by digest, publisher, name and version |
| Other packages | Locked pnpm dependency trees. Some packages include their own binaries, including ripgrep |

The server uses the authenticated portal AI service. It does not start the upstream agent host or package its Copilot SDK, GitHub sign-in and Copilot extensions. Git source control remains available. Installation of upstream build dependencies can still fetch SDK packages that are excluded from the final runtime.

Use a Debian 13 Linux x64 builder with Node 24.22.3, pnpm 12.26.0, Python 3, GNU Make, a C/C++ toolchain, development headers for Kerberos, Git, Bash, jq, curl, unzip, GNU tar, xz and coreutils. Build on a system compatible with the target glibc and C++ runtime. Use a fresh output directory for each revision. Allow several minutes on four cores, at least 16 GiB of memory and space for the temporary sources and build products.

```sh
scripts/build-code-server.sh "$HOME/releases/vision-dev-01"
```

The first log line identifies the temporary build directory. Its `build.log` records stage times and `native.log` contains compiler output. Native dependencies and the editor compile concurrently. Bundle time alone excludes local source export, dependency installation, type checks, extensions, assembly and verification.

Assembly checks the release in a staging directory before moving it into place. `vision-build.json` records the source IDs, Node archive digest, lockfile hashes and per-file SHA-256 checks for the compiled server, editor output and bundled extensions. This inventory does not cover every dependency. Keep a separate digest of each complete archive. A passing verification does not imply a byte-identical compressed tarball. `vision-extensions.json` lists the locally built extension entries.

Keep releases outside the portal public directory. The server includes copyright and license notices. The launcher disables automatic updates and telemetry. For each upgrade, compare all maintained files against the new source pins. Review the Node and debugger versions and checksums, regenerate the runtime and run the checks below. The GitHub Actions artifact workflow is manual and has no deployment step.

## Runtime

For a local release, set VISIONLAB_IDE_ENGINE=vision-dev, VISIONLAB_IDE_GATEWAY=true, VISIONLAB_CONTAINER_IMAGE=node:24.22.3-trixie-slim and VISIONLAB_CODE_SERVER_PATH to the absolute release directory. The manager mounts this directory read-only. Keep the IDE container image and Nix store separate for this setup. The legacy image with a built-in Nix store has a different layout. Do not mount a second Nix store over it.

## Managed Nix environments

Use the Linux x64 IDE host with the Docker daemon local to the Laravel process. Provision a **new** named volume on each upgrade. Keep Docker access restricted to the trusted host. The one-time builder needs access to the official Nix releases and cache. It checks both archive digests, uses signed binary substitutes and builds only [the maintained profiles](../ide/nix/default.nix). The application and database continue to run directly on the host.

```sh
bash scripts/build-nix-profiles.sh vision_ide_runtime_2511
```

Set `VISIONLAB_NIX_VOLUME=vision_ide_runtime_2511` in the portal environment alongside the vision-dev runtime settings. Include `ide/nix/profile.sh` with the host installation. Login shells source this file from a read-only bind mount to retain the selected tools after resetting PATH. Refresh cached configuration and restart long-running workers if necessary. Test the new store before enabling templates for users.

```sh
scripts/check-vision-runtime.sh "$HOME/releases/vision-dev-01" vision_ide_runtime_2511
php scripts/check-nix-profiles.php
php artisan db:seed --class=NixTemplateSeeder
```

The runtime test starts an offline, non-root container, checks the CLI against a read-only home, loads native modules, executes a terminal process and runs an in-memory SQL query. The Nix store includes a separate runtime library directory for Kerberos. Rebuild pre-existing stores before switching the runtime. The template check creates disposable projects, runs the generated tasks without networking under UID 1000 and verifies that edited files and custom tasks survive provisioning. The seeder keeps existing named templates unchanged. In Workspaces, choose New Workspace and select a template. The Nix tab lists probed versions, a manual starter task and a terminal. The default theme is Ember. Midnight remains available through Color Theme.

| Template | Profile | Command |
| --- | --- | --- |
| JavaScript | node | `node main.js` |
| TypeScript | node | `node --experimental-strip-types main.ts` |
| Python | python | `python3 main.py` |
| SQLite | python | `sqlite3 lab.db < main.sql` |
| PHP | php | `php main.php` |
| Go | go | `go run main.go` |

Git, Bash and jq are shared. TypeScript uses Node’s type stripping and does not type-check. Go builds in the project volume because the editor keeps temporary system directories non-executable. Project volume data persists between sessions. Files outside that volume may be lost when the editor is recreated.

A profile selects the default tools via PATH. It is not a package access boundary. Projects cannot write to the shared store. The portal does not evaluate project Nix expressions, run custom bootstrap scripts or clone arbitrary repositories on startup. Those templates need a separate reviewed build before they can use this path. Review commands and project changes before granting trust. Recreate existing editors to switch stores. Keep the previous store and release until rollback checks pass.

## Gateway access

The preview runs a separate loopback PHP listener on port 18533 for policy checks so a slow start on the portal listener at 18532 cannot queue all socket renewals behind it. An invalid session or denied workspace returns 403. Timeout, malformed policy responses and service failures return 503. Both deny access. The native editor accepts HEAD for static assets so the browser TypeScript service can check declaration libraries. It uses the same path, access checks and metadata as GET and sends no file body. Other editor routes continue to reject HEAD. The gateway strips inbound forwarding headers and generates the editor base path from the authorized port. It checks the Laravel session, running workspace and access policy on HTTP and WebSocket requests. It revalidates open editor sockets every 20 seconds. Keep the raw editor listener on loopback and prohibit traffic between IDE containers. The editor does not prompt for another password behind this gateway. A guest or unrelated user should get 403. For an authorized 403, check the session, workspace status, container mapping, forwarded host and browser Origin. Inspect a CSP failure separately in the console. Do not disable origin checks, workspace trust or the browser policy.

## Native tools

The workbench contribution lives in `lib/vscode/src/vs/workbench/contrib/vision/browser`. Select vision.dev in the status bar or use the command palette. Upgrade the portal and native editor together. The React toolbar waits for a readiness message from its same-origin editor frame. On reload it probes the frame again. A stale release without that protocol leaves the buttons disabled. The right panel offers Nix tools, workspace chat, saved files, video and Vision AI. Chat loads the latest messages, then polls while visible. Cloud filters saved files by path and opens them in the editor. Ctrl+Enter or Cmd+Enter sends a chat message. Enter inserts a new line. AI requests use the portal's existing provider and approval pipeline through session-authenticated routes. Chat and AI prompt drafts stay in memory when you switch panels. Attach a selection or the active text file to preview its content in the editable prompt. Review it for secrets before selecting Send. Closing the workbench discards unsent drafts. Reviews require server-side write permission. A configured AI provider and a JWT-enabled meeting host are required to exercise live generation and calls. The browser never receives a provider secret.

## Release checks and rollback

1. Run the portal TypeScript check, asset build and PHP tests against a disposable database. Run the editor build including its targeted TypeScript check.
2. Confirm unauthenticated access and unrelated accounts are denied. Open a personal lab as its owner. Check the workbench assets and both editor sockets, then open a saved file through Cloud.
3. Save a file, record its hash, recreate the editor using the same project volume and compare hashes. Verify chat history with a second session. Check disabled services, then exercise AI proposal review and video on a configured host.
4. Retain the previous release and a backup of the database and volumes. Stop only the old editor container, select the new release and reopen the same workspace. To roll back, restore the prior release path and matching engine and recreate the container. Never delete the project volume during a switch.

The private preview shares an origin with the portal. Use trusted projects only. Production rollout requires a dedicated isolation design for untrusted projects, enforceable resource limits, external service validation and full browser coverage. The optional Microsoft VSDA web assets are absent from the open-source dependency archive. Their requests can return 404. No signature check is patched.

### Browser regression check

Use a disposable student login with a JavaScript project containing the standard `main.js` starter. The local preview must be listening on 127.0.0.1 port 3000. Install Playwright in your test environment and supply `VISION_TEST_EMAIL`, `VISION_TEST_PASSWORD` and `VISION_TEST_SLUG` through private environment variables. Set `CHROMIUM_PATH` when using a system Chromium. Run `node scripts/check-vision-browser.cjs`. The test holds the workbench script until it can check disabled buttons and reject a readiness message from an unrelated window. It then checks the first click and an editor reload, compares HEAD with GET for a TypeScript declaration, checks guest denial and unsupported methods, tests navigation and attachment behavior, and blocks outgoing AI requests. Use a separate trusted test project to verify task execution.
