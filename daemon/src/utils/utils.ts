import { Request } from 'express';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { SessionService } from '../services/session.service.js';
import { baseTools, registerDreamFactoryTools } from '../services/tools.service.js';
import { FILE_TOOL_NAMES } from '../services/file-api.tools.js';
import { registerCustomTools, functionToolsEnabled, isFunctionTool } from '../services/custom-tools.service.js';
import { registerGlobalTools } from '../services/global-tools.service.js';
import { createLazyState, installLazyFacade, lazyInstructions, type LazyMode } from '../services/lazy.service.js';
import { installArgNormalizer } from '../services/args.js';
import { DreamFactoryService, type DFAuthConfig } from '../services/dreamfactory.service.js';
import { namedRunWith, registerSemanticTools, type NamedTools, type SemanticRunnable } from '../services/semantic-tools.service.js';
import { installCompactResults, sanitizeApiName, setMentions, setNoAgent } from '../services/tool-utils.js';
import { mentionsOf } from '../services/tool-mentions.js';
import { DATA_NOTICE, joinInstructions, setInstructionParts, type InstructionSettings } from '../services/instructions.js';
import { scopesFrom } from '../services/table-scope.js';
import packageJson from '../../package.json' with { type: 'json' };
import type { ToolStyle, ApiConfig, CustomToolDefinition } from '../types.js';

export type { ApiConfig };

export function getSessionId(req: Request): string | undefined {
  const header = req.headers['mcp-session-id'];
  if (!header) {
    return undefined;
  }
  return Array.isArray(header) ? header[0] : header;
}

/**
 * Extract and normalize a header value.
 * Returns undefined for missing, empty, or whitespace-only values.
 */
function normalizeHeader(value: string | undefined): string | undefined {
  if (!value) return undefined;
  const trimmed = value.trim();
  return trimmed.length > 0 ? trimmed : undefined;
}

/**
 * Update session configuration from request headers.
 *
 * Requires the base URL and at least one auth credential (session token or
 * API key). The stored credentials are REPLACED with exactly what this
 * request carried: the PHP proxy authenticates every request and forwards the
 * complete credential set for that request's auth mode, so keeping an old
 * session token alive after a request that no longer presents one would let a
 * stale identity outlive its authentication. The apiConfigs discovered at
 * session init are preserved.
 *
 * @returns true if config was updated, false if validation failed
 */
export function updateSessionConfigFromHeaders(
  req: Request,
  sessionManager: SessionService,
  sessionId?: string
): boolean {
  if (!sessionId) {
    return false;
  }

  const baseUrl = normalizeHeader(req.header('X-Mcp-Base-Url'));
  const sessionToken = normalizeHeader(req.header('X-DreamFactory-Session-Token'));
  const apiKey = normalizeHeader(req.header('X-DreamFactory-API-Key'));

  if (!baseUrl) {
    return false;
  }

  // At least one auth method required (API-key-only is valid)
  if (!sessionToken && !apiKey) {
    return false;
  }

  const existingConfig = sessionManager.getConfig(sessionId);
  sessionManager.setConfig(sessionId, {
    url: baseUrl,
    sessionToken,
    apiKey,
    apiConfigs: existingConfig?.apiConfigs
  });
  return true;
}

export function parseConfigFromHeaders(req: Request) {
  const baseUrl = req.header('X-Mcp-Base-Url');

  if (!baseUrl) {
    throw new Error('X-Mcp-Base-Url header required for initialization requests');
  }

  return {
    baseUrl
  };
}

/** One service as PHP sends it (AvailableServices::resolve). */
type ServiceEntry = {
  id?: number;
  name: string;
  label?: string;
  type: string;
  category?: string;
  access?: unknown;
};

