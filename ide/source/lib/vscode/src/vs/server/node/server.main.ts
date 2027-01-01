/* Copyright (c) Microsoft Corporation. Licensed under the MIT License.
 * vision.dev server entry points share one explicit, per-invocation data layout.
 */
import { mkdirSync } from 'node:fs';
import type { AddressInfo } from 'node:net';
import { homedir } from 'node:os';
import { dirname, join } from '../../base/common/path.js';
import { FileAccess } from '../../base/common/network.js';
import product from '../../platform/product/common/product.js';
import { run as runCli } from './remoteExtensionHostAgentCli.js';
import { createServer as createAgent } from './remoteExtensionHostAgentServer.js';
import { serverOptions, type ServerParsedArgs } from './serverEnvironmentService.js';

function configure(options: ServerParsedArgs) {
	const root = options['server-data-dir'] || join(homedir(), product.serverDataFolderName || '.vision-dev');
	const data = options['user-data-dir'] || join(root, 'data');
	const extensions = options['extensions-dir'] || join(root, 'extensions');
	for (const dir of [root, extensions, data, join(data, 'Machine'), join(data, 'User', 'History'), join(data, 'User', 'globalStorage')]) {
		mkdirSync(dir, { recursive: true, mode: 0o700 });
	}
	const args = { ...options, 'user-data-dir': data, 'extensions-dir': extensions,
		'builtin-extensions-dir': join(dirname(FileAccess.asFileUri('').fsPath), 'extensions') };
	return { root, args };
}

export function createServer(address: string | AddressInfo | null, options: ServerParsedArgs) {
	const { root, args } = configure(options);
	return createAgent(address, args, root);
}

export function spawnCli(options: ServerParsedArgs) {
	const { root, args } = configure(options);
	return runCli(args, root, serverOptions);
}
