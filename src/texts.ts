export type Texts = Record<string, string>;

/** The panel's route for words knows two letters: "zh-Hans" is asked for as "zh". */
export const short = (locale: string): string => locale.toLowerCase().slice(0, 2);

/** The form of a word for a number: "about_few" when the language has one for it, else the word itself. */
const form = (texts: Texts, key: string, count: string | number | undefined, locale: string): string => {
    const other = typeof count === 'number' ? `${key}_${new Intl.PluralRules(locale).select(count)}` : key;
    return other in texts ? other : key;
};

/** One text with its values put in; empty as long as nothing is loaded. */
export const fill = (texts: Texts | undefined, key: string, values: Record<string, string | number> = {}, locale = 'en'): string =>
    texts ? (texts[form(texts, key, values.count, locale)] ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => (name in values ? String(values[name]) : all)) : '';

/** A size keeps its order inside a text that runs the other way. */
export const apart = (text: string): string => `\u2068${text}\u2069`;

/** "10 Dec 2026, 14:03" */
export const day = (at: string | Date, locale: string): string => new Date(at).toLocaleString(locale, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });

/** "2 minutes ago" in the language of the page. */
export const ago = (at: string | Date, locale: string, now = Date.now()): string => {
    const seconds = Math.min(0, Math.round((new Date(at).getTime() - now) / 1000));
    const words = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    for (const [unit, size] of [['day', 86400], ['hour', 3600], ['minute', 60]] as const) {
        if (-seconds >= size) return words.format(Math.trunc(seconds / size), unit);
    }
    return words.format(0, 'second');
};
