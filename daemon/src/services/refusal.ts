/** An answer of DreamFactory with an error status. The message is the body, as it came. */
export class RequestFailed extends Error {
  constructor(message: string, readonly status: number) {
    super(message);
  }
}

/** Sent with the reads a tool makes by itself, so that the log can tell them from what was asked for. */
export const BY_TOOL_HEADER = 'X-DreamFactory-By-Tool';

const REFUSED = new Set([401, 403, 429]);

/** Whether asking for the same in another way is of no use: refused, over the limit, or not there. */
export function isFinal(error: unknown): boolean {
  return error instanceof RequestFailed
    && (REFUSED.has(error.status) || error.status === 404 || /\btable\b[^.]* (?:does not exist|not found)/i.test(wordsOf(error.message)));
}

const ENTITIES: Record<string, string> = { '&#039;': "'", '&#39;': "'", '&apos;': "'", '&quot;': '"', '&lt;': '<', '&gt;': '>', '&amp;': '&' };

/** The sentence in an answer of DreamFactory, else the text itself. */
export function wordsOf(message: string): string {
  let words = message;
  try {
    const body = JSON.parse(message);
    const said = body?.error?.message ?? body?.message ?? body?.error;
    if (typeof said === 'string') words = said;
  } catch {
    // Not JSON: a text of its own.
  }
  return words.replace(/&(?:#0?39|apos|quot|lt|gt|amp);/g, entity => ENTITIES[entity] ?? entity).trim();
}

const NEEDS_SESSION = /session[ _]token|\(JWT\)/i;

/** An error as an agent reads it: without what only a person can do, which is to sign in and send the session along. */
export function forAgents(message: string): string {
  if (!NEEDS_SESSION.test(message)) return message;
  return wordsOf(message)
    // The only sentence that holds both, and its first half stays true.
    .replace(/, or the call can add the session token of a user who has access[^.]*\./, '.')
    .split(/(?<=\.)\s+(?=[A-Z])/).filter(sentence => !NEEDS_SESSION.test(sentence)).join(' ');
}

/** What a role does not cover, from the two sentences DreamFactory has for it; undefined for any other message. */
function notCovered(words: string): { verb: string; name: string } | undefined {
  const byKey = /role does not allow ([A-Z]+) on ([^/\s]+?)(?:\/(.*?))?\.(?= An administrator can |\s*$)/is.exec(words);
  const byUser = /\b([A-Z]+) access to (?:component '(.*?)' of )?service '([^']+)' is not allowed by this user's role/is.exec(words);
  if (!byKey && !byUser) return undefined;
  const [verb, service, component] = byKey ? [byKey[1], byKey[2], byKey[3]] : [byUser![1], byUser![3], byUser![2]];
  const named = /^_(?:table|schema|proc|func)\/([^/]+)/.exec(component ?? '');
  return { verb: verb.toUpperCase(), name: named ? named[1] : service };
}

/** How a caller gets what it was refused: with the tool, or through a person where only agents have the tool. */
export type CanAsk = boolean | 'person';

const ASK = ' To ask an administrator, call request_access.';
const TELL = ' To get access, tell the person you work for: an administrator can allow it.';

/**
 * A refusal in the words an agent can act on, undefined when the error is none.
 *
 * @param canAsk whether this caller has the tool request_access; 'person' when only agents have it here
 */
export function refusalOf(error: Error, canAsk: CanAsk): string | undefined {
  const words = wordsOf(error.message ?? '');
  const ask = canAsk === 'person' ? TELL : canAsk ? ASK : '';
  const what = notCovered(words);
  if (what) {
    return `Not allowed: ${what.verb === 'GET' ? '' : `${what.verb} on `}${what.name}. Do not retry.${ask}`;
  }
  // A key whose role does not cover the call: older versions say no more than this, with 401.
  if (/^(?:User is not authenticated|Access forbidden)\.?$|do not have enough privileges/i.test(words)) {
    return `Not allowed. Do not retry.${ask}`;
  }
  const status = error instanceof RequestFailed ? error.status : undefined;
  if (status === 403 || (status === undefined && /\b403\b|Access forbidden/i.test(error.message ?? ''))) {
    // Refused for something else than a table, which the answer explains.
    const why = forAgents(words).replace(/^Access forbidden\.\s*/i, '').trim();
    return `Not allowed. Do not retry.${why ? ` DreamFactory said: ${why}` : ''}`;
  }
  return undefined;
}
