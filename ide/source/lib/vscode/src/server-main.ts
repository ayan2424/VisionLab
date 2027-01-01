/* Copyright (c) Microsoft Corporation. Licensed under the MIT License.
 * vision.dev embeds the server as a library. The outer HTTP listener owns
 * authentication, TLS termination, upgrades and process lifetime.
 */
import './bootstrap-server.js';
import { removeGlobalNodeJsModuleLookupPaths } from './bootstrap-node.js';
import { bootstrapESM } from './bootstrap-esm.js';
import { resolveNLSConfiguration } from './vs/base/node/nls.js';
import { product } from './bootstrap-meta.js';

export async function loadCodeWithNls() {
	const nls = await resolveNLSConfiguration({
		userLocale: 'en', osLocale: 'en', commit: product.commit,
		nlsMetadataHash: product.nlsMetadataHash, userDataPath: '', nlsMetadataPath: import.meta.dirname,
	});
	process.env.VSCODE_NLS_CONFIG = JSON.stringify(nls);
	process.env.VSCODE_HANDLES_SIGPIPE = 'true';
	removeGlobalNodeJsModuleLookupPaths();
	await bootstrapESM();
	return import('./vs/server/node/server.main.js');
}
