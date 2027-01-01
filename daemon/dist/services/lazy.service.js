import { randomUUID } from 'node:crypto';
import * as z from 'zod/v4';
import { ListToolsRequestSchema } from '@modelcontextprotocol/sdk/types.js';
import { toJsonSchemaCompat } from '@modelcontextprotocol/sdk/server/zod-json-schema-compat.js';
import { normalizeObjectSchema } from '@modelcontextprotocol/sdk/server/zod-compat.js';
import { respond, respondError, handleError, canAskForAccess } from './tool-utils.js';
import { ledgerSet, ledgerBump } from './ledger.js';
import { annotationsFor, normalizeArgs, registerArgSpec, specFor } from './args.js';
const FACADE = new Set(['search_tools', 'describe_tool', 'call_tool', 'fetch_more', 'list_tools']);
export const isFacadeTool = (name) => FACADE.has(name);
const HOT_MAX = 8;
const PAGE_KEEP = 64;
const FETCH_MAX = 12_000;
const SHORT_DESC = 160;
const STRUCTURED_DUP_CHARS = 1_000;
const NOISE_KEYS = new Set(['trace', 'stack', 'stacktrace', 'stackTrace', 'stack_trace']);
const SCHEMA_NOISE_KEYS = new Set(['$schema', 'examples', 'title', '$id', '$comment']);
const env = (k, d) => {
    const n = Number(process.env[k]);
    return Number.isFinite(n) && n > 0 ? n : d;
};
export const LAZY_THRESHOLD_BYTES = env('MCP_LAZY_THRESHOLD_BYTES', 32 * 1024); // ≈ 8k tokens
export const PAGE_CHARS = Math.max(500, env('MCP_LAZY_PAGE_CHARS', 6_000));
const PASSTHROUGH = (process.env.MCP_LAZY_PASSTHROUGH ?? 'codex,grok,hermes')
    .split(',').map(s => s.trim().toLowerCase()).filter(Boolean);
