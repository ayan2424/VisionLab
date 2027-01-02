import './vision.css';
import { ICommandService } from '../../../../platform/commands/common/commands.js';
import { KeyCode, KeyMod } from '../../../../base/common/keyCodes.js';
import { KeybindingWeight } from '../../../../platform/keybinding/common/keybindingsRegistry.js';
import { IStatusbarService, StatusbarAlignment } from '../../../services/statusbar/browser/statusbar.js';
import { registerWorkbenchContribution2, WorkbenchPhase } from '../../../common/contributions.js';
import { Disposable, toDisposable } from '../../../../base/common/lifecycle.js';
import { Codicon } from '../../../../base/common/codicons.js';
import { URI } from '../../../../base/common/uri.js';
import { localize, localize2 } from '../../../../nls.js';
import { Action2, registerAction2 } from '../../../../platform/actions/common/actions.js';
import { SyncDescriptor } from '../../../../platform/instantiation/common/descriptors.js';
import { ServicesAccessor } from '../../../../platform/instantiation/common/instantiation.js';
import { Registry } from '../../../../platform/registry/common/platform.js';
import { IWorkspaceContextService } from '../../../../platform/workspace/common/workspace.js';
import { ViewPane } from '../../../browser/parts/views/viewPane.js';
import { ViewPaneContainer } from '../../../browser/parts/views/viewPaneContainer.js';
import { Extensions, IViewContainersRegistry, IViewsRegistry, ViewContainerLocation } from '../../../common/views.js';
import { IEditorService } from '../../../services/editor/common/editorService.js';
import { IViewsService } from '../../../services/views/common/viewsService.js';
import { ICodeEditorService } from '../../../../editor/browser/services/codeEditorService.js';

const tabs = { environment: 'Nix', agent: 'Vision AI', chat: 'Chat', video: 'Video', cloud: 'Cloud' };
type Tab = keyof typeof tabs;
type Lab = { workspace: number; slug: string; video: boolean; ai: boolean; environment?: { name: string; profile: string; tools: string[]; command?: string; task?: string } };
type Message = { role: 'user' | 'assistant'; content: string };
type Review = { id: number; file_path: string; diff: string };
type Call = { room_name: string; jwt: string; jitsi_domain: string; can_end: boolean };

async function request<T>(path: string, data?: object, headers: Record<string, string> = {}): Promise<T> {
	const token = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='));
	if (data && !token) { throw new Error('Sign in again to continue.'); }
	const response = await fetch(path, {
		method: data ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
		headers: { Accept: 'application/json', ...headers, ...(data && {
			'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token!.slice(11))
		}) },
		body: data ? JSON.stringify(data) : undefined
	});
	const result = await response.json();
	if (!response.ok) {
		throw new Error(result.error?.message || result.message || (typeof result.error === 'string' && result.error) || 'Request failed (' + response.status + ').');
	}
	return result;
}

function element<K extends keyof HTMLElementTagNameMap>(parent: HTMLElement, tag: K, text = '', css = '') {
	const el = document.createElement(tag);
	el.textContent = text;
	el.className = css;
	parent.appendChild(el);
	return el;
}

function button(parent: HTMLElement, label: string, action: () => Promise<void> | void, css = '') {
	const el = element(parent, 'button', label, css);
	el.type = 'button';
	el.onclick = async () => {
		el.disabled = true;
		try { await action(); }
		catch (error) { element(parent, 'p', String(error), 'failure'); }
		finally { el.disabled = false; }
	};
	return el;
}

class VisionPane extends ViewPane {
	private readonly history: Message[] = [];
	// Drafts live only in this workspace pane, never in browser storage.
	private chatDraft = '';
	private fileFilter = '';
	private aiDraft = '';
	private aiMode = 0;
	private sendingChat = false;
	private sendingAI = false;
	private chatFailure = '';
	private aiFailure = '';
	private content!: HTMLElement;
	private nav!: HTMLElement;
	private tab: Tab = 'environment';
	private interval?: ReturnType<typeof setInterval>;
	private call?: Call;

