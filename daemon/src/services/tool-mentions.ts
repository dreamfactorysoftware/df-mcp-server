import type { ApiConfig } from '../types.js';

/**
 * Descriptions that name other tools ("Exact table name from get_tables or
 * get_data_model") name only those this endpoint has. An administrator can
 * switch tools off one by one (disabled_tools); a model that is pointed at a
 * tool it does not have loses a turn on it. With every tool on, all texts are
 * exactly as they are written.
 */
export type Mentions = {
  /** Whether a verb is on: of one service (`prefix`), or without one of any service. */
  isOn: (verb: string, prefix?: string) => boolean;
  /** The text for the tool `name`, without what it says about tools that are off. */
  text: (name: string, text: string) => string;
  /** The same for the instructions of the server. */
  instructions: (text: string) => string;
};

const ANYWHERE = [
  'list_apis', 'discover_services', 'request_access', 'all_get_tables', 'all_find_table', 'all_get_stored_procedures',
  'all_get_stored_functions', 'all_get_resources', 'all_list_files', 'search', 'fetch',
];

const unchanged: Mentions = { isOn: () => true, text: (_name, text) => text, instructions: text => text };

export function mentionsOf(
  disabled: Set<string> | undefined,
  configs: ApiConfig[],
  prefixOf: (name: string) => string,
  verbs: { database: Iterable<string>; file: Iterable<string> }
): Mentions {
  if (!disabled?.size) return unchanged;
  const prefixes = (category: string) => configs.filter(c => c.category === category).map(c => prefixOf(c.name));
  const services = { database: prefixes('database'), file: prefixes('file') };
  const known = new Map<string, string[]>([
    ...ANYWHERE.map((verb): [string, string[]] => [verb, []]),
    ...[...verbs.file].map((verb): [string, string[]] => [verb, services.file]),
    ...[...verbs.database].map((verb): [string, string[]] => [verb, services.database]),
  ]);
  const longestFirst = [...services.database, ...services.file].sort((a, b) => b.length - a.length);
  /** "orders_get_tables" as [orders, get_tables]; [undefined, name] when it names no service. */
  const split = (name: string): [string | undefined, string] => {
    if (known.has(name)) return [undefined, name];
    const prefix = longestFirst.find(p => name.startsWith(`${p}_`) && known.has(name.slice(p.length + 1)));
    return prefix === undefined ? [undefined, name] : [prefix, name.slice(prefix.length + 1)];
  };
  const isOn = (verb: string, prefix?: string): boolean => {
    if (disabled.has(verb)) return false;
    if (prefix !== undefined) return !disabled.has(`${prefix}_${verb}`);
    const all = known.get(verb) ?? [];
    return all.length === 0 || all.some(p => !disabled.has(`${p}_${verb}`));
  };
  /** Whether a word of a text is a tool that is off, seen from a tool of `own`. */
  const offFrom = (own?: string) => (word: string): boolean => {
    const [prefix, verb] = split(word.toLowerCase());
    return known.has(verb) && !isOn(verb, prefix ?? own);
  };

  return {
    isOn,
    text: (name, text) => {
      const [prefix, verb] = split(name);
      return known.has(verb) ? withoutTools(text, offFrom(prefix)) : text;
    },
    instructions: text => instructionsWithout(text, offFrom()),
  };
}

const WORD = /[a-z][a-z0-9]*(?:_[a-z0-9]+)+/gi;
const NAME = WORD.source;
const EITHER = new RegExp(`\\b(${NAME}) or (${NAME})\\b`, 'gi');
const TAKEN_FROM = new RegExp(`(?:,? exactly)? (?:as (?:returned|listed) by|from) (${NAME})(?= |\\.|$)`, 'gi');
const USED_IN = new RegExp(` usable in (${NAME})(?: [a-z]+=)?`, 'gi');

/** Leaves out what a text says about tools that are off: the smallest part of it that still reads as a sentence. */
export function withoutTools(text: string, off: (word: string) => boolean): string {
  const names = (part: string) => (part.match(WORD) ?? []).some(off);
  if (!names(text)) return text;
  const short = text
    .replace(EITHER, (both, a: string, b: string) => (off(a) ? b : off(b) ? a : both))
    .replace(TAKEN_FROM, (all, name: string) => (off(name) ? '' : all))
    .replace(USED_IN, (all, name: string) => (off(name) ? '' : all))
    .replace(/ \(([^()]*)\)/g, (all, inside: string) => {
      if (!names(inside)) return all;
      const kept = inside.split('; ').filter(part => !names(part));
      return kept.length ? ` (${kept.join('; ')})` : '';
    });
  if (!names(short)) return short;
  // A later part of a sentence can go; without its first part the rest means something else.
  return short.split(/(?<=\.) (?=[A-Z])/).flatMap(sentence => {
    const [first, ...rest] = sentence.split('; ');
    if (names(first)) return [];
    const kept = [first, ...rest.filter(part => !names(part))].join('; ');
    return [/[.:!?]$/.test(kept) || !/\.$/.test(sentence) ? kept : `${kept}.`];
  }).join(' ');
}

const STEP = /^\d+\. /;

/** The instructions of the server: numbered steps without a tool go, the others count on. */
function instructionsWithout(text: string, off: (word: string) => boolean): string {
  let step = 0;
  return text.split('\n').flatMap(line => {
    if (!/^\d+\. `/.test(line)) {
      const kept = withoutTools(line, off);
      return kept === '' && line !== '' ? [] : [kept];
    }
    const [tools, ...rest] = line.replace(STEP, '').split(' - ');
    const on = tools.split(' / ').filter(tool => !off(tool.replaceAll('`', '')));
    return on.length ? [`${++step}. ${on.join(' / ')} - ${rest.join(' - ')}`] : [];
  }).join('\n');
}
