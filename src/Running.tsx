import { Alert, Button, Card, ProgressBar, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useApi, why, type About, type Compared, type Import } from './api';
import { Afterwards } from './After';
import { Again } from './Again';
import { Fact, size } from './ui';
import { lasts, number, useWords } from './words';

/** The steps this import has, in the order they come. */
const stepsOf = (one: Import): Import['step'][] => {
    const folders = one.source.kind === 'sftp' || one.source.kind === 'ftp';
    return [...(folders ? (['look'] as const) : []), ...(one.trial ? [] : [...(one.plan.stop ? (['off'] as const) : []), ...(one.plan.copy ? (['copy'] as const) : []), ...(one.plan.empty ? (['empty'] as const) : []), 'fetch' as const, ...(one.state.by_wings ? (['unpack'] as const) : []), ...(folders ? (['check'] as const) : [])])];
};

export function Running({ one, about, onChanged, onClose }: { one: Import; about: About; onChanged: (made?: Import) => void; onClose: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [again, setAgain] = useState<'on' | 'new' | null>(null);
    const [busy, setBusy] = useState(false);
    const { state } = one;
    const runs = one.status === 'running';
    const steps = stepsOf(one);
    // While it waits for its turn, the first step is the one it is at.
    const at = Math.max(0, steps.indexOf(one.step === 'own' ? 'fetch' : one.step));
    const brings = one.step === 'fetch';
    const percent = brings && state.total ? Math.min(99.9, ((state.done ?? 0) / state.total) * 100) : null;
    const left = brings && state.rate && state.total ? (state.total - (state.done ?? 0)) / state.rate : null;
    const n = (value: number) => number(value, locale);

    const stop = async () => {
        setBusy(true);
        try {
            await api.delete(`/imports/${one.id}`);
        } catch (error) {
            toast.error(why(error));
        }
        onChanged();
        setBusy(false);
    };

    return (
        <Card className='impo-run'>
            <div className='impo-head'>
                <h2>
                    {t(one.trial ? 'run_compare' : 'run_from')} <bdi>{one.label}</bdi>
                </h2>
                <p className='impo-state' data-state={one.status} role='status'>
                    <span className='impo-dot' aria-hidden />
                    {t(one.stopping ? 'state_stopping' : runs && one.step === 'slot' ? 'state_waiting' : `state_${one.status}`)}
                </p>
            </div>
            {runs ? (
                <div className='impo-stack'>
                    <ol className='impo-stages'>
                        {steps.map((step, number) => (
                            <li key={step} data-at={number < at ? 'past' : number === at ? 'now' : 'next'} aria-current={number === at ? 'step' : undefined}>
                                {t(`do_${step}`)}
                            </li>
                        ))}
                    </ol>
                    {brings && <ProgressBar value={percent} tone='accent' label={t('do_fetch')} />}
                    <div className='impo-numbers'>
                        {brings && percent !== null && <strong>{Math.floor(percent)}%</strong>}
                        {brings && state.total ? (
                            <span>
                                {size(state.done ?? 0)} / {size(state.total)}
                            </span>
                        ) : null}
                        {(state.files ?? 0) > 0 && <span>{brings && state.total_files ? t('files_of', { count: n(state.files ?? 0), all: n(state.total_files) }) : t('files', { count: state.files ?? 0 })}</span>}
                        {brings && state.rate ? <span>{t('per_second', { size: size(state.rate) })}</span> : null}
                        {left !== null && left < 360000 && <span>{t('left', { time: lasts(left, locale) })}</span>}
                    </div>
                    <p className='impo-now' dir={state.waits || one.step === 'own' ? undefined : 'ltr'}>
                        {one.step === 'own' ? t('own_about') : state.waits ? t(`waits_${state.waits}`) : state.now || '\u00a0'}
                    </p>
                    <div className='impo-foot'>
                        <p className='impo-help'>{t('run_leave')}</p>
                        <Button color='grey' isSecondary isLoading={busy || one.stopping} disabled={one.step === 'unpack'} onClick={() => void stop()}>
                            {t('stop')}
                        </Button>
                    </div>
                </div>
            ) : (
                <div className='impo-stack impo-rise'>
                    {one.problem && (
                        <Alert type='danger' className='impo-problem'>
                            {one.problem.text}
                        </Alert>
                    )}
                    {(one.status === 'failed' || one.status === 'stopped') && !one.trial && <p>{t(state.emptied ? 'ended_half_empty' : 'ended_half')}</p>}
                    {one.trial && one.status === 'done' && state.looked && <Difference sums={state.looked} />}
                    {one.problem?.code === 'none_came' && <Names title={t('failed_names')} list={state.sums?.problems ?? []} word='why' />}
                    {!one.trial && (one.status === 'done' || one.status === 'partial') && <Result one={one} />}
                    <div className='impo-foot'>
                        <Button color='grey' isSecondary onClick={onClose}>
                            {t('new')}
                        </Button>
                        {one.status !== 'done' && !one.trial ? (
                            <Button onClick={() => setAgain('on')}>{t(one.status === 'partial' ? 'retry' : 'go_on')}</Button>
                        ) : (
                            <Button isSecondary={!one.trial} color={one.trial ? undefined : 'grey'} onClick={() => setAgain('new')}>
                                {t(one.trial ? 'bring' : 'pull_again')}
                            </Button>
                        )}
                    </div>
                    {(one.status === 'done' || one.status === 'partial') && !one.trial && <Afterwards one={one} about={about} onChanged={onChanged} />}
                </div>
            )}
            {again && (
                <Again
                    one={one}
                    about={about}
                    on={again === 'on'}
                    onClose={() => setAgain(null)}
                    onStarted={(made) => {
                        setAgain(null);
                        onChanged(made);
                    }}
                />
            )}
        </Card>
    );
}

/** The files that were not brought, or are not the same, with the reason. */
function Names({ title, list, word, shown = false }: { title: string; list: [string, string][]; word: 'why' | 'differs'; shown?: boolean }) {
    const { t } = useWords();
    const [open, setOpen] = useState(shown);
    if (!list.length) return null;
    const known = word === 'why' ? ['not_found', 'no_access', 'not_ours', 'link', 'path', 'not_file', 'not_folder', 'exists'] : ['missing', 'size', 'time', 'kind'];
    return (
        <div className='impo-names'>
            <button type='button' className='impo-link' aria-expanded={open} onClick={() => setOpen(!open)}>
                {title}
            </button>
            {open && (
                <ul className='impo-rise'>
                    {list.map(([path, code]) => (
                        <li key={path}>
                            <bdi dir='ltr'>{path}</bdi>
                            <span>{t(`${word}_${known.includes(code) ? code : 'other'}`)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function Difference({ sums }: { sums: Compared }) {
    const { t, locale } = useWords();
    const n = (value: number) => number(value, locale);
    const same = sums.missing === 0 && sums.different === 0;
    return (
        <>
            {same && <p className='impo-lead'>{t('diff_none')}</p>}
            <dl className='impo-facts'>
                <Fact name={t('diff_there')}>
                    {n(sums.files)} ({size(sums.bytes)})
                </Fact>
                <Fact name={t('diff_same')}>{n(sums.same)}</Fact>
                <Fact name={t('diff_missing')}>
                    {n(sums.missing)}
                    {sums.missing > 0 && ` (${size(sums.missing_bytes)})`}
                </Fact>
                <Fact name={t('diff_newer_there')}>{n(sums.newer_there)}</Fact>
                <Fact name={t('diff_newer_here')}>{n(sums.newer_here)}</Fact>
                {(sums.time_unknown ?? 0) > 0 && <Fact name={t('diff_unknown')}>{n(sums.time_unknown ?? 0)}</Fact>}
                {sums.left_out > 0 && <Fact name={t('left_out')}>{n(sums.left_out)}</Fact>}
            </dl>
            <Names title={t('diff_names')} list={sums.differ} word='differs' />
        </>
    );
}

function Result({ one }: { one: Import }) {
    const { t, locale } = useWords();
    const { sums = {}, checked } = one.state;
    const n = (value: number) => number(value, locale);
    const failed = sums.failed ?? 0;
    const partial = one.status === 'partial';
    return (
        <>
            {one.state.by_wings ? (
                <p className='impo-lead'>{t('done_wings')}</p>
            ) : (
                <p className={partial ? 'impo-lead impo-wrong' : 'impo-lead'}>
                    {partial ? t('lacks', { count: one.state.lacks }) : checked ? t('check_right', { count: checked.files, size: size(checked.bytes) }) : (sums.files ?? 0) + (sums.same ?? 0) === 0 ? t('done_none') : t('done_counted', { count: (sums.files ?? 0) + (sums.same ?? 0) })}
                </p>
            )}
            {one.state.unchecked && <p>{t('unchecked')}</p>}
            {!one.state.by_wings && (
                <dl className='impo-facts'>
                    <Fact name={t('done_new')}>
                        {n(sums.files ?? 0)} ({size(sums.bytes ?? 0)})
                    </Fact>
                    {(sums.same ?? 0) > 0 && <Fact name={t('done_same')}>{n(sums.same ?? 0)}</Fact>}
                    {(sums.kept ?? 0) > 0 && <Fact name={t('done_kept')}>{n(sums.kept ?? 0)}</Fact>}
                    {(sums.left_out ?? 0) > 0 && (
                        <Fact name={t('left_out')}>
                            {n(sums.left_out ?? 0)}
                            <span className='impo-help'>{t('left_out_help')}</span>
                        </Fact>
                    )}
                    {failed > 0 && <Fact name={t('done_not')}>{n(failed)}</Fact>}
                </dl>
            )}
            <Names title={t('failed_names')} list={sums.problems ?? []} word='why' shown={partial} />
            {checked && partial && <Names title={t('diff_names')} list={checked.differ} word='differs' shown />}
            {(one.plan.apart?.length ?? 0) > 0 && (
                <p className='impo-help'>
                    {t('apart')}: <bdi dir='ltr'>{one.plan.apart?.join(', ')}</bdi>
                </p>
            )}
            {(one.state.stayed?.length ?? 0) > 0 && (
                <p className='impo-help'>
                    {t('stayed')}: <bdi dir='ltr'>{one.state.stayed?.join(', ')}</bdi>
                </p>
            )}
        </>
    );
}
