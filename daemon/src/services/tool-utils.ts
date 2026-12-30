import * as z from 'zod/v4';
import { AsyncLocalStorage } from 'node:async_hooks';
import type { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import type { DFAuthConfig } from './dreamfactory.service.js';
import type { SessionService } from './session.service.js';
import type { ApiConfig } from '../types.js';
import { CallToolRequestSchema, type ToolAnnotations } from '@modelcontextprotocol/sdk/types.js';
import { lazyStateFor } from './lazy.service.js';
import { forAgents, refusalOf, type CanAsk } from './refusal.js';
import { annotationsFor, registerArgSpec, serviceNameMap, specFor } from './args.js';
import type { Mentions } from './tool-mentions.js';

export type RegisterOptions = {
  /** Override the verb-prefix heuristic (custom tools know their HTTP method). */
  annotations?: ToolAnnotations;
  /** Merged mode: lowercased service name/label -> name, so `service` accepts labels. */
  serviceNames?: Map<string, string>;
  /** Lazy facade: keep this tool in tools/list and out of the catalog size (named semantic tools). */
  pinned?: boolean;
  /** Described by an administrator (custom and semantic tools): the text stays as it is. */
  ownWords?: boolean;
};

type TextBlock = { type: 'text'; text: string };
type ImageBlock = { type: 'image'; data: string; mimeType: string };
type AudioBlock = { type: 'audio'; data: string; mimeType: string };

export type ToolResponse = {
  content: Array<TextBlock | ImageBlock | AudioBlock>;
  isError?: boolean;
};

/**
 * Result style for the tool call being served. compact_results (endpoint
 * opt-in) switches tool results to compact JSON: pretty-printing cost a third
 * more bytes on every result (measured 32-39% on data models, row reads and
 * the semantic catalog). Off (default) keeps 1.4.1's pretty JSON. Scoped per
 * tools/call by installCompactResults, so every respond() under that call
 * (database, file, custom, global and lazy-facade tools alike) follows it.
 */
const resultStyle = new AsyncLocalStorage<{ compact: boolean }>();

export const withCompactResults = <T>(fn: () => T): T => resultStyle.run({ compact: true }, fn);

/** Wrap the tools/call handler so results under it are compact JSON. Install last. */
export function installCompactResults(server: McpServer): void {
  // ponytail: _requestHandlers is SDK-private (same trick as installArgNormalizer and the lazy tools/list override).
  const sdk = (server.server as any)._requestHandlers?.get('tools/call');
  if (!sdk) return;
  server.server.setRequestHandler(CallToolRequestSchema, (request, extra) => withCompactResults(() => sdk(request, extra)));
}

export const respond = (data: unknown): ToolResponse => {
  let text: string;
  try {
    text = (resultStyle.getStore()?.compact ? JSON.stringify(data) : JSON.stringify(data, null, 2)) ?? 'null';
  } catch {
    text = String(data);
  }
  return { content: [{ type: 'text', text }] };
};

export const respondError = (message: string): ToolResponse => ({
  content: [{ type: 'text', text: message }],
  isError: true
});

/** How the caller of this server can ask for access: with the tool, or 'person' where only agents would get it. */
export const canAskForAccess = (server: McpServer): CanAsk =>
  noAgents.has(server) ? 'person' : mentions.get(server)?.isOn('request_access') ?? false;

/** The words of an error in a result that has others beside it, one for each service. */
export const saidOf = (error: unknown, server: McpServer): string => error instanceof Error
  ? refusalOf(error, canAskForAccess(server)) ?? forAgents(error.message)
  : String(error);

/** @param canAsk whether the server has the tool request_access, see canAskForAccess() */
export const handleError = (error: unknown, operation: string, canAsk: CanAsk = false): string => {
  if (!(error instanceof Error)) {
    return `Unknown error during ${operation}: ${String(error)}`;
  }

  // Every DF sub-call carries the key/session the PHP proxy already validated,
  // so a 403 - or the 401 df-core raises when a key-only role has no access to
  // the resource - is a matter of the role, not of the credentials. Say so, or
  // the model wastes turns re-authenticating.
  const refusal = refusalOf(error, canAsk);
  if (refusal !== undefined) {
    return refusal;
  }
  const message = forAgents(error.message ?? '');
  if (message.includes('Authentication failed') || message.includes('401')) {
    return `Authentication Error: ${message}`;
  }
  if (message.includes('Network error') || message.includes('Unable to connect')) {
    return `Connection Error: ${message}`;
  }
  if (message.includes('Resource not found') || message.includes('404')) {
    return `Resource Error: ${message}`;
  }
  if (message.includes('Validation error') || message.includes('422')) {
    return `Validation Error: ${message}`;
  }
  if (message.includes('Server error') || message.includes('500')) {
    return `Server Error: ${message}`;
  }
  return `Error during ${operation}: ${message}`;
};

/**
 * Verbs that change data. With allow_writes=false these are never registered,
 * in either tool style, so neither tools/list nor the lazy facade can reach them.
 */
export const WRITE_VERBS = new Set([
  'create_records', 'update_records', 'delete_records',
  'call_stored_procedure', 'call_stored_function',
  'create_file', 'create_folder', 'delete_file'
]);

/**
 * Sanitize API name for use as a tool prefix.
 * Converts to lowercase, replaces non-alphanumeric chars with underscores.
 */
export function sanitizeApiName(name: string): string {
  return name
    .toLowerCase()
    .replace(/[^a-z0-9]/g, '_')
    .replace(/_+/g, '_')
    .replace(/^_|_$/g, '');
}

export function getAuth(sessionManager: SessionService, sessionId?: string): DFAuthConfig {
  // Always consult the manager: in stateless mode there is no session ID and the
  // per-request config is served from the default slot.
  const sessionConfig = sessionManager.getConfig(sessionId);
  const sessionToken = sessionConfig?.sessionToken || undefined;
  const apiKey = sessionConfig?.apiKey || undefined;

  // At least one credential is required. API-key-only auth is valid when the
  // key's app has a role assigned (validated by the PHP proxy).
  if (!sessionToken && !apiKey) {
    throw new Error('DreamFactory session not found. Please authenticate via OAuth or provide an API key.');
  }

  return { sessionToken, apiKey };
}

const mentions = new WeakMap<McpServer, Mentions>();
/** What the descriptions of this server may say about other tools. Set before the first tool is registered. */
export const setMentions = (server: McpServer, value: Mentions): void => { mentions.set(server, value); };

const noAgents = new WeakSet<McpServer>();
/** The caller of this server is no agent, and is not offered request_access for that reason alone. */
export const setNoAgent = (server: McpServer): void => { noAgents.add(server); };
export const mentionsFor = (server: McpServer): Mentions | undefined => mentions.get(server);

/** The arguments of the tool `name`, described without tools that are off. */
function describedFor(name: string, schema: z.ZodTypeAny, said?: Mentions): z.ZodTypeAny {
  const shape = (schema as any)?.shape as Record<string, z.ZodTypeAny> | undefined;
  if (!said || !shape) return schema;
  const changed: Record<string, z.ZodTypeAny> = {};
  for (const [key, arg] of Object.entries(shape)) {
    const text = arg?.description;
    const kept = text === undefined ? undefined : said.text(name, text);
    if (kept !== undefined && kept !== text) changed[key] = arg.describe(kept);
  }
  return Object.keys(changed).length ? (schema as any).extend(changed) : schema;
}

export function createToolRegistrar(server: McpServer, disabledTools?: Set<string>) {
  return (
    name: string,
    title: string,
    fullDescription: string,
    fullSchema: z.ZodTypeAny,
    handler: (params: any, context: { sessionId?: string }) => Promise<ToolResponse>,
    opts: RegisterOptions = {}
  ) => {
    if (disabledTools?.has(name)) {
      return;
    }
    const said = opts.ownWords ? undefined : mentionsFor(server);
    const description = said?.text(name, fullDescription) ?? fullDescription;
    const schema = describedFor(name, fullSchema, said);
    const annotations = opts.annotations ?? annotationsFor(name);
    const spec = specFor(schema, opts.serviceNames);
    registerArgSpec(server, name, spec);
    // Lazy mode keeps a catalog of every tool so the facade can search,
    // describe and call them by name; results are shaped/paged when active.
    const lazy = lazyStateFor(server);
    lazy?.register({ name, title, description, schema, handler, annotations, spec, pinned: opts.pinned });
    server.registerTool(
      name,
      { title, description, inputSchema: schema, annotations },
      async (params, context) => {
        console.log(`[tool] ${name} called`);
        try {
          const result = await handler(params ?? {}, context ?? {});
          console.log(`[tool] ${name} completed, isError=${result?.isError ?? false}`);
          return lazy ? lazy.finish(name, result) : result;
        } catch (error) {
          console.error(`[tool] ${name} unhandled error:`, error);
          const failed = respondError(handleError(error, name, canAskForAccess(server)));
          return lazy ? lazy.finish(name, failed) : failed;
        }
      }
    );
  };
}

/**
 * A verb that can be registered once per service (prefixed mode) or once for
 * the whole connection (merged mode). Database and file tools share this shape,
 * so both styles are driven from the same definitions.
 */
/**
 * How a tool for one service is called under the active tool style: `prefix` for
 * prefixed tools (`{prefix}_{verb}`), `service` when merged tools need a
 * `service` argument, neither for a single-service merged collapse. `runWith`
 * (semantic_tools): how to call a catalog entry's named tool, when it has one.
 */
export type CallStyle = {
  prefix?: string;
  service?: string;
  runWith?: (service: string, kind: 'metric' | 'query', entry: unknown) => { tool: string; arguments: Record<string, unknown> } | undefined;
  /** Whether a verb of the service in question is on; left out: all of them are. */
  isOn?: (verb: string) => boolean;
};

export type MergedToolDefinition = {
  name: string;
  title: string;
  description: string;
  schema: z.ZodTypeAny;
  handler: (
    params: any,
    context: { sessionId?: string },
    apiConfig: ApiConfig,
    auth: DFAuthConfig,
    call?: CallStyle
  ) => Promise<ToolResponse>;
};

/**
 * Merged registration shared by database and file services (tool_style = 'merged').
 *
 * The prefixed scheme emits every verb once per service, so five services cost
 * 5 x N tools even though the schemas are identical apart from the prefix.
 * Merged mode registers each verb once and selects the backend with a `service`
 * argument.
 *
 * Per-service disables are preserved, not discarded. disabled_tools entries are
 * prefixed (dvdstore_delete_records, logs_delete_file), and a merged tool spans
 * every service, so:
 *
 *   - a verb disabled for EVERY exposed service (or disabled by its bare name)
 *     is not registered at all;
 *   - a verb disabled for SOME services is registered, but only the services it
 *     is still allowed on appear in the `service` enum, and the handler rejects
 *     any other service as a second line of defence. Without this, flipping
 *     tool_style to merged would silently re-enable a destructive tool an admin
 *     had turned off for one service.
 *
 * When exactly one service is allowed for a verb there is nothing to
 * disambiguate, so the `service` argument is omitted entirely and the call stays
 * a one-argument call.
 */
export function registerMergedTools(
  server: McpServer,
  sessionManager: SessionService,
  configs: ApiConfig[],
  tools: MergedToolDefinition[],
  opts: { targetNoun: string; logLabel: string; disabledTools?: Set<string>; runWith?: CallStyle['runWith'] }
) {
  if (configs.length === 0) {
    return;
  }

  const { targetNoun, logLabel, disabledTools, runWith } = opts;
  const registerTool = createToolRegistrar(server, disabledTools);
  const notes: string[] = [];
  const onFor = (config: ApiConfig) => (verb: string): boolean =>
    !disabledTools?.has(verb) && !disabledTools?.has(`${sanitizeApiName(config.name)}_${verb}`);

  for (const tool of tools) {
    // Services this verb is still permitted on, after per-service disables.
    const allowed = configs.filter(
      c => !disabledTools?.has(`${sanitizeApiName(c.name)}_${tool.name}`)
    );

    // Bare-name disable, or disabled everywhere: drop the tool entirely.
    if (disabledTools?.has(tool.name) || allowed.length === 0) {
      continue;
    }

    const blocked = configs.filter(c => !allowed.includes(c));
    if (blocked.length > 0) {
      notes.push(`${tool.name}: ${allowed.map(c => c.name).join(', ')} (blocked: ${blocked.map(c => c.name).join(', ')})`);
    }

    const allowedNames = allowed.map(c => c.name);
    const byName = new Map(allowed.map(c => [c.name, c]));
    const only = allowed.length === 1 ? allowed[0] : undefined;

    const schema = only
      ? tool.schema
      : (tool.schema as any).extend({
          service: z
            .enum(allowedNames as [string, ...string[]])
            .describe(`Which ${targetNoun} to target. One of: ${allowedNames.join(', ')}`)
        });

    const description = only
      ? `[${only.name}] ${tool.description}`
      : `${tool.description} Pass service= to choose the ${targetNoun} (${allowedNames.join(', ')}).`;

    registerTool(
      tool.name,
      tool.title,
      description,
      schema,
      async (params, context) => {
        const auth = getAuth(sessionManager, context.sessionId);
        if (only) {
          return tool.handler(params, context, only, auth, { runWith, isOn: onFor(only) });
        }
        const { service, ...rest } = (params ?? {}) as { service?: string };
        const apiConfig = service ? byName.get(service) : undefined;
        if (!apiConfig) {
          // Either no service was given, or one that is disabled for this verb
          // / not exposed at all. Say which, without leaking disabled names.
          return respond({
            error: service
              ? `"${tool.name}" is not available for service "${service}".`
              : 'Missing required argument "service".',
            available_services: allowedNames
          });
        }
        return tool.handler(rest, context, apiConfig, auth, { service: apiConfig.name, runWith, isOn: onFor(apiConfig) });
      },
      { serviceNames: only ? undefined : serviceNameMap(allowed) }
    );
  }

  if (notes.length > 0) {
    console.log(
      `[${logLabel}] per-service disables enforced at call time; allowed services per verb: ` +
      notes.join('; ')
    );
  }
}