function toApiConfigs(services: ServiceEntry[], rootUrl: string): ApiConfig[] {
  const scopes = scopesFrom(services);
  return services.map((s, i) => ({
    name: s.name,
    baseUrl: `${rootUrl}/${s.name}`,
    category: (s.category ?? 'database') as 'database' | 'file',
    type: s.type,
    label: s.label,
    ...(scopes[i] ? { scope: scopes[i] } : {}),
  }));
}

/**
 * Parse pre-resolved services from the X-Mcp-Available-Services header.
 * The PHP layer resolves these via ServiceManager (bypasses RBAC), so the
 * daemon never needs GET system/service permission.
 */
/**
 * Parse a pre-resolved services array (from the request body envelope).
 */
export function parseAvailableServicesList(services: unknown[], rootUrl: string): ApiConfig[] | null {
  try {
    const typed = services as ServiceEntry[];

    // Empty is a real catalog (scoped connection with no backends), not "missing".
    return toApiConfigs(typed, rootUrl);
  } catch (e) {
    console.warn('[parseAvailableServicesList] Failed to parse services:', e);
    return null;
  }
}

/**
 * Parse pre-resolved services from the X-Mcp-Available-Services header (legacy).
 */
function parseAvailableServicesHeader(req: Request, rootUrl: string): ApiConfig[] | null {
  const header = req.header('X-Mcp-Available-Services');
  if (!header) {
    return null;
  }

  try {
    const services = JSON.parse(header) as ServiceEntry[];

    if (!Array.isArray(services)) {
      return null;
    }

    // Empty array is authoritative — PHP scoped the catalog to nothing.
    return toApiConfigs(services, rootUrl);
  } catch (e) {
    console.warn('[parseAvailableServicesHeader] Failed to parse header:', e);
    return null;
  }
}

/**
 * Discover all supported services from DreamFactory and build API configs.
 *
 * Prefers pre-resolved services from the PHP layer (body envelope or
 * X-Mcp-Available-Services header) to avoid requiring system/service GET
 * permission. Falls back to the DreamFactory API only if neither is present.
 */
export async function discoverServices(
  rootUrl: string,
  auth: DFAuthConfig,
  req?: Request,
  availableServicesFromBody?: unknown[]
): Promise<ApiConfig[]> {
  // Prefer pre-resolved services from body envelope (new path).
  // An empty array is authoritative: PHP scoped the catalog to no backends.
  // Falling through would rediscover every DB/file service and undo scoping.
  if (Array.isArray(availableServicesFromBody)) {
    const parsed = parseAvailableServicesList(availableServicesFromBody, rootUrl);
    if (parsed !== null) {
      console.log('[discoverServices] Using pre-resolved services from body:', parsed.map(s => s.name));
      return parsed;
    }
  }

  // Fallback: pre-resolved services from header (legacy path), including []
  if (req) {
    const preResolved = parseAvailableServicesHeader(req, rootUrl);
    if (preResolved !== null) {
      console.log('[discoverServices] Using pre-resolved services from header:', preResolved.map(s => s.name));
      return preResolved;
    }
  }

  // Fallback: call the API directly (requires system/service GET permission)
  console.log('[discoverServices] No pre-resolved services, falling back to API discovery...');
  console.log('[discoverServices] rootUrl:', rootUrl);

  try {
    // Discover database services
    const dbServices = await DreamFactoryService.getDatabaseServices(rootUrl, auth);
    const dbConfigs: ApiConfig[] = dbServices.map(service => ({
      name: service.name,
      baseUrl: `${rootUrl}/${service.name}`,
      category: 'database',
      type: service.type
    }));
    console.log('[discoverServices] Database services:', dbConfigs.map(c => c.name));

    // Discover file services
    const fileServices = await DreamFactoryService.getFileServices(rootUrl, auth);
    const fileConfigs: ApiConfig[] = fileServices.map(service => ({
      name: service.name,
      baseUrl: `${rootUrl}/${service.name}`,
      category: 'file',
      type: service.type
    }));
    console.log('[discoverServices] File services:', fileConfigs.map(c => c.name));

    const allConfigs = [...dbConfigs, ...fileConfigs];
    console.log('[discoverServices] Total services discovered:', allConfigs.length);

    return allConfigs;
  } catch (error) {
    console.error('[discoverServices] Error during discovery:', error);
    throw error;
  }
}

