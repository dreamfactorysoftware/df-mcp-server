import { AsyncLocalStorage } from 'node:async_hooks';
import type { Response } from 'express';

/**
 * Per-request ledger: the express Response for the request being served plus
 * the fields tool handlers want PHP to persist into mcp_request_log. Every
 * update rewrites the X-Mcp-Ledger header; PHP strips it before the client
 * sees the response (McpStreamController) and stores the known keys.
 */
type Store = { res: Response; fields: Record<string, number | string> };

const store = new AsyncLocalStorage<Store>();

export const runWithResponse = <T>(res: Response, fn: () => T): T => store.run({ res, fields: {} }, fn);

function flush(s: Store): void {
  if (s.res.headersSent) return;
  s.res.setHeader('X-Mcp-Ledger', JSON.stringify(s.fields));
}

/** Overwrite ledger fields for this request. No-op outside a request. */
export function ledgerSet(fields: Record<string, number | string>): void {
  const s = store.getStore();
  if (!s) return;
  Object.assign(s.fields, fields);
  flush(s);
}

/** Add to numeric ledger counters (a facade call normalises twice: the envelope, then the inner arguments). */
export function ledgerBump(fields: Record<string, number>): void {
  const s = store.getStore();
  if (!s) return;
  for (const [k, n] of Object.entries(fields)) {
    s.fields[k] = Number(s.fields[k] ?? 0) + n;
  }
  flush(s);
}

/**
 * Count failed outcomes in an outgoing JSON-RPC message: `rpc_errors` for a
 * JSON-RPC error response, `tool_errors` for a tool result with isError: true.
 * PHP reads both from X-Mcp-Ledger to record the outcome of the MCP request.
 */
export function noteOutgoingMessage(message: unknown): void {
  if (!message || typeof message !== 'object') return;
  const m = message as { id?: unknown; error?: unknown; result?: { isError?: unknown } };
  if (m.id !== undefined && m.error !== undefined && m.error !== null) {
    ledgerBump({ rpc_errors: 1 });
  } else if (m.result && typeof m.result === 'object' && m.result.isError === true) {
    ledgerBump({ tool_errors: 1 });
  }
}

/** Wrap a transport's send() so every response it writes passes through noteOutgoingMessage first. */
export function countOutgoingErrors<T extends { send: (message: any, options?: any) => Promise<void> }>(transport: T): T {
  const send = transport.send.bind(transport);
  transport.send = ((message: any, options?: any) => {
    try {
      noteOutgoingMessage(message);
    } catch {
      // counting never affects the response
    }
    return send(message, options);
  }) as T['send'];
  return transport;
}
