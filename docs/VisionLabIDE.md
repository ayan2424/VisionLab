# vision.dev release guide

The portal runs directly on the host. Docker runs the editor and initializes its project volume. The preview is intended for a single trusted owner. See [the portal instructions](../README.md) for the gateway, worker and host database.

## Source and updates

The Linux x64 build uses the following source revisions.

| Component | Revision |
| --- | --- |
| coder/code-server v4.151.0 | `65ea9ef6762a592e3cf1bf0d5ca810d8d86b86f4` |
| microsoft/vscode 1.151.0 | `b0a88f1ae0e77a6c2f8c67a67ff4f514ab307a97` |

Maintain the complete changed files under [ide/source](../ide/source). The build checks out both repositories, checks the two commit IDs and expands unchanged upstream files alongside the maintained sources. It skips the upstream patch series and postinstall hooks. The server is compiled with TypeScript. The browser workbench, workers, extension host and server core are bundled from source with the upstream server-web build. The matching release archive supplies Node, dependency trees and selected unmodified language extensions. The script checks the archive SHA-256 and excludes both prebuilt editor output trees, Copilot, GitHub sign-in and GitHub integration. Git source control remains available.

Use Linux x64 with Node 24.22.3, pnpm 12.26.0, Git, Bash, jq, curl, GNU tar and coreutils. Use a fresh output directory for each revision.

```sh
scripts/build-code-server.sh "$HOME/releases/vision-dev-01"
```

The script prints the temporary build directory. Keep the output outside the portal public directory. The packaged server includes upstream copyright and third-party notices. The launcher disables automatic update checks and telemetry. The workbench uses its own welcome content and Midnight theme. The upstream update endpoint is unregistered. For each upgrade review upstream security fixes and compare every maintained source file against its new counterpart. Update both commit pins, the dependency archive URL, checksum and release version together. Rebuild and run the acceptance tests before switching a workspace.

## Runtime

For a local release, set VISIONLAB_IDE_ENGINE=vision-dev, VISIONLAB_IDE_GATEWAY=true, VISIONLAB_CONTAINER_IMAGE=node:22-bookworm-slim and VISIONLAB_CODE_SERVER_PATH to the absolute release directory. The manager mounts this directory read-only. Keep the IDE container image and Nix store separate for this setup. The legacy image with a built-in Nix store has a different layout. Do not mount a second Nix store over it.

## Managed Nix environments

Use the Linux x64 IDE host with the Docker daemon local to the Laravel process. Provision a **new** named volume on each upgrade. Keep Docker access restricted to the trusted host. The one-time builder needs access to the official Nix releases and cache. It checks both archive digests, uses signed binary substitutes and builds only [the maintained profiles](../ide/nix/default.nix). The application and database continue to run directly on the host.

```sh
bash scripts/build-nix-profiles.sh vision_ide_release_2511
```

Set `VISIONLAB_NIX_VOLUME=vision_ide_release_2511` in the portal environment alongside the vision-dev runtime settings. Include `ide/nix/profile.sh` with the host installation. Login shells source this file from a read-only bind mount to retain the selected tools after resetting PATH. Refresh cached configuration and restart long-running workers if necessary. Test the new store before enabling templates for users.

```sh
php scripts/check-nix-profiles.php
php artisan db:seed --class=NixTemplateSeeder
```

The check creates disposable projects, runs the generated tasks without networking under UID 1000 and verifies that edited files and custom tasks survive provisioning. The seeder keeps existing named templates unchanged. In Workspaces, choose New Workspace and select a template. The Nix tab lists probed versions, a manual starter task and a terminal. The default theme is Ember. Midnight remains available through Color Theme.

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

The gateway strips inbound forwarding headers and generates the editor base path from the authorized port. It checks the Laravel session, running workspace and access policy on HTTP and WebSocket requests. It revalidates open editor sockets every 20 seconds. Keep the raw editor listener on loopback and prohibit traffic between IDE containers. The editor does not prompt for another password behind this gateway. A guest or unrelated user should get 403. For an authorized 403, check the session, workspace status, container mapping, forwarded host and browser Origin. Inspect a CSP failure separately in the console. Do not disable origin checks, workspace trust or the browser policy.

## Native tools

The workbench contribution lives in `lib/vscode/src/vs/workbench/contrib/vision/browser`. Select vision.dev in the status bar or use the command palette. The right panel offers Nix tools, workspace chat, saved files, video and Vision AI. Chat loads the latest messages, then polls while visible. Cloud opens files in the editor. AI requests use the portal's existing provider and approval pipeline through session-authenticated routes. Select text and attach it explicitly for code context. Reviews require server-side write permission. A configured AI provider and a JWT-enabled meeting host are required to exercise live generation and calls. The browser never receives a provider secret.

## Release checks and rollback

1. Run the portal TypeScript check, asset build and PHP tests against a disposable database. Run the editor build including its targeted TypeScript check.
2. Confirm unauthenticated access and unrelated accounts are denied. Open a personal lab as its owner. Check the workbench assets and both editor sockets, then open a saved file through Cloud.
3. Save a file, record its hash, recreate the editor using the same project volume and compare hashes. Verify chat history with a second session. Check disabled services, then exercise AI proposal review and video on a configured host.
4. Retain the previous release and a backup of the database and volumes. Stop only the old editor container, select the new release and reopen the same workspace. To roll back, restore the prior release path and matching engine and recreate the container. Never delete the project volume during a switch.

The private preview shares an origin with the portal. Use trusted projects only. Production rollout requires a dedicated isolation design for untrusted projects, enforceable resource limits, external service validation and full browser coverage. The optional Microsoft VSDA web assets are absent from the open-source dependency archive. Their requests can return 404. No signature check is patched.