export type ParsedMcpConfig = {
  disabledTools?: Set<string>;
  customTools?: CustomToolDefinition[];
  lazyMode: LazyMode;
  toolStyle: ToolStyle;
  allowWrites: boolean;
  /** Endpoint opt-in (semantic_tools, only with semantic_catalog on): one named tool per approved metric / verified query. */
  semanticTools: boolean;
  /** Endpoint opt-in (semantic_catalog): get_semantics, enriched data model, aggregate aliases. */
  semanticCatalog: boolean;
  /** Endpoint opt-in (compact_results): compact JSON, row/group defaults, data model index and trimming. */
  compactResults: boolean;
  /** caller_is_agent: false for a caller that is known to be no agent, who is not offered request_access. */
  callerIsAgent: boolean;
} & InstructionSettings;

/** mcp_server_config booleans: only an explicit on counts (true, 1, '1', 'true'). */
const isOn = (v: unknown): boolean => [true, 1, '1', 'true'].includes(v as any);

/**
 * Read the per-service settings the daemon honours out of the `_mcpConfig`
 * envelope (or the X-Mcp-Config header). One parser for the proxied MCP
 * request and the catalog preview, so the preview can never drift from what a
 * real session gets.
 */
export function parseMcpConfig(mcpConfigData: unknown): ParsedMcpConfig {
  const parsed: ParsedMcpConfig = { lazyMode: 'auto', toolStyle: 'prefixed', allowWrites: true, semanticTools: false, semanticCatalog: false, compactResults: false, callerIsAgent: true, standardInstructions: true, dataNotice: false };
  if (!mcpConfigData || typeof mcpConfigData !== 'object' || Array.isArray(mcpConfigData)) {
    return parsed;
  }
  const data = mcpConfigData as Record<string, any>;
  if (['auto', 'on', 'off'].includes(data.lazy_mode)) {
    parsed.lazyMode = data.lazy_mode;
  }
  if (['prefixed', 'merged'].includes(data.tool_style)) {
    parsed.toolStyle = data.tool_style;
  }
  // Default true (column default); only an explicit off switches writes off.
  if ([false, 0, '0', 'false'].includes(data.allow_writes)) {
    parsed.allowWrites = false;
    console.log('Writes disabled (allow_writes=false): write verbs will not be registered');
  }
  // Opt-ins, default off: with all three off the daemon behaves exactly as 1.4.1.
  parsed.semanticCatalog = isOn(data.semantic_catalog);
  // Named tools are part of the catalog: switching the catalog off takes them away too.
  parsed.semanticTools = parsed.semanticCatalog && isOn(data.semantic_tools);
  parsed.compactResults = isOn(data.compact_results);
  // Not said by an older DreamFactory: then as before.
  parsed.callerIsAgent = data.caller_is_agent !== false;
  if (typeof data.instructions === 'string') parsed.ownInstructions = data.instructions;
  // As the column default: only an explicit off leaves the guide out.
  parsed.standardInstructions = ![false, 0, '0', 'false'].includes(data.standard_instructions);
  parsed.dataNotice = isOn(data.data_notice);
  if (Array.isArray(data.disabled_tools) && data.disabled_tools.length > 0) {
    parsed.disabledTools = new Set(data.disabled_tools as string[]);
    console.log(`Disabled tools (${parsed.disabledTools.size}):`, [...parsed.disabledTools]);
  }
  if (Array.isArray(data.custom_tools) && data.custom_tools.length > 0) {
    const customTools = (data.custom_tools as any[])
      .filter((t: any) => t.enabled !== false && t.enabled !== 0)
      .map((t: any): CustomToolDefinition => ({
        name: t.name,
        description: t.description ?? '',
        tool_type: t.tool_type ?? 'api',
        http_method: t.http_method ?? undefined,
        url: t.url ?? undefined,
        parameters: Array.isArray(t.parameters) ? t.parameters : [],
        headers: t.headers && typeof t.headers === 'object' && !Array.isArray(t.headers) ? t.headers : {},
        function: t.function ?? undefined,
        secrets: t.secrets && typeof t.secrets === 'object' && !Array.isArray(t.secrets) ? t.secrets : undefined,
      }));
    if (customTools.length > 0) {
      parsed.customTools = customTools;
      console.log(`Custom tools (${customTools.length}):`, customTools.map(t => t.name));
    }
  }
  return parsed;
}