	protected override renderBody(container: HTMLElement): void {
		super.renderBody(container);
		const root = element(container, 'section', '', 'vision-studio');
		this.nav = element(root, 'nav');
		this.nav.setAttribute('aria-label', localize('vision.tools', 'Workspace tools'));
		this.content = element(root, 'section', '', 'surface');
		this._register(toDisposable(() => clearInterval(this.interval)));
		void this.showTab(this.tab);
	}

	async showTab(tab: Tab): Promise<void> {
		this.tab = tab;
		if (!this.content) { return; }
		clearInterval(this.interval);
		this.nav.replaceChildren();
		for (const key of Object.keys(tabs) as Tab[]) {
			const control = button(this.nav, tabs[key], () => this.showTab(key), key === tab ? 'selected' : '');
			control.setAttribute('aria-pressed', String(key === tab));
		}
		this.content.replaceChildren();
		const page = element(this.content, 'div', '', 'page');
		const loading = element(page, 'p', localize('vision.loading', 'Loading workspace…'), 'loading');
		loading.setAttribute('role', 'status');
		try {
			const port = /^\/ide\/(9\d{3})\//.exec(location.pathname)?.[1];
			if (!port) { throw new Error('Open this workspace from VisionLab.'); }
			const lab = await request<Lab>('/editor-access/' + port);
			if (page.parentElement !== this.content) { return; }
			loading.remove();
			element(page, 'div', lab.slug, 'label');
			const base = '/workspace/' + encodeURIComponent(lab.slug);
			switch (tab) {
				case 'environment': return this.environment(page, lab);
				case 'cloud': return await this.cloud(page, base);
				case 'video': return this.video(page, base, lab);
				case 'chat': return await this.chat(page, base);
				case 'agent': return await this.agent(page, lab);
			}
		} catch (error) {
			element(page, 'p', String(error), 'failure');
			button(page, 'Retry', () => this.showTab(tab));
		} finally {
			loading.remove();
		}
	}

	private environment(page: HTMLElement, lab: Lab) {
		const env = lab.environment;
		element(page, 'h3', env?.name ?? 'Workspace');
		const command = (id: string, ...args: string[]) =>
			this.instantiationService.invokeFunction(a => a.get(ICommandService).executeCommand<void>(id, ...args));
		if (env) {
			element(page, 'div', 'Nix  /  ' + env.profile, 'profile');
			element(page, 'h4', 'Installed tools');
			const tools = element(page, 'div', '', 'tool-list');
			for (const name of env.tools) {
				element(tools, 'span', name);
			}
			if (env.command && env.task) {
				element(page, 'h4', 'Project task');
				element(page, 'pre', env.command, 'task');
				element(page, 'p', 'Review the task before running it. Only trust projects you know.');
				button(page, 'Run starter', () => command('workbench.action.tasks.runTask', env.task!), 'primary');
			}
		} else {
			element(page, 'p', 'This workspace uses its base image. No managed Nix profile is attached.');
		}
		button(page, 'Open terminal', () => command('workbench.action.terminal.new'), 'file');
		button(page, 'Browse cloud files', () => this.showTab('cloud'), 'file');
	}

	private async cloud(page: HTMLElement, base: string) {
		element(page, 'h3', 'Cloud files');
		const search = element(page, 'input');
		search.type = 'search';
		search.placeholder = localize('vision.filter', 'Filter by file or folder');
		search.setAttribute('aria-label', search.placeholder);
		search.value = this.fileFilter;
		const bar = element(page, 'div', '', 'actions');
		const status = element(bar, 'span', localize('vision.reading', 'Reading files…'));
		status.setAttribute('role', 'status');
		button(bar, 'Refresh files', () => this.showTab('cloud'));
		const items = await request<{ path: string; type: string }[]>(base + '/files');
		if (page.parentElement !== this.content) { return; }
		const files = items.filter(item => item.type === 'file').sort((a, b) => a.path.localeCompare(b.path));
		const list = element(page, 'div', '', 'files');
		const render = () => {
			this.fileFilter = search.value;
			const query = search.value.trim().toLowerCase();
			const matches = files.filter(file => file.path.toLowerCase().includes(query));
			status.textContent = localize('vision.count', '{0} of {1} files', matches.length, files.length);
			list.replaceChildren();
			if (!matches.length) {
				element(list, 'p', files.length ? localize('vision.none', 'No files match this search.') : localize('vision.empty', 'No saved files yet.'));
			}
			for (const item of matches) {
				button(list, item.path, async () => {
					const root = this.instantiationService.invokeFunction(a => a.get(IWorkspaceContextService).getWorkspace().folders[0]?.uri);
					if (!root || item.path.startsWith('/') || item.path.split('/').includes('..')) { throw new Error('Invalid file path.'); }
					await this.instantiationService.invokeFunction(a => a.get(IEditorService).openEditor({ resource: URI.joinPath(root, item.path) }));
				}, 'file');
			}
		};
		search.oninput = render;
		render();
	}

