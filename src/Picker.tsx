import { Alert, Button, Checkbox, Input, Spinner } from '@pterodactyl/sdk';
import { File, Folder } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { useApi, why, type Seen } from './api';
import { clean, count, crumbs, isInside, join, toggle, type Ticks } from './paths';
import { size } from './ui';
import { useWords } from './words';

const STEP = 200;
export interface Picked {
    folder: string;
    ticks: Ticks;
}

/** Looks around on the other side. Without a tick, everything in the open folder is brought. */
export function Picker({ from, first, before, onBack, onDone }: { from: object; first: Seen; before: Picked | null; onBack: () => void; onDone: (picked: Picked) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [known, setKnown] = useState<Record<string, Seen>>({ '': first });
    const [folder, setFolder] = useState('');
    const [ticks, setTicks] = useState<Ticks>(before?.ticks ?? {});
    const [busy, setBusy] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [filter, setFilter] = useState('');
    const [shown, setShown] = useState(STEP);
    const [byHand, setByHand] = useState<string | null>(null);

    const open = async (to: string) => {
        setProblem(null);
        setBusy(to);
        try {
            if (!known[to]) {
                const seen = await api.post<Seen>('/look', { ...from, folder: to });
                setKnown((all) => ({ ...all, [to]: seen }));
            }
            // Two ways of naming a folder do not mix: from the start folder, and from the root of the machine.
            if (to.startsWith('/') !== folder.startsWith('/')) setTicks({});
            setFolder(to);
            setFilter('');
            setShown(STEP);
            setByHand(null);
        } catch (error) {
            setProblem(why(error));
        } finally {
            setBusy(null);
        }
    };
    const go = (event: FormEvent) => {
        event.preventDefault();
        event.stopPropagation();
        void open(clean(byHand ?? ''));
    };
    const whole = isInside(ticks, folder);
    const items = (known[folder]?.items ?? []).filter((one) => one.name.toLowerCase().includes(filter.toLowerCase()));
    const names = ticks[folder] ?? [];
    const usable = items.filter((one) => one.kind !== 'other');
    const all = usable.length > 0 && usable.every((one) => names.includes(one.name));
    const ticked = count(ticks);
    const tickAll = () => {
        const rest = Object.fromEntries(Object.entries(ticks).filter(([one]) => one !== folder && !usable.some((item) => one === join(folder, item.name) || one.startsWith(`${join(folder, item.name)}/`))));
        const others = names.filter((name) => !usable.some((one) => one.name === name));
        const next = all ? others : [...others, ...usable.map((one) => one.name)];
        setTicks(next.length ? { ...rest, [folder]: next } : rest);
    };

    return (
        <div className='impo-picker impo-stack'>
            <p className='impo-lead'>{t('pick_about')}</p>
            <div className='impo-browser'>
                <div className='impo-crumbs'>
                    <nav aria-label={t('pick_folder')}>
                        <button type='button' className='impo-crumb' aria-current={folder === '' || folder === '/' ? 'location' : undefined} onClick={() => void open(folder.startsWith('/') ? '/' : '')}>
                            {folder.startsWith('/') ? '/' : t('pick_start')}
                        </button>
                        {crumbs(folder).map((one) => (
                            <button key={one.folder} type='button' className='impo-crumb' aria-current={one.folder === folder ? 'location' : undefined} onClick={() => void open(one.folder)}>
                                <bdi>{one.name}</bdi>
                            </button>
                        ))}
                    </nav>
                    <button type='button' className='impo-link' onClick={() => setByHand(byHand === null ? folder || '/' : null)}>
                        {t('pick_by_hand')}
                    </button>
                </div>
                {byHand !== null && (
                    <form className='impo-by-hand impo-rise' onSubmit={go}>
                        <Input aria-label={t('pick_path')} dir='ltr' autoFocus autoCapitalize='off' spellCheck={false} value={byHand} maxLength={2048} onChange={(event) => setByHand(event.target.value)} />
                        <Button type='submit' isSecondary color='grey' isLoading={busy !== null}>
                            {t('open')}
                        </Button>
                    </form>
                )}
                {(known[folder]?.items?.length ?? 0) > 25 && <Input className='impo-filter' type='search' aria-label={t('pick_filter')} placeholder={t('pick_filter')} value={filter} onChange={(event) => setFilter(event.target.value)} />}
                {usable.length > 0 && !whole && (
                    <label className='impo-item impo-item-all'>
                        <Checkbox checked={all} indeterminate={!all && names.length > 0} onChange={tickAll} aria-label={t('pick_all')} />
                        <span>{t('pick_all')}</span>
                    </label>
                )}
                <ul className='impo-items' aria-busy={busy !== null}>
                    {items.slice(0, shown).map((one) => {
                        const Kind = one.kind === 'folder' ? Folder : File;
                        const path = join(folder, one.name);
                        const below = Object.keys(ticks).some((other) => other === path || other.startsWith(`${path}/`));
                        return (
                            <li key={one.name} className='impo-item' data-kind={one.kind}>
                                <Checkbox checked={whole || names.includes(one.name)} indeterminate={!whole && !names.includes(one.name) && below} disabled={whole || one.kind === 'other'} aria-label={one.name} onChange={() => setTicks(toggle(ticks, folder, one.name))} />
                                <Kind aria-hidden className='impo-item-kind' />
                                {one.kind === 'folder' ? (
                                    <button type='button' className='impo-item-name' disabled={busy !== null} onClick={() => void open(path)}>
                                        <bdi>{one.name}</bdi>
                                    </button>
                                ) : (
                                    <span className='impo-item-name'>
                                        <bdi>{one.name}</bdi>
                                    </span>
                                )}
                                {busy === path ? <Spinner size='small' /> : <span className='impo-item-more'>{one.kind === 'file' ? size(one.size) : one.kind === 'other' ? t('pick_other') : ''}</span>}
                                <span className='impo-item-time'>{one.modified ? new Date(one.modified * 1000).toLocaleDateString(locale, { dateStyle: 'medium' }) : ''}</span>
                            </li>
                        );
                    })}
                    {items.length === 0 && !problem && <li className='impo-empty'>{t(filter ? 'pick_no_match' : 'pick_empty')}</li>}
                </ul>
                {items.length > shown && (
                    <button type='button' className='impo-link impo-more' onClick={() => setShown(shown + STEP * 2)}>
                        {t('show_more')}
                    </button>
                )}
            </div>
            {known[folder]?.more && <Alert type='info'>{t('pick_first')}</Alert>}
            {problem && (
                <Alert type='danger' className='impo-problem impo-rise'>
                    {problem}
                </Alert>
            )}
            <div className='impo-foot'>
                <Button color='grey' isSecondary onClick={onBack}>
                    {t('back')}
                </Button>
                <p className='impo-ticked' role='status'>
                    {ticked > 0 ? (
                        <>
                            {t('ticked', { count: ticked })}{' '}
                            <button type='button' className='impo-link' onClick={() => setTicks({})}>
                                {t('untick')}
                            </button>
                        </>
                    ) : (
                        t('ticked_none')
                    )}
                </p>
                <Button disabled={busy !== null || (ticked === 0 && !known[folder]?.items?.length)} onClick={() => onDone({ folder, ticks })}>
                    {t('next')}
                </Button>
            </div>
        </div>
    );
}
