import { createHash } from 'node:crypto';
import { currentTraceContext, type TraceContext } from './trace.service.js';

export const TRACE_HEADER = 'X-DreamFactory-Trace-Id';
export const HOP_HEADER = 'X-DreamFactory-Hop';

/** Credentials the daemon forwards on DreamFactory REST calls. */
export type DfCredentials = {
  sessionToken?: string;
  apiKey?: string;
};

function origin(url: string | URL | undefined): string | undefined {
  if (!url) return undefined;
  try {
    const u = new URL(String(url));
    return u.protocol === 'http:' || u.protocol === 'https:' ? u.origin : undefined;
  } catch {
    return undefined;
  }
}

/**
 * Headers for a DreamFactory REST call made while serving an MCP request:
 * the caller's session token and API key, the platform trace id always, and
 * the internal-call header only when `url` has the same origin as the
 * DreamFactory base URL PHP sent (X-Mcp-Base-Url). Custom `api` tools call
 * their own URLs and never use this helper.
 */
export function dfHeaders(
  auth: DfCredentials,
  url: string | URL,
  ctx: TraceContext = currentTraceContext()
): Record<string, string> {
  const headers: Record<string, string> = {};
  if (auth.sessionToken) {
    headers['X-DreamFactory-Session-Token'] = auth.sessionToken;
  }
  if (auth.apiKey) {
    headers['X-DreamFactory-API-Key'] = auth.apiKey;
  }
  if (ctx.traceId) {
    headers[TRACE_HEADER] = ctx.traceId;
    if (ctx.hop) {
      const base = origin(ctx.baseUrl);
      if (base !== undefined && base === origin(url)) {
        headers[HOP_HEADER] = ctx.hop;
      }
    }
  }
  return headers;
}

/** One caller of one database, as a key for caches of what that caller may see. */
export function authKey(baseUrl: string, auth: DfCredentials): string {
  return createHash('sha256').update(`${baseUrl}\n${auth.sessionToken ?? ''}\n${auth.apiKey ?? ''}`).digest('hex');
}