	private video(page: HTMLElement, base: string, lab: Lab) {
		element(page, 'h3', 'Video room');
		if (!lab.video) { element(page, 'p', 'Video is unavailable. A configured meeting host and workspace permission are required.'); return; }
		if (this.call) {
			const call = this.call;
			const frame = element(page, 'iframe');
			frame.title = 'Lab video room';
			frame.allow = 'microphone; camera; fullscreen; display-capture';
			frame.referrerPolicy = 'no-referrer';
			const url = new URL('https://' + call.jitsi_domain + '/' + encodeURIComponent(call.room_name));
			url.searchParams.set('jwt', call.jwt);
			frame.src = url.href;
			button(page, 'Leave room', () => { this.call = undefined; return this.showTab('video'); });
			if (call.can_end) {
				button(page, 'End session', async () => {
					await request(base + '/video/end', { room_name: call.room_name });
					this.call = undefined;
					await this.showTab('video');
				});
			}
		} else {
			element(page, 'p', 'Start a call or join the room for this workspace. Switching tabs disconnects your camera and microphone.');
			button(page, 'Join video room', async () => {
				this.call = await request<Call>(base + '/video/start', {});
				await this.showTab('video');
			}, 'primary');
		}
	}

	private async chat(page: HTMLElement, base: string) {
		element(page, 'h3', 'Workspace chat');
		const log = element(page, 'div', '', 'conversation');
		const empty = element(log, 'p', localize('vision.noMessages', 'Start the conversation with your workspace members.'));
		log.setAttribute('role', 'log');
		let last = 0;
		let loading = false;
		const refresh = async () => {
			if (loading || this.tab !== 'chat' || page.parentElement !== this.content) { return; }
			loading = true;
			try {
				const rows = await request<{ id: number; user_name: string; message: string }[]>(base + '/chat' + (last ? '?after=' + last : ''));
				if (page.parentElement !== this.content) { return; }
				const atEnd = last === 0 || log.scrollHeight - log.scrollTop - log.clientHeight < 36;
				for (const row of rows) {
					if (row.id <= last) { continue; }
					element(log, 'strong', row.user_name);
					element(log, 'p', row.message);
					last = row.id;
				}
				if (rows.length) {
					empty.remove();
					if (atEnd) { log.scrollTop = log.scrollHeight; }
				}
			} finally { loading = false; }
		};
		await refresh();
		if (page.parentElement !== this.content) { return; }
		const input = element(page, 'textarea');
		input.placeholder = 'Message this workspace';
		input.maxLength = 1500;
		input.value = this.chatDraft;
		input.setAttribute('aria-label', input.placeholder);
		if (this.chatFailure) { element(page, 'p', this.chatFailure, 'failure'); }
		const send = button(page, this.sendingChat ? 'Sending…' : 'Send message', async () => {
			const message = this.chatDraft;
			if (!message.trim() || this.sendingChat) { return; }
			this.sendingChat = true;
			this.chatFailure = '';
			try {
				await request(base + '/chat', { message });
				if (this.chatDraft === message) { this.chatDraft = ''; }
			} catch (error) {
				this.chatFailure = String(error);
			} finally {
				this.sendingChat = false;
				if (this.tab === 'chat') { await this.showTab('chat'); }
			}
		}, 'primary');
		send.disabled = this.sendingChat || !input.value.trim();
		input.oninput = () => { this.chatDraft = input.value; send.disabled = this.sendingChat || !input.value.trim(); };
		input.onkeydown = event => {
			if (!event.isComposing && event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
				event.preventDefault();
				send.click();
			}
		};
		this.interval = setInterval(() => {
			if (this.isBodyVisible() && !document.hidden) {
				void refresh().catch(error => {
					if (page.parentElement !== this.content) { return; }
					clearInterval(this.interval);
					element(page, 'p', String(error), 'failure');
					button(page, 'Retry', () => this.showTab('chat'));
				});
			}
		}, 5000);
	}

