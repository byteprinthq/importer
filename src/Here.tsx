import { Alert, Button, Checkbox, Input, Spinner, Switch, useServerResources } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useApi, why, type About, type Replace } from './api';
import { Choices, Field } from './ui';
import { number, useWords } from './words';

export interface Wish {
    to: string;
    replace: Replace;
    empty: boolean;
    copy: boolean;
    stop: boolean;
    unwrap: boolean;
    /** What the person was shown as going when the server is emptied. Nothing else goes. */
    goes?: string[];
}

/** Is there anything that stands in the way of going on? */
export const isReady = (wish: Wish, about: About, runs: boolean, bare: boolean) => (!runs || wish.stop) && (!wish.empty || (wish.goes !== undefined && (wish.copy || bare))) && (!wish.copy || about.may.copy);

/** Step four: where to, and what happens with what is there. Also asked when pulling again. */
export function Here({ uuid, about, archive, fixed, wish, bare, onChange, onBare }: { uuid: string; about: About; archive: boolean; fixed?: boolean; wish: Wish; bare: boolean; onChange: (wish: Wish) => void; onBare: (bare: boolean) => void }) {
    const { t } = useWords();
    const set = (part: Partial<Wish>) => onChange({ ...wish, ...part });
    return (
        <>
            {!fixed && (
                <Field label={t('to')} help={t('to_help')}>
                    {(id, help) => <Input id={id} aria-describedby={help} dir='ltr' autoCapitalize='off' spellCheck={false} placeholder='/' value={wish.to} maxLength={1024} onChange={(event) => set({ to: event.target.value })} />}
                </Field>
            )}
            {archive && about.ready && <Switch aria-label={t('unwrap')} label={t('unwrap')} description={t('unwrap_help')} checked={wish.unwrap} onChange={(unwrap) => set({ unwrap })} />}
            {!fixed && <Switch aria-label={t('empty')} label={t('empty')} description={t(about.may.empty ? 'empty_help' : 'empty_no_right')} disabled={!about.may.empty} checked={wish.empty} onChange={(empty) => set({ empty, copy: empty ? about.may.copy : wish.copy, goes: undefined })} />}
            {!fixed && wish.empty && <Goes onSeen={(goes) => set({ goes })} />}
            {!wish.empty &&
                (about.ready ? (
                    <Choices
                        label={t('exists')}
                        value={wish.replace}
                        onChange={(replace) => set({ replace })}
                        options={(['always', 'newer', 'never'] as const).map((value) => ({ value, name: t(`exists_${value}`), help: t(`exists_${value}_help`) }))}
                    />
                ) : (
                    <Alert type='info'>{t('exists_wings')}</Alert>
                ))}
            <Switch aria-label={t('copy')} label={t('copy')} description={about.may.copy ? t('copy_help', { kept: about.backups.kept, most: about.backups.most }) : t(about.backups.most > about.backups.kept ? 'copy_no_right' : 'copy_full')} disabled={!about.may.copy} checked={wish.copy} onChange={(copy) => set({ copy })} />
            {wish.empty && !wish.copy && (
                <Alert type='warning' className='impo-bare impo-rise'>
                    <label className='impo-check'>
                        <Checkbox checked={bare} onChange={onBare} />
                        {t('empty_bare')}
                    </label>
                </Alert>
            )}
            <Runs uuid={uuid} may={about.may.stop} stop={wish.stop} onChange={(stop) => set({ stop })} />
        </>
    );
}

/** The names that go, before anybody says yes. */
export function Goes({ onSeen }: { onSeen: (names: string[]) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [all, setAll] = useState(false);
    // Asked anew each time, and not behind the person's back while it is being read.
    const { data, error, refetch } = useQuery({ queryKey: [...api.key, 'here'], queryFn: () => api.get<{ names: string[] }>('/here'), staleTime: Infinity, gcTime: 0, retry: false, refetchOnWindowFocus: false, refetchOnReconnect: false });
    const names = data?.names;
    useEffect(() => {
        if (names) onSeen(names);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [names]);
    if (error)
        return (
            <Alert type='danger'>
                {why(error)}{' '}
                <button type='button' className='impo-link' onClick={() => void refetch()}>
                    {t('again')}
                </button>
            </Alert>
        );
    if (!names) return <Spinner size='small' />;
    return (
        <div className='impo-goes impo-rise'>
            <p className='impo-label'>{t('goes')}</p>
            {names.length === 0 ? (
                <p className='impo-help'>{t('goes_none')}</p>
            ) : (
                <ul>
                    {(all ? names : names.slice(0, 12)).map((name) => (
                        <li key={name}>
                            <bdi dir='ltr'>{name}</bdi>
                        </li>
                    ))}
                </ul>
            )}
            {!all && names.length > 12 && (
                <button type='button' className='impo-link' onClick={() => setAll(true)}>
                    {t('goes_more', { count: number(names.length, locale) })}
                </button>
            )}
            {names.length > 0 && <p className='impo-help'>{t('goes_help')}</p>}
        </div>
    );
}

export function useRuns(uuid: string): boolean {
    const { data: state } = useServerResources(uuid, (data) => data.attributes.current_state);
    return state !== undefined && state !== 'offline';
}

/** A running server writes over what is brought, so it has to be off. */
export function Runs({ uuid, may, stop, onChange }: { uuid: string; may: boolean; stop: boolean; onChange: (stop: boolean) => void }) {
    const { t } = useWords();
    if (!useRuns(uuid)) return null;
    return (
        <Alert type={stop ? 'info' : 'warning'} className='impo-runs'>
            {may ? (
                <label className='impo-check'>
                    <Checkbox checked={stop} onChange={onChange} />
                    {t('runs_stop')}
                </label>
            ) : (
                t('runs_wait')
            )}
        </Alert>
    );
}

export function Foot({ onBack, back, children }: { onBack: () => void; back: string; children: React.ReactNode }) {
    return (
        <div className='impo-foot'>
            <Button color='grey' isSecondary onClick={onBack}>
                {back}
            </Button>
            {children}
        </div>
    );
}
