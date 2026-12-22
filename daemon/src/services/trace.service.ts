import { AsyncLocalStorage } from 'node:async_hooks';

/**
 * Per-request trace context. The daemon is one long-lived process serving many
 * MCP sessions, so the platform trace id (X-DreamFactory-Trace-Id, minted by
 * DF PHP per inbound request) is carried through async continuations with ALS
 * and re-attached to every DreamFactory REST call the tool handlers make.
 * That joins mcp_request_log rows with the data-plane rows of the same action.
 *
 * The same context holds the internal-call header (X-DreamFactory-Hop) and the
 * DreamFactory base URL PHP sent with the request (X-Mcp-Base-Url). PHP mints
 * the hop value; the daemon forwards it unchanged, and only to that base URL's
 * origin (see df-headers.ts), so request statistics record the callbacks as
 * internal calls of the MCP request.
 */
export type TraceContext = {
  traceId?: string;
  hop?: string;
  baseUrl?: string;
};

const store = new AsyncLocalStorage<TraceContext>();

const VALID = /^[A-Za-z0-9._-]{8,64}$/;
const VALID_HOP = /^[A-Za-z0-9._-]{1,128}$/;

export function runWithTrace<T>(traceId: string | undefined, fn: () => T): T {
  return runWithContext({ traceId }, fn);
}

/** Run fn with the trace id, hop and base URL of the inbound request (invalid values are dropped). */
export function runWithContext<T>(ctx: TraceContext, fn: () => T): T {
  const traceId = ctx.traceId && VALID.test(ctx.traceId) ? ctx.traceId : undefined;
  if (!traceId) {
    // A hop is only meaningful together with the trace id it was minted for.
    return fn();
  }
  const hop = ctx.hop && VALID_HOP.test(ctx.hop) ? ctx.hop : undefined;
  const baseUrl = ctx.baseUrl && ctx.baseUrl.length <= 2048 ? ctx.baseUrl : undefined;
  return store.run({ traceId, hop, baseUrl }, fn);
}

export function currentTraceId(): string | undefined {
  return store.getStore()?.traceId;
}

export function currentTraceContext(): TraceContext {
  return store.getStore() ?? {};
}
