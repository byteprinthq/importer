import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { apart, fill, short, type Texts } from './texts';

const NAME = 'ext-importer::ui';

const load = async (language: string): Promise<Texts> => {
    const { data } = await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } });
    return data[language]?.[NAME] ?? {};
};

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * With any language but English the panel asks for two languages in one request ("de+en"), and its own route refuses that.
 * Nothing is loaded then and people would read the names of the words. In that case they are asked for one language at a time.
 */
export function useWords() {
    const { t: panel, locale, ready } = useExtensionTranslation('ui');
    const missing = panel('title') === 'title';
    const language = short(locale);
    const { data } = useQuery({
        queryKey: ['ext', 'importer', 'words', language],
        queryFn: async () => ({ ...(await load('en')), ...(language === 'en' ? {} : await load(language).catch(() => ({}))) }),
        // Not before the panel has tried. Until then nothing is said, rather than the names of the words.
        enabled: missing && ready,
        // Without any words there is nothing to show: it asks again until they are there.
        retry: true,
        retryDelay: 5000,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const rtl = language === 'ar';
    const say: Say = missing ? (key, values) => fill(data, key, values, locale) : panel;
    // Names, folders and sizes keep their own direction inside an Arabic sentence.
    const t: Say = rtl ? (key, values = {}) => say(key, Object.fromEntries(Object.entries(values).map(([name, value]) => [name, typeof value === 'string' && value ? apart(value) : value]))) : say;
    return { locale, t, silent: missing && !data, dir: rtl ? ('rtl' as const) : undefined };
}
export type Say = (key: string, values?: Record<string, string | number>) => string;

/** "24 hours", which stays on one line. */
export const hours = (count: number, locale: string) => new Intl.NumberFormat(locale, { style: 'unit', unit: 'hour', unitDisplay: 'long' }).format(count).replace(/ /g, '\u00a0');

export const number = (value: number, locale: string) => value.toLocaleString(locale);

/** "3 min": rough on purpose, the speed changes all the time. */
export function lasts(seconds: number, locale: string): string {
    const [value, unit] = seconds < 60 ? [Math.max(5, Math.ceil(seconds / 5) * 5), 'second'] : seconds < 5400 ? [Math.round(seconds / 60), 'minute'] : [Math.round(seconds / 3600), 'hour'];
    return new Intl.NumberFormat(locale, { style: 'unit', unit, unitDisplay: 'long' }).format(value);
}