	private async agent(page: HTMLElement, lab: Lab) {
		element(page, 'h3', 'Vision AI');
		element(page, 'p', 'Review proposed edits before applying them.');
		if (!lab.ai) { element(page, 'p', 'AI is unavailable. You can still prepare a draft.', 'notice'); }
		const log = element(page, 'div', '', 'conversation');
		for (const line of this.history) {
			element(log, 'strong', line.role === 'user' ? 'You' : 'Vision AI');
			element(log, 'p', line.content);
		}
		const mode = element(page, 'select');
		mode.setAttribute('aria-label', 'AI mode');
		for (const label of ['Ask', 'Plan', 'Agent']) { element(mode, 'option', label); }
		mode.selectedIndex = this.aiMode;
		mode.onchange = () => { this.aiMode = mode.selectedIndex; };
		const input = element(page, 'textarea');
		input.placeholder = 'Ask Vision AI';
		input.setAttribute('aria-label', input.placeholder);
		input.value = this.aiDraft;
		input.oninput = () => { this.aiDraft = input.value; };
		input.maxLength = 16000;
		const attach = (wholeFile: boolean) => {
			const editor = this.instantiationService.invokeFunction(a => a.get(ICodeEditorService).getActiveCodeEditor());
			const model = editor?.getModel();
			const selection = editor?.getSelection();
			if (!model) { throw new Error('Open a text file first.'); }
			const range = wholeFile ? model.getFullModelRange() : selection;
			if (!range || range.isEmpty()) { throw new Error('Select text in the editor first.'); }
			const name = model.uri.path.split('/').pop() || 'Untitled';
			const label = wholeFile ? name : name + ' (lines ' + range.startLineNumber + '–' + range.endLineNumber + ')';
			const prefix = (input.value ? '\n\n' : '') + label + '\n';
			if (input.value.length + prefix.length + model.getValueLengthInRange(range) > input.maxLength) {
				throw new Error('Use a shorter selection to fit the prompt.');
			}
			// Only copy explicitly requested text into the editable prompt.
			this.aiDraft = input.value += prefix + model.getValueInRange(range);
			input.focus();
		};
		const actions = element(page, 'div', '', 'actions');
		button(actions, 'Attach selection', () => attach(false));
		button(actions, 'Attach file', () => attach(true));
		button(actions, 'Clear draft', () => { this.aiDraft = input.value = ''; input.focus(); });
		if (this.aiFailure) { element(page, 'p', this.aiFailure, 'failure'); }
		const send = button(page, this.sendingAI ? 'Waiting for Vision AI…' : 'Send to Vision AI', async () => {
			if (!lab.ai || !this.aiDraft.trim() || this.sendingAI) { return; }
			const user: Message = { role: 'user', content: this.aiDraft };
			this.sendingAI = true;
			this.aiFailure = '';
			try {
				const reply = await request<{ choices: { message: Message }[] }>('/editor-ai/chat',
					{ messages: [...this.history.slice(-12), user], stream: false },
					{ 'X-Workspace-Id': String(lab.workspace), 'X-Ai-Mode': ['CHAT', 'PLAN', 'AGENT'][this.aiMode] });
				const answer = reply.choices?.[0]?.message?.content;
				if (!answer) { throw new Error('The provider returned an empty response.'); }
				this.history.push(user, { role: 'assistant', content: answer });
				if (this.aiDraft === user.content) { this.aiDraft = ''; }
			} catch (error) {
				this.aiFailure = String(error);
			} finally {
				this.sendingAI = false;
				if (this.tab === 'agent') { await this.showTab('agent'); }
			}
		}, 'primary');
		send.disabled = !lab.ai || this.sendingAI;
		element(page, 'h4', 'Pending reviews');
		button(page, 'Refresh reviews', () => this.showTab('agent'));
		const reviews = await request<Review[]>('/editor-ai/pending?workspace_id=' + lab.workspace);
		if (!reviews.length) { element(page, 'p', 'No changes awaiting review.'); }
		for (const review of reviews) {
			element(page, 'strong', review.file_path);
			element(page, 'pre', review.diff);
			for (const decision of ['approve', 'reject']) {
				if (decision === 'approve' && !review.diff) { continue; }
				button(page, decision === 'approve' ? 'Apply reviewed change' : 'Reject', async () => {
					await request('/editor-ai/' + review.id + '/' + decision, {});
					await this.showTab('agent');
				});
			}
		}
	}
}