/** Endpoint opt-ins beyond 1.4.1's positional settings. All absent = 1.4.1. */
export type ServerOptions = {
  /** semantic_tools: approved metrics / verified queries to register as named tools. */
  semanticRunnables?: SemanticRunnable[];
  /** semantic_catalog */
  semanticCatalog?: boolean;
  /** compact_results */
  compactResults?: boolean;
  /** caller_is_agent: false leaves request_access out; refusals then say whom to tell. */
  callerIsAgent?: boolean;
} & InstructionSettings;

export function createServer(
  serviceName: string,
  apiConfigs: ApiConfig[],
  sessionManager: SessionService,
  disabledTools?: Set<string>,
  customTools?: CustomToolDefinition[],
  lazyMode: LazyMode = 'auto',
  toolStyle: ToolStyle = 'prefixed',
  allowWrites = true,
  options: ServerOptions = {}
): McpServer {
  const semanticRunnables = options.semanticRunnables ?? [];
  const semanticCatalog = options.semanticCatalog === true;
  const compactResults = options.compactResults === true;
  const dbApis = apiConfigs.filter(c => c.category === 'database').map(c => c.name);
  const fileApis = apiConfigs.filter(c => c.category === 'file').map(c => c.name);

  const dbPrefixes = dbApis.map(name => name.replace(/[^a-zA-Z0-9]/g, '_'));
  const examplePrefix = dbPrefixes[0] ?? 'db';
  // Merged mode drops the per-service prefix, so the tool-usage guide below
  // must describe bare verbs instead or the model hunts for tools that do not exist.
  const merged = toolStyle === 'merged';
  const multiDb = dbApis.length > 1;
  const svcArg = merged && multiDb ? "service='<name>'" : '';
  const p = merged ? '' : examplePrefix + '_';

  // Read-only server: a custom tool can write too, unless it is a plain GET
  // request. Function tools run arbitrary server-side code, so they are hidden.
  const hiddenCustom = allowWrites
    ? []
    : (customTools ?? []).filter(t => t.tool_type === 'function' || (t.http_method ?? 'GET').toUpperCase() !== 'GET');
  if (hiddenCustom.length > 0) {
    console.log(`[allow_writes=false] hiding ${hiddenCustom.length} custom tool(s):`, hiddenCustom.map(t => t.name));
    customTools = customTools!.filter(t => !hiddenCustom.includes(t));
  }

  // Function tools are opt-in (MCP_ALLOW_FUNCTION_TOOLS=true): when off they are
  // not registered at all, and the instructions say why.
  const blockedFunctions = functionToolsEnabled() ? [] : (customTools ?? []).filter(isFunctionTool);
  if (blockedFunctions.length > 0) {
    console.log(`[function-tools-disabled] not registering ${blockedFunctions.length} function tool(s):`, blockedFunctions.map(t => t.name));
    customTools = customTools!.filter(t => !blockedFunctions.includes(t));
  }

  // Answers agents only, so no other caller is offered it.
  const noAgent = options.callerIsAgent === false && !disabledTools?.has('request_access');
  if (noAgent) disabledTools = new Set([...(disabledTools ?? []), 'request_access']);

  // Tools that are not offered here are named nowhere.
  const mentions = mentionsOf(disabledTools, apiConfigs, sanitizeApiName, {
    database: baseTools({ semanticCatalog, compactResults }).map(t => t.name),
    file: FILE_TOOL_NAMES,
  });
  const modelOn = mentions.isOn('get_data_model', merged || dbApis.length === 0 ? undefined : sanitizeApiName(dbApis[0]));

  const facts = mentions.instructions([
    `You are connected to the DreamFactory service "${serviceName}".`,
    allowWrites ? '' : 'THIS SERVER IS READ-ONLY: writes are disabled by the administrator. No tool can create, update or delete records or files, or execute stored procedures/functions. Do not look for such tools or ask to have them enabled — answer from reads and aggregates only.',
    hiddenCustom.length > 0 ? `${hiddenCustom.length} custom tool${hiddenCustom.length === 1 ? '' : 's'} hidden because writes are off.` : '',
    blockedFunctions.length > 0 ? `${blockedFunctions.length} function tool${blockedFunctions.length === 1 ? ' is' : 's are'} configured but not available: this server does not run function tools (the administrator has not set MCP_ALLOW_FUNCTION_TOOLS=true). Do not try to call ${blockedFunctions.map(t => t.name).join(', ')}.` : '',
    dbApis.length > 0 ? `Available database APIs: ${dbApis.join(', ')}` : '',
    fileApis.length > 0 ? `Available file storage APIs: ${fileApis.join(', ')}` : '',
  ].filter(Boolean).join('\n'));

  const guide = mentions.instructions([
    '## Getting Started',
    semanticRunnables.length > 0 ? `Approved metrics and verified queries are also tools of their own (${semanticRunnables.length}): when a question matches one, call that tool directly instead of composing the query.` : '',
    semanticCatalog
      ? `IMPORTANT: Call \`${p}get_semantics\` FIRST. It returns the approved business definitions for the data in a few KB: warnings about traps in the data, what terms like "current" mean, and metrics and verified queries with the exact tool and arguments to run them. When a question matches one, run it as given. Otherwise call \`${p}get_data_model\` before composing any query of your own.`
      : `IMPORTANT: Call \`${p}get_data_model\` FIRST before making any data queries.`,
    ...(modelOn ? [
      'The data model provides in a single ~10-20KB response:',
      '- Every table with all columns (name, type, primary key, foreign keys)',
      '- Foreign key references showing how tables connect',
    ] : []),
    '- Structural patterns you MUST handle correctly:',
    '  * HIERARCHIES: Self-referencing FKs (e.g. dept.parent_dept_id → dept.dept_id) mean',
    '    records form a TREE. You must use recursive traversal to find ALL descendants,',
    '    not just direct children. Aggregate metrics must roll up through ALL levels.',
    '  * JUNCTION TABLES: Many-to-many relationships via intermediate tables.',
    modelOn ? '- Row counts per table' : '',
    '',
    '## Tool Usage Guide',
    'Argument names are snake_case (table_name, count_only, include_count); camelCase is accepted too. Unknown arguments are rejected, never ignored.',
    merged
      ? (multiDb
          ? `Database tools are shared across every API. Pass ${svcArg} to choose which database a call targets (one of: ${dbApis.join(', ')}).`
          : `Database tools act on the "${dbApis[0] ?? 'database'}" API directly — no service argument is needed.`)
      : 'All database tools are prefixed with the API name (e.g., db_get_tables, mysql_get_table_data).',
    merged
      ? 'Every verb takes the same parameters regardless of which database you target.'
      : 'The same verb on every database shares the same parameters — only the prefix changes.',
    dbApis.length > 1 ? 'Use the list_apis tool to see all available APIs.' : '',
    '',
    ...(semanticCatalog ? [
      `1. \`${merged ? '' : examplePrefix + '_'}get_semantics\` - START HERE. Business definitions: warnings, glossary, metrics and verified queries with runnable arguments (small).`,
      `2. \`${merged ? '' : examplePrefix + '_'}get_data_model\` - Condensed schema with columns, FKs, and patterns, for queries the definitions do not cover.`,
      `3. \`${merged ? '' : examplePrefix + '_'}get_api_spec\` - OpenAPI spec with query syntax hints. Use compact=true (default).`,
      `4. \`${merged ? '' : examplePrefix + '_'}get_table_data\` - Query data with filter, order, limit, offset, fields, related`,
      `5. \`${merged ? '' : examplePrefix + '_'}aggregate_data\` - Compute SUM/COUNT/AVG/MIN/MAX in ONE call (no manual pagination needed)`,
      `6. \`${merged ? '' : examplePrefix + '_'}get_table_schema\` - Full schema for a single table (if you need more detail)`,
      allowWrites
        ? `7. \`${p}create_records\` / \`update_records\` / \`delete_records\` - CRUD operations`
        : '',
      allowWrites
        ? `8. \`${p}get_stored_procedures\` / \`call_stored_procedure\` - Stored procedure access`
        : `7. \`${p}get_stored_procedures\` / \`get_stored_functions\` - List stored procedures/functions (read-only server: they cannot be called)`,
      allowWrites ? `9. \`${p}get_stored_functions\` / \`call_stored_function\` - Stored function access` : '',
    ] : [
      `1. \`${merged ? '' : examplePrefix + '_'}get_data_model\` - START HERE. Condensed schema with columns, FKs, and patterns.`,
      `2. \`${merged ? '' : examplePrefix + '_'}get_api_spec\` - OpenAPI spec with query syntax hints. Use compact=true (default).`,
      `3. \`${merged ? '' : examplePrefix + '_'}get_table_data\` - Query data with filter, order, limit, offset, fields, related`,
      `4. \`${merged ? '' : examplePrefix + '_'}aggregate_data\` - Compute SUM/COUNT/AVG/MIN/MAX in ONE call (no manual pagination needed)`,
      `5. \`${merged ? '' : examplePrefix + '_'}get_table_schema\` - Full schema for a single table (if you need more detail)`,
      allowWrites
        ? `6. \`${p}create_records\` / \`update_records\` / \`delete_records\` - CRUD operations`
        : '',
      allowWrites
        ? `7. \`${p}get_stored_procedures\` / \`call_stored_procedure\` - Stored procedure access`
        : `6. \`${p}get_stored_procedures\` / \`get_stored_functions\` - List stored procedures/functions (read-only server: they cannot be called)`,
      allowWrites ? `8. \`${p}get_stored_functions\` / \`call_stored_function\` - Stored function access` : '',
    ]),
    '',
    fileApis.length > 0
      ? (allowWrites
          ? 'File tools: list_files, get_file_content, create_folder, delete_file (also prefixed per file API).\n'
          : 'File tools: list_files, get_file (also prefixed per file API). Read-only server: no create/delete.\n')
      : '',
    '## Query Syntax Quick Reference',
    '- Filter: `field=value`, `field>10`, `field LIKE %text%`, `field IN (1,2,3)`, `field BETWEEN 1 AND 10`, `field IS NULL`',
    '- IMPORTANT: Use field names exactly as they appear in the schema — do NOT add quotes, brackets, backticks, or URL-encoding around field names. Spaces in field names are valid as-is. Example: `Production Day=2026-03-16` (NOT `[Production Day]`, NOT `"Production Day"`, NOT `Production%20Day`)',
    '- Combine filters: `(field1=value1) AND (field2>value2)`, `(f1=v1) OR (f2=v2)`',
    '- Order: `field ASC`, `field DESC`, `field1 ASC, field2 DESC`',
    '- Fields: select specific columns to reduce response size',
    '- Related: include related records via foreign keys (e.g., `related=parent_table_by_fk_field`)',
    '- Pagination: use `limit` and `offset`, set `include_count=true` for total count',
    '- Counting: use `count_only=true` to get just the count without data',
    `- Aggregation: use \`${merged ? '' : examplePrefix + '_'}aggregate_data\` for SUM/COUNT/AVG/MIN/MAX — it pushes computation to the database server`,
    '- Max page size: 1000 records. Always paginate for tables with more rows.',
    '',
    '## Key Data Modeling Hints',
    '- When a table has a column referencing ITSELF (self-referencing FK), it forms a tree/hierarchy.',
    '  Example: dept.parent_dept_id → dept.dept_id means departments are nested.',
    '  You MUST recursively traverse to aggregate child data into parent totals.',
    '- When you see amount + paid_amount columns, compute outstanding = amount - paid_amount.',
    '  An invoice with status "paid" but paid_amount < amount still has an outstanding balance.',
    '',
    'All tools operate against the DreamFactory REST API using the authenticated user session.',
    ...(customTools && customTools.length > 0
      ? (() => {
          const hasApi = customTools.some(t => t.tool_type !== 'function');
          const hasFunction = customTools.some(t => t.tool_type === 'function');
          const typeDesc = hasApi && hasFunction
            ? 'These tools make HTTP requests to external APIs or execute server-side functions.'
            : hasFunction
              ? 'These tools execute server-side functions.'
              : 'These tools make HTTP requests to external APIs.';
          return [
            '',
            '## Custom Tools',
            `The following custom tools are available: ${customTools.map(t => t.name).join(', ')}.`,
            `${typeDesc} Use them as described in their tool descriptions.`
          ];
        })()
      : []),
    ...(lazyMode !== 'off' ? [lazyInstructions(merged ? undefined : examplePrefix)] : [])
  ].filter(Boolean).join('\n'));

  const parts = { facts, notice: DATA_NOTICE, own: options.ownInstructions ?? '', guide };
  const instructions = joinInstructions(parts, options);

  const server = new McpServer(
    {
      name: `DreamFactory MCP (${serviceName})`,
      version: (packageJson as { version?: string })?.version ?? 'dev'
    },
    {
      instructions
    }
  );

  setInstructionParts(server, parts);
  setMentions(server, mentions);
  if (noAgent) setNoAgent(server);

  // Must exist before any registerTool call so the registrar can catalog tools.
  const lazy = lazyMode !== 'off' ? createLazyState(server, serviceName, lazyMode) : undefined;

  // Agent identity/access tools — always available, not service-prefixed.
  registerGlobalTools(server, sessionManager, disabledTools);

  // Filled by registerSemanticTools below; get_semantics / get_data_model read it when called.
  const namedTools: NamedTools = new Map();
  registerDreamFactoryTools(server, sessionManager, apiConfigs, disabledTools, toolStyle, allowWrites, { semanticCatalog, compactResults }, namedRunWith(namedTools));

  if (customTools && customTools.length > 0) {
    registerCustomTools(server, customTools, sessionManager, disabledTools);
  }

  // Endpoint opt-in (semantic_tools): approved metrics and verified queries as
  // named tools. Registered after every other tool so a name already taken
  // (built-in, custom or function tool) keeps it and the semantic tool is skipped.
  registerSemanticTools(server, sessionManager, apiConfigs, semanticRunnables, toolStyle, disabledTools, { compactResults, namedTools });

  if (lazy) {
    installLazyFacade(server, lazy);
  }

  // After every tool is registered: snake_case/camelCase aliases and unknown-key errors (issue #66).
  installArgNormalizer(server);

  // Endpoint opt-in (compact_results): compact JSON for every tool result. Off: 1.4.1's pretty JSON.
  if (compactResults) installCompactResults(server);

  return server;
}
