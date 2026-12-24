import { Alert, Button, Checkbox, Input, Label, PanelLink, Select, Spinner, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { codeOf, useApi, why, type About, type After, type Change, type Import } from './api';
import { useWords } from './words';

/** What is left to do: lines that still name the old host, the start file, variables, databases. Everything is a proposal. */
export function Afterwards({ one, about, onChanged }: { one: Import; about: About; onChanged: (made?: Import) => void }) {
    const { t } = useWords();
    const { identifier } = useCurrentServerRequired().attributes;
    const api = useApi();
    const queries = useQueryClient();
    const key = [...api.key, 'after', one.id];
    const { data, error, isPending, refetch } = useQuery({ queryKey: key, queryFn: () => api.get<After>(`/imports/${one.id}/after`), staleTime: 60_000, retry: false, enabled: !one.state.settled });
    const again = () => void queries.invalidateQueries({ queryKey: key });
    const { busy, send } = useSend(() => onChanged());
    if (one.state.settled) return <p className='impo-after impo-help'>{t('settled')}</p>;
    if (isPending)
        return (
            <p className='impo-after impo-looking'>
                <Spinner size='small' /> {t('after_looks')}
            </p>
        );
    if (!data)
        return (
            <Alert type='warning' className='impo-after'>
                {why(error)}{' '}
                <button type='button' className='impo-link' onClick={() => void refetch()}>
                    {t('again')}
                </button>
            </Alert>
        );
    const nothing = !data.settings?.length && !data.start && !data.variables.length && !data.databases.length;
    return (
        <section className='impo-after impo-stack' aria-label={t('after')}>
            <h3 className='impo-heading'>{t('after')}</h3>
            {data.start && <StartFile start={data.start} may={about.may.variables} id={one.id} onDone={again} />}
            {data.settings && data.settings.length > 0 && <Settings key={data.settings.length} list={data.settings} id={one.id} onDone={again} />}
            {data.variables.length > 0 && <Variables key={`v${data.variables.length}`} list={data.variables} may={about.may.variables} id={one.id} onDone={again} />}
            {data.databases.length > 0 && (
                <div className='impo-part impo-databases'>
                    <h4>{t('databases')}</h4>
                    <p className='impo-help'>{t('databases_about')}</p>
                    <ul className='impo-list'>
                        {data.databases.map((base) => (
                            <li key={base.name} className='impo-base'>
                                <bdi dir='ltr'>{base.name}</bdi>
                                <bdi dir='ltr' className='impo-row-more'>
                                    {base.user}@{base.host}:{base.port}
                                </bdi>
                            </li>
                        ))}
                    </ul>
                    <PanelLink className='impo-link' destination={{ to: '/server/$id/databases', params: { id: identifier } }}>
                        {t('databases_open')}
                    </PanelLink>
                </div>
            )}
            {nothing && <p className='impo-help'>{t(data.settings ? 'after_nothing' : 'after_no_right')}</p>}
            {(one.from_panel || one.ready) && (
                <div className='impo-part impo-settle'>
                    <p className='impo-help'>{t('settle_help')}</p>
                    <Button color='grey' isSecondary isLoading={busy} onClick={() => void send(() => api.post(`/imports/${one.id}/settle`, {}))}>
                        {t('settle')}
                    </Button>
                </div>
            )}
        </section>
    );
}

function useSend(onDone: () => void) {
    const [busy, setBusy] = useState(false);
    const send = async (work: () => Promise<unknown>, said?: string) => {
        setBusy(true);
        try {
            await work();
            if (said) toast.success(said);
            onDone();
        } catch (error) {
            toast.error(why(error));
            // Some of it may be done.
            if (codeOf(error) === 'change_some') onDone();
        } finally {
            setBusy(false);
        }
    };
    return { busy, send };
}

function Settings({ list, id, onDone }: { list: Change[]; id: string; onDone: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const { busy, send } = useSend(onDone);
    const nameOf = (one: Change) => `${one.file}:${one.line}`;
    const [wants, setWants] = useState<Record<string, string>>(() => Object.fromEntries(list.map((one) => [nameOf(one), one.want])));
    const [off, setOff] = useState<string[]>([]);
    const chosen = list.filter((one) => !off.includes(nameOf(one)));
    return (
        <div className='impo-part impo-settings'>
            <h4>{t('settings')}</h4>
            <p className='impo-help'>{t('settings_about')}</p>
            <ul className='impo-changes'>
                {list.map((one) => {
                    const name = nameOf(one);
                    const on = !off.includes(name);
                    return (
                        <li key={name} data-off={!on || undefined}>
                            <label className='impo-check'>
                                <Checkbox checked={on} onChange={() => setOff(on ? [...off, name] : off.filter((other) => other !== name))} />
                                <span>
                                    <bdi dir='ltr'>{one.file}</bdi> <span className='impo-help'>{t(`left_${one.why}`)}</span>
                                </span>
                            </label>
                            <code dir='ltr' className='impo-line'>
                                {one.now.trim()}
                            </code>
                            <Input dir='ltr' className='impo-want' aria-label={t('settings_new', { file: one.file, line: one.line })} spellCheck={false} disabled={!on} value={wants[name] ?? ''} maxLength={2000} onChange={(event) => setWants({ ...wants, [name]: event.target.value })} />
                        </li>
                    );
                })}
            </ul>
            <Button className='impo-do' isLoading={busy} disabled={!chosen.length} onClick={() => void send(() => api.post(`/imports/${id}/after`, { changes: chosen.map((one) => ({ file: one.file, line: one.line, now: one.now, want: wants[nameOf(one)] ?? '' })) }), t('settings_done'))}>
                {t('settings_do', { count: chosen.length })}
            </Button>
        </div>
    );
}

function Variables({ list, may, id, onDone }: { list: After['variables']; may: boolean; id: string; onDone: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const { busy, send } = useSend(onDone);
    const [on, setOn] = useState<string[]>([]);
    return (
        <div className='impo-part impo-variables'>
            <h4>{t('variables')}</h4>
            <p className='impo-help'>{t(may ? 'variables_about' : 'variables_no_right')}</p>
            <ul className='impo-changes'>
                {list.map((one) => (
                    <li key={one.env} data-off={!one.fits || undefined}>
                        <label className='impo-check'>
                            <Checkbox checked={on.includes(one.env)} disabled={!may || !one.fits} onChange={(yes) => setOn(yes ? [...on, one.env] : on.filter((other) => other !== one.env))} />
                            <span>{one.name}</span>
                        </label>
                        <div className='impo-both'>
                            <span className='impo-help'>{t('value_here')}</span>
                            <code dir='ltr'>{one.secret ? t('value_secret') : one.here || t('value_none')}</code>
                            <span className='impo-help'>{t('value_there')}</span>
                            <code dir='ltr'>{one.secret ? t('value_secret') : one.there || t('value_none')}</code>
                        </div>
                        {!one.fits && <p className='impo-help'>{t('value_no')}</p>}
                    </li>
                ))}
            </ul>
            {may && (
                <Button className='impo-do' isLoading={busy} disabled={!on.length} onClick={() => void send(() => api.post(`/imports/${id}/variables`, { take: on }), t('variables_done'))}>
                    {t('variables_do', { count: on.length })}
                </Button>
            )}
        </div>
    );
}

function StartFile({ start, may, id, onDone }: { start: NonNullable<After['start']>; may: boolean; id: string; onDone: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const { busy, send } = useSend(onDone);
    const [file, setFile] = useState(start.files[0] ?? '');
    return (
        <div className='impo-part impo-start'>
            <h4>{t('start_file')}</h4>
            <p className='impo-help'>{t('start_file_about', { now: start.now || t('value_none') })}</p>
            {may && (
                <div className='impo-start-choice'>
                    <Label htmlFor='impo-jar'>{start.name}</Label>
                    <Select id='impo-jar' value={file} onChange={(value) => setFile(String(value))} options={start.files.map((value) => ({ value, label: value }))} />
                    <Button className='impo-do' isLoading={busy} onClick={() => void send(() => api.post(`/imports/${id}/variables`, { values: { [start.env]: file } }), t('variables_done'))}>
                        {t('start_file_do')}
                    </Button>
                </div>
            )}
        </div>
    );
}