// ---------------------------------------------------------------------------
// Process-wide state. ponytail: hot tools and page handles live in daemon
// memory — they survive sessions, not restarts, and are per node. Move them to
// PHP (mcp_server_config) if multi-node deployments need shared hot sets.
// ---------------------------------------------------------------------------
const hotByService = new Map();
const pages = new Map(); // handle -> full text, insertion-ordered LRU
export function recordHot(service, name) {
    const list = (hotByService.get(service) ?? []).filter(n => n !== name);
    list.push(name);
    hotByService.set(service, list.slice(-HOT_MAX));
}
export function storePage(text) {
    const handle = randomUUID();
    pages.set(handle, text);
    while (pages.size > PAGE_KEEP)
        pages.delete(pages.keys().next().value);
    return handle;
}
export function fetchPage(handle, offset = 0, limit = PAGE_CHARS) {
    const full = pages.get(handle);
    if (full === undefined)
        throw new Error(`unknown or expired handle ${handle}`);
    if (offset >= full.length)
        throw new Error(`offset ${offset} is past the end (${full.length} chars)`);
    const take = Math.min(Math.max(1, limit), FETCH_MAX);
    const text = full.slice(offset, offset + take);
    const end = offset + text.length;
    return { handle, offset, end, total: full.length, more: end < full.length, text };
}
// ---------------------------------------------------------------------------
// Pure helpers (ported from agent-cockpit gateway: search.rs, shape.rs)
// ---------------------------------------------------------------------------
export function tokenize(s) {
    return s.toLowerCase().split(/[^a-z0-9]+/).filter(Boolean);
}
const K1 = 1.2, B = 0.75, SUBSTRING_MIN = 3, MAX_QUERY_TERMS = 32, EXACT_NAME = 8, NAME_CONTAINS = 3;
/** Okapi BM25 over name + description + parameter names; query terms ≥3 chars also prefix-match. */
export class SearchIndex {
    docs;
    avgdl;
    constructor(entries) {
        this.docs = entries.map(e => {
            const nameToks = tokenize(e.name);
            const tokens = [...nameToks, ...nameToks, e.name.toLowerCase(), ...tokenize(e.description), ...(e.params ?? []).flatMap(tokenize)];
            const tf = new Map();
            for (const t of tokens)
                tf.set(t, (tf.get(t) ?? 0) + 1);
            return { name: e.name.toLowerCase(), tf, len: tokens.length };
        });
        this.avgdl = this.docs.length ? this.docs.reduce((a, d) => a + d.len, 0) / this.docs.length : 1;
    }
    /** Indices of matching docs, best first; ties broken by catalog order. */
    rank(query, limit) {
        const terms = tokenize(query).slice(0, MAX_QUERY_TERMS);
        const full = query.trim().toLowerCase();
        if (terms.length === 0 && !full)
            return [];
        const n = this.docs.length;
        const idfs = terms.map(t => {
            const df = this.docs.filter(d => termTf(d, t) > 0).length;
            return Math.log((n - df + 0.5) / (df + 0.5) + 1);
        });
        const scored = [];
        this.docs.forEach((doc, i) => {
            let score = 0;
            terms.forEach((t, j) => {
                const tf = termTf(doc, t);
                if (tf > 0)
                    score += idfs[j] * (tf * (K1 + 1)) / (tf + K1 * (1 - B + B * doc.len / this.avgdl));
            });
            if (full) {
                if (doc.name === full)
                    score += EXACT_NAME;
                else if (doc.name.includes(full))
                    score += NAME_CONTAINS;
            }
            if (score > 0)
                scored.push([score, i]);
        });
        scored.sort((a, b) => b[0] - a[0] || a[1] - b[1]);
        return scored.slice(0, Math.max(1, limit)).map(([, i]) => i);
    }
}
function termTf(doc, term) {
    const exact = doc.tf.get(term);
    if (exact)
        return exact;
    if (term.length < SUBSTRING_MIN)
        return 0;
    let best = 0;
    for (const [t, tf] of doc.tf)
        if (t.startsWith(term) && tf > best)
            best = tf;
    return best;
}
export function stripKeys(v, keys) {
    if (Array.isArray(v))
        return v.map(x => stripKeys(x, keys));
    if (v && typeof v === 'object') {
        const out = {};
        for (const [k, val] of Object.entries(v))
            if (!keys.has(k))
                out[k] = stripKeys(val, keys);
        return out;
    }
    return v;
}
/** Minify JSON text (also JSON after a text prefix like "Error during x: {…}") and drop trace/stack keys. */
export function shapeText(text) {
    const start = text.search(/[{[]/);
    if (start < 0)
        return text;
    try {
        const body = JSON.parse(text.slice(start).trimEnd());
        return text.slice(0, start) + JSON.stringify(stripKeys(body, NOISE_KEYS));
    }
    catch {
        return text;
    }
}
export function compactSchema(schema) {
    const strip = (v) => {
        if (Array.isArray(v))
            return v.map(strip);
        if (v && typeof v === 'object') {
            const out = {};
            for (const [k, val] of Object.entries(v)) {
                if (SCHEMA_NOISE_KEYS.has(k) || (k === 'description' && val === ''))
                    continue;
                out[k] = strip(val);
            }
            return out;
        }
        return v;
    };
    return strip(schema);
}
export function shortDesc(s, max = SHORT_DESC) {
    const flat = s.split(/\s+/).join(' ');
    if (flat.length <= max)
        return flat;
    let cut = flat.slice(0, max);
    const sp = cut.lastIndexOf(' ');
    if (sp > max / 2)
        cut = cut.slice(0, sp);
    return cut + '…';
}
export function toJsonSchema(schema) {
    const obj = normalizeObjectSchema(schema);
    return obj ? toJsonSchemaCompat(obj, { strictUnions: true, pipeStrategy: 'input' }) : { type: 'object' };
}
const readOnly = (t) => t.annotations?.readOnlyHint === true;
// ---------------------------------------------------------------------------
// Per-server state
// ---------------------------------------------------------------------------
export class LazyState {
    service;
    mode;
    server;
    catalog = new Map();
    /** Hot tools are frozen at session start so the advertised list never changes mid-session. */
    hot;
    /** Tools registered as pinned: listed even when the facade is on. */
    pinned = new Set();
    decision;
    index;
    names = [];
    fullList;
    catalogBytes = 0;
    facadeBytes = 0;
    /** The SDK's own tools/list handler, captured before we override it, so non-lazy lists stay byte-identical to `off`. */
    sdkList;
    /** Client name forwarded by PHP (X-Mcp-Client-Name); used when this server never saw the client's initialize. */
    clientHint;
    constructor(service, mode, server) {
        this.service = service;
        this.mode = mode;
        this.server = server;
        this.hot = hotByService.get(service) ?? [];
    }
    register(entry) {
        this.catalog.set(entry.name, entry);
        if (entry.pinned)
            this.pinned.add(entry.name);
    }
    /** Full tools/list entries for every registered tool (facade included), as the SDK would emit them. */
    async allTools(extra) {
        if (!this.fullList) {
            this.fullList = this.sdkList
                ? (await this.sdkList({ method: 'tools/list' }, extra)).tools
                : [...this.catalog.values()].map(t => ({
                    name: t.name, title: t.title, description: t.description, inputSchema: toJsonSchema(t.schema)
                }));
            const facade = this.fullList.filter((t) => FACADE.has(t.name) || this.hot.includes(t.name) || this.pinned.has(t.name));
            this.catalogBytes = JSON.stringify({ tools: this.fullList.filter((t) => !FACADE.has(t.name) && !this.pinned.has(t.name)) }).length;
            this.facadeBytes = JSON.stringify({ tools: facade }).length;
        }
        return this.fullList;
    }
    /**
     * The catalog as tools/list advertises it with the facade off, and its
     * serialized size (what `auto` compares against LAZY_THRESHOLD_BYTES).
     * For the catalog preview; needs a prior tools/list on this server.
     */
    async catalogTools() {
        const all = await this.allTools();
        return { tools: all.filter((t) => !FACADE.has(t.name)), bytes: this.catalogBytes };
    }
    decide() {
        if (this.decision)
            return this.decision;
        if (!this.fullList)
            throw new Error('lazy: tools/list must run before the mode is decided');
        const client = (this.server.server.getClientVersion()?.name ?? this.clientHint ?? '').toLowerCase();
        if (PASSTHROUGH.some(p => client.includes(p)))
            this.decision = 'passthrough';
        else if (this.mode === 'on' || this.catalogBytes > LAZY_THRESHOLD_BYTES)
            this.decision = 'lazy';
        else
            this.decision = 'direct';
        console.log(`[lazy] ${this.service}: mode=${this.mode} client=${client || '?'} catalog=${this.catalogBytes}B → ${this.decision}`);
        return this.decision;
    }
    /** False until the client has listed tools: a call before tools/list is served exactly as in `off`. */
    isLazy() {
        return this.fullList !== undefined && this.decide() === 'lazy';
    }
    /**
     * Stateless daemon: every request gets a fresh server that never saw the
     * client's tools/list, so without this the "call before list" rule would
     * disable shaping, paging, hot tools and the ledger on every call. Measure
     * the catalog up front so isLazy() answers from mode and size alone.
     */
    async prime() {
        await this.allTools();
    }
    /** What tools/list returns for this session. */
    async listTools(extra) {
        const all = await this.allTools(extra);
        this.ledger({});
        if (!this.isLazy())
            return all.filter((t) => !FACADE.has(t.name));
        return all.filter((t) => FACADE.has(t.name) || this.hot.includes(t.name) || this.pinned.has(t.name));
    }
    /** Attach the savings ledger for this request; PHP copies it into mcp_request_log. */
    ledger(extra) {
        if (!this.fullList)
            return;
        const tokens = (b) => Math.round(b / 4);
        ledgerSet({
            mode: this.decide(),
            catalog_tokens: tokens(this.catalogBytes),
            preamble_saved_per_turn: this.isLazy() ? tokens(this.catalogBytes - this.facadeBytes) : 0,
            result_chars_withheld: extra.result_chars_withheld ?? 0,
            facade_calls: extra.facade_calls ?? 0
        });
    }
    /** Post-process a catalog tool result: hot-set bookkeeping, shaping, paging. No-op unless lazy. */
    finish(name, result, facade = false) {
        if (!this.isLazy())
            return result;
        recordHot(this.service, name);
        let withheld = 0;
        const r = result;
        const content = r.content.map(block => {
            if (block.type !== 'text')
                return block;
            const shaped = shapeText(block.text);
            if (shaped.length <= PAGE_CHARS)
                return { ...block, text: shaped };
            const handle = storePage(shaped);
            withheld += shaped.length - PAGE_CHARS;
            const trailer = `\n[paged: ${shaped.length} chars total, ${shaped.length - PAGE_CHARS} withheld. ` +
                `Call fetch_more {"handle":"${handle}","offset":${PAGE_CHARS}} for the next slice; ` +
                `narrow the query (filter, limit, fields) to avoid paging.]`;
            return { ...block, text: shaped.slice(0, PAGE_CHARS) + trailer };
        });
        const out = { ...r, content };
        if (r.structuredContent !== undefined && content.some(b => b.type === 'text') &&
            JSON.stringify(r.structuredContent).length > STRUCTURED_DUP_CHARS) {
            delete out.structuredContent;
        }
        this.ledger({ result_chars_withheld: withheld, facade_calls: facade ? 1 : 0 });
        return out;
    }
    search(query, limit) {
        if (!this.index) {
            this.names = [...this.catalog.keys()].filter(n => !FACADE.has(n));
            this.index = new SearchIndex(this.names.map(n => {
                const t = this.catalog.get(n);
                const shape = t.schema?.shape ?? {};
                return { name: n, description: t.description, params: Object.keys(shape) };
            }));
        }
        const hits = this.index.rank(query, limit).map(i => this.catalog.get(this.names[i]));
        const out = {
            tools: hits.map(t => ({ name: t.name, description: shortDesc(t.description), read_only: readOnly(t) }))
        };
        // Unambiguous hit: include the schema so no describe_tool round trip is needed.
        if (hits.length === 1 || hits[0]?.name.toLowerCase() === query.trim().toLowerCase()) {
            out.schema = { name: hits[0].name, inputSchema: compactSchema(toJsonSchema(hits[0].schema)) };
        }
        return out;
    }
    /**
     * Every catalog tool, in registration order. search() ranks and can only
     * return what scores against a query, so with the facade on there is
     * otherwise no way for a client to learn the full inventory.
     */
    list(offset = 0, limit = 100, namesOnly = false) {
        const names = [...this.catalog.keys()].filter(n => !FACADE.has(n));
        const start = Math.min(Math.max(0, offset), names.length);
        const page = names.slice(start, start + Math.max(1, limit));
        const out = {
            total: names.length,
            offset: start,
            count: page.length,
            tools: namesOnly
                ? page
                : page.map(n => {
                    const t = this.catalog.get(n);
                    return { name: n, description: shortDesc(t.description), read_only: readOnly(t) };
                })
        };
        const next = start + page.length;
        if (next < names.length) {
            out.next_offset = next;
        }
        return out;
    }
    describe(name) {
        const t = this.catalog.get(name);
        if (!t || FACADE.has(name))
            return respondError(`unknown tool ${name}; use search_tools`);
        return respond({ name, description: t.description, read_only: readOnly(t), annotations: t.annotations, inputSchema: compactSchema(toJsonSchema(t.schema)) });
    }
    async call(name, args, context) {
        const t = this.catalog.get(name);
        if (!t || FACADE.has(name))
            return respondError(`unknown tool ${name}; use search_tools`);
        // Same alias/unknown-key handling as a direct call (installArgNormalizer), then Zod.
        const norm = normalizeArgs(t.spec ?? specFor(t.schema), args ?? {});
        ledgerBump({ arg_aliases: norm.aliases.length, arg_errors: norm.errors.length });
        const parsed = norm.errors.length ? undefined : t.schema.safeParse(norm.args);
        if (!parsed?.success) {
            this.ledger({ facade_calls: 1 });
            // Error and schema in one result so the model can retry without describe_tool.
            return {
                isError: true,
                content: [{ type: 'text', text: JSON.stringify({
                            error: `invalid arguments for ${name}`,
                            issues: parsed ? parsed.error.issues.map(i => `${i.path.join('.') || '(root)'}: ${i.message}`) : norm.errors,
                            schema: compactSchema(toJsonSchema(t.schema))
                        }) }]
            };
        }
        try {
            return this.finish(name, await t.handler(parsed.data, context), true);
        }
        catch (error) {
            return this.finish(name, respondError(handleError(error, name, canAskForAccess(this.server))), true);
        }
    }
}
const states = new WeakMap();
export const lazyStateFor = (server) => states.get(server);
export function createLazyState(server, service, mode) {
    const state = new LazyState(service, mode, server);
    states.set(server, state);
    return state;
}
/** `prefix` is the API name in front of each tool; none where the tools are shared by all APIs. */
export const lazyInstructions = (prefix) => [
    '',
    '## Lazy tool loading',
    'If the tool list shows `search_tools`, `describe_tool`, `call_tool` and `fetch_more`, the full catalog is hidden to save context.',
    prefix === undefined
        ? 'Run any catalog tool with `call_tool(name, arguments)`, e.g. `call_tool("get_data_model", {})`.'
        : `Run any catalog tool with \`call_tool(name, arguments)\` — e.g. \`call_tool("${prefix}_get_data_model", {})\` — where \`${prefix}\` is the API name shown above.`,
    'Use `search_tools(query)` to find a tool and `describe_tool(name)` for its argument schema; a wrong call returns the schema with the error.',
    'Long results are paged: the first page carries a handle, `fetch_more(handle, offset)` returns the rest. Tools listed next to the facade were used recently and can be called directly.'
].join('\n');
/** Register the facade and override tools/list. Call after every other tool is registered, before connect. */
export function installLazyFacade(server, state) {
    const facade = (name, title, description, schema, handler) => {
        const annotations = annotationsFor(name);
        const spec = specFor(schema);
        registerArgSpec(server, name, spec);
        state.register({ name, title, description, schema, handler, annotations, spec });
        server.registerTool(name, { title, description, inputSchema: schema, annotations }, async (params, ctx) => {
            try {
                return await handler(params ?? {}, ctx ?? {});
            }
            catch (error) {
                return respondError(handleError(error, name, canAskForAccess(server)));
            }
        });
    };
    facade('search_tools', 'Search Tools', 'Find catalog tools by BM25 ranking over names, descriptions and parameter names. Returns name + one-line description (no schemas) — then use describe_tool or call_tool.', z.object({
        query: z.string().describe('Natural-language or keyword query'),
        limit: z.number().int().min(1).max(50).optional().describe('Max hits (default 8)')
    }), async ({ query, limit }) => {
        const r = respond(state.search(String(query).slice(0, 500), limit ?? 8));
        state.ledger({ facade_calls: 1 });
        return r;
    });
    facade('list_tools', 'List Tools', 'Enumerate the whole tool catalog, in registration order — search_tools ranks, this one lists. Paged; pass names_only for the cheapest full inventory.', z.object({
        offset: z.number().int().min(0).optional().describe('Index to start from (default 0)'),
        limit: z.number().int().min(1).max(500).optional().describe('Max tools per page (default 100)'),
        names_only: z.boolean().optional().describe('Return names only, without descriptions')
    }), async ({ offset, limit, names_only }) => {
        const r = respond(state.list(offset ?? 0, limit ?? 100, names_only === true));
        state.ledger({ facade_calls: 1 });
        return r;
    });
    facade('describe_tool', 'Describe Tool', "Return one catalog tool's full input schema.", z.object({ name: z.string().describe('Exact catalog tool name') }), async ({ name }) => {
        const r = state.describe(name);
        state.ledger({ facade_calls: 1 });
        return r;
    });
    facade('call_tool', 'Call Tool', 'Invoke a catalog tool by name after validating its arguments. A validation error returns the schema in the same result.', z.object({
        name: z.string().describe('Exact catalog tool name'),
        arguments: z.record(z.string(), z.unknown()).optional().describe('Arguments for the catalog tool')
    }), async ({ name, arguments: args }, ctx) => state.call(name, args ?? {}, ctx));
    facade('fetch_more', 'Fetch More', 'Return the next slice of a paged tool result (see the handle in the result). Prefer narrowing the original query.', z.object({
        handle: z.string().describe('Handle from a paged result'),
        offset: z.number().int().min(0).optional().describe('Character offset to start from'),
        limit: z.number().int().min(1).optional().describe(`Max characters to return (default ${PAGE_CHARS})`)
    }), async ({ handle, offset, limit }) => {
        state.ledger({ facade_calls: 1 });
        return respond(fetchPage(handle, offset, limit));
    });
    // Replace the SDK's tools/list with the mode-aware one. The SDK's own handler
    // is already installed (registerTool above); keep it so full lists stay
    // byte-identical to `off`, then overwrite it.
    // ponytail: _requestHandlers is SDK-private; if it moves we fall back to our own serializer.
    state.sdkList = server.server._requestHandlers?.get('tools/list');
    server.server.setRequestHandler(ListToolsRequestSchema, async (_req, extra) => ({ tools: (await state.listTools(extra)) }));
}