const containerId = 'workbench.view.vision';
const viewId = 'vision.studio';
const title = localize2('vision.title', 'vision.dev');
const container = Registry.as<IViewContainersRegistry>(Extensions.ViewContainersRegistry).registerViewContainer({
	id: containerId, title, icon: Codicon.layers, order: 1,
	ctorDescriptor: new SyncDescriptor(ViewPaneContainer, [containerId, { mergeViewWithContainerWhenSingleView: true }]),
	storageId: containerId
}, ViewContainerLocation.AuxiliaryBar, { isDefault: true });
Registry.as<IViewsRegistry>(Extensions.ViewsRegistry).registerViews([{
	id: viewId, name: title, ctorDescriptor: new SyncDescriptor(VisionPane), canMoveView: true,
	canToggleVisibility: false, containerIcon: Codicon.layers
}], container);
for (const tab of Object.keys(tabs) as Tab[]) {
	registerAction2(class extends Action2 {
		constructor() {
			const title = 'vision.dev: ' + tabs[tab];
			super({ id: 'vision.' + tab, title: { value: title, original: title }, f1: true,
				keybinding: tab === 'agent' ? { weight: KeybindingWeight.WorkbenchContrib, primary: KeyMod.CtrlCmd | KeyMod.Alt | KeyCode.KeyI } : undefined
			});
		}
		override async run(accessor: ServicesAccessor) {
			const view = await accessor.get(IViewsService).openView<VisionPane>(viewId, true);
			await view?.showTab(tab);
		}
	});
}

class VisionStatus extends Disposable {
	constructor(@IStatusbarService status: IStatusbarService, @ICommandService commands: ICommandService) {
		super();
		const announce = (ready: boolean) => {
			if (window.parent !== window) {
				window.parent.postMessage({ visionStudioReady: ready }, location.origin);
			}
		};
		// The portal may open a known view. It never supplies a command, file or shell input.
		const receive = (event: MessageEvent) => {
			if (event.origin !== location.origin || event.source !== window.parent || window.parent === window) { return; }
			if (event.data?.visionStudioProbe === true) {
				announce(true);
				return;
			}
			const tab = event.data?.visionView;
			if (typeof tab === 'string' && Object.hasOwn(tabs, tab)) {
				void commands.executeCommand('vision.' + tab);
			}
		};
		window.addEventListener('message', receive);
		const leaving = () => announce(false);
		window.addEventListener('pagehide', leaving);
		this._register(toDisposable(() => {
			window.removeEventListener('message', receive);
			window.removeEventListener('pagehide', leaving);
			leaving();
		}));
		announce(true);
		this._register(status.addEntry({
			name: 'vision.dev', text: '$(layers) vision.dev', ariaLabel: 'Open the vision.dev environment',
			tooltip: 'Nix environment and workspace tools', command: 'vision.environment'
		}, 'vision.studio.status', StatusbarAlignment.LEFT, 1000));
	}
}
registerWorkbenchContribution2('vision.studio.status', VisionStatus, WorkbenchPhase.AfterRestored);
