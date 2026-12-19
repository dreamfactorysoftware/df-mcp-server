import { AsyncLocalStorage } from 'node:async_hooks';
const store = new AsyncLocalStorage();
export const runWithResponse = (res, fn) => store.run({ res, fields: {} }, fn);
function flush(s) {
    if (s.res.headersSent)
        return;
    s.res.setHeader('X-Mcp-Ledger', JSON.stringify(s.fields));
}
/** Overwrite ledger fields for this request. No-op outside a request. */
export function ledgerSet(fields) {
    const s = store.getStore();
    if (!s)
        return;
    Object.assign(s.fields, fields);
    flush(s);
}
/** Add to numeric ledger counters (a facade call normalises twice: the envelope, then the inner arguments). */
export function ledgerBump(fields) {
    const s = store.getStore();
    if (!s)
        return;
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
export function noteOutgoingMessage(message) {
    if (!message || typeof message !== 'object')
        return;
    const m = message;
    if (m.id !== undefined && m.error !== undefined && m.error !== null) {
        ledgerBump({ rpc_errors: 1 });
    }
    else if (m.result && typeof m.result === 'object' && m.result.isError === true) {
        ledgerBump({ tool_errors: 1 });
    }
}
/** Wrap a transport's send() so every response it writes passes through noteOutgoingMessage first. */
export function countOutgoingErrors(transport) {
    const send = transport.send.bind(transport);
    transport.send = ((message, options) => {
        try {
            noteOutgoingMessage(message);
        }
        catch {
            // counting never affects the response
        }
        return send(message, options);
    });
    return transport;
}
