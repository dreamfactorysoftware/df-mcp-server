import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { InMemoryTransport } from '@modelcontextprotocol/sdk/inMemory.js';
import { createServer, parseAvailableServicesList, parseMcpConfig } from '../utils/utils.js';
import { SessionService } from './session.service.js';
import { isFacadeTool, lazyStateFor } from './lazy.service.js';
import { annotationsFor } from './args.js';
import { sanitizeApiName } from './tool-utils.js';
import { runnablesFrom, semanticToolNames } from './semantic-tools.service.js';
import { baseTools } from './tools.service.js';
import { instructionPartsOf } from './instructions.js';
const LAZY_MODES = ['auto', 'on', 'off'];
// Every database verb any opt-in can register (get_semantics under semantic_catalog).
const DB_VERBS = new Set(baseTools({ semanticCatalog: true }).map(t => t.name));
// ponytail: the only global tool that creates something; extend if more land.
const GLOBAL_WRITE = new Set(['request_access']);
export async function previewCatalog(input) {
    const serviceName = typeof input.serviceName === 'string' && input.serviceName !== '' ? input.serviceName : 'preview';
    const config = parseMcpConfig(input._mcpConfig);
    if (LAZY_MODES.includes(input.lazyMode)) {
        config.lazyMode = input.lazyMode;
    }
    // Base URL is never called — no tool runs — but ApiConfig requires one.
    const apiConfigs = Array.isArray(input._mcpAvailableServices)
        ? parseAvailableServicesList(input._mcpAvailableServices, 'http://preview.invalid/api/v2') ?? []
        : [];
    const blocks = (input._mcpSemantics && typeof input._mcpSemantics === 'object' ? input._mcpSemantics : {});
    const semanticRunnables = config.semanticTools
        ? apiConfigs.filter(c => c.category === 'database').flatMap(c => runnablesFrom(c.name, blocks[c.name]))
        : [];
    const semanticNames = semanticToolNames(semanticRunnables, apiConfigs, config.toolStyle);
    const semantic = new Map(semanticRunnables.map((r, i) => [semanticNames[i], r.service]));
    const server = createServer(serviceName, apiConfigs, new SessionService(), config.disabledTools, config.customTools, config.lazyMode, config.toolStyle, config.allowWrites, { ...config, semanticRunnables });
    const client = new Client({
        name: typeof input.clientName === 'string' && input.clientName !== '' ? input.clientName : 'df-admin-preview',
        version: '0'
    });
    const [serverSide, clientSide] = InMemoryTransport.createLinkedPair();
    try {
        await server.connect(serverSide);
        await client.connect(clientSide);
        // The real tools/list handler, with the real client name in play.
        const advertised = (await client.listTools()).tools;
        const lazy = lazyStateFor(server);
        const decision = lazy ? lazy.decide() : 'direct';
        const catalog = lazy
            ? await lazy.catalogTools()
            : { tools: advertised, bytes: JSON.stringify({ tools: advertised }).length };
        const custom = new Map((config.customTools ?? []).map(t => [t.name, t]));
        const summary = (tools) => {
            const summaries = tools.map(t => classify(t, apiConfigs, custom, semantic));
            if (input.details !== true)
                return summaries;
            const details = detailsOf(tools);
            return summaries.map((s, i) => ({ ...s, ...details[i] }));
        };
        const sent = client.getInstructions() ?? '';
        return {
            tools: summary(catalog.tools),
            count: catalog.tools.length,
            bytes: catalog.bytes,
            lazy: decision,
            facade: decision === 'lazy' ? advertised.map(t => t.name) : [],
            ...(input.details === true && decision === 'lazy' ? { facade_tools: summary(advertised) } : {}),
            instructions: { ...instructionPartsOf(server), sent, bytes: Buffer.byteLength(sent) }
        };
    }
    finally {
        await client.close().catch(() => undefined);
        await server.close().catch(() => undefined);
    }
}
export function detailsOf(tools) {
    const sizes = tools.map(t => JSON.stringify(t).length);
    const total = sizes.reduce((sum, size) => sum + size, 0);
    return tools.map((t, i) => ({
        inputSchema: t.inputSchema ?? { type: 'object' },
        bytes: sizes[i],
        tokens: Math.round(sizes[i] / 4),
        share: Math.round((sizes[i] / total) * 10_000) / 10_000
    }));
}
const readOnly = (t, verb) => t.annotations?.readOnlyHint ?? annotationsFor(verb ?? t.name).readOnlyHint === true;
function classify(t, apiConfigs, custom, semantic) {
    const base = { name: t.name, title: t.title, description: t.description };
    if (isFacadeTool(t.name)) {
        return { ...base, category: 'facade', write: t.name === 'call_tool' };
    }
    const c = custom.get(t.name);
    if (c) {
        return { ...base, category: 'custom', write: c.http_method ? c.http_method !== 'GET' : !readOnly(t) };
    }
    if (semantic.has(t.name)) {
        return { ...base, category: 'database', write: false, service: semantic.get(t.name) };
    }
    // Longest prefix first so `sales_eu_get_tables` binds to sales_eu, not sales.
    const prefixed = apiConfigs
        .map(api => ({ api, prefix: `${sanitizeApiName(api.name)}_` }))
        .sort((a, b) => b.prefix.length - a.prefix.length)
        .find(({ prefix }) => t.name.startsWith(prefix));
    if (prefixed) {
        return {
            ...base,
            category: prefixed.api.category,
            write: !readOnly(t, t.name.slice(prefixed.prefix.length)),
            service: prefixed.api.name
        };
    }
    if (DB_VERBS.has(t.name)) {
        // Merged style: one bare verb, the `service` argument picks the database.
        return { ...base, category: 'database', write: !readOnly(t) };
    }
    if (t.name.startsWith('all_')) {
        return { ...base, category: t.name === 'all_list_files' ? 'file' : 'database', write: false };
    }
    return { ...base, category: 'global', write: GLOBAL_WRITE.has(t.name) };
}
