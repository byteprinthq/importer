import { Alert, Button, Checkbox, Dialog, Input, TextArea } from '@pterodactyl/sdk';
import { useState } from 'react';
import { codeOf, unknownOf, useApi, why, type About, type Import, type Unknown } from './api';
import { Confirm } from './Confirm';
import { Goes, Here, isReady, Runs, useRuns, type Wish } from './Here';
import { Field, Secret } from './ui';
import { useWords } from './words';

/** Go on with an import that stopped, or bring once more what has changed. Asks for the password only when it is not there any more. */
export function Again({ one, about, on, onClose, onStarted }: { one: Import; about: About; on: boolean; onClose: () => void; onStarted: (made: Import) => void }) {
    const { t, dir } = useWords();
    const api = useApi();
    const [asks, setAsks] = useState(!one.ready);
    const [byKey, setByKey] = useState(false);
    const [secret, setSecret] = useState('');
    const [passphrase, setPassphrase] = useState('');
    const [wish, setWish] = useState<Wish>({ to: '', unwrap: true, replace: one.trial ? one.plan.replace : 'always', empty: false, copy: false, stop: false });
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const [unknown, setUnknown] = useState<Unknown | null>(null);
    const runs = useRuns(api.uuid);
    const { kind } = one.source;
    // Planned, but not done yet: whoever goes on sees what is deleted and says yes to it himself.
    const empties = on && one.plan.empty && !one.state.emptied;
    const [yes, setYes] = useState(false);
    const partial = one.status === 'partial';

    const start = async (confirm?: string, changed = false) => {
        setBusy(true);
        setProblem(null);
        try {
            const said = !asks ? {} : kind === 'archive' ? { address: secret.trim() } : byKey ? { key: `${secret.trim()}\n`, passphrase } : { password: secret };
            const { replace, copy, stop, goes } = wish;
            onStarted(await api.post<Import>(`/imports/${one.id}/again`, { ...said, on, stop, confirm, changed, ...(on ? { goes: empties ? goes : undefined } : { replace, copy }) }));
        } catch (error) {
            const key = unknownOf(error);
            setUnknown(key);
            if (codeOf(error) === 'secret') setAsks(true);
            if (!key) setProblem(why(error));
        } finally {
            setBusy(false);
        }
    };
    if (unknown) return <Confirm unknown={unknown} host={one.label} busy={busy} onYes={(key, changed) => void start(key, changed)} onClose={() => setUnknown(null)} />;
    return (
        <Dialog open onClose={onClose} title={t(on ? (partial ? 'retry' : 'go_on') : one.trial ? 'bring' : 'pull_again')}>
            <div className='impo-again impo-stack' dir={dir}>
                <p>{t(on ? (partial ? 'retry_about' : 'go_on_about') : one.trial ? 'bring_about' : 'pull_again_about')}</p>
                {asks &&
                    (kind === 'archive' ? (
                        <Field label={t('archive_address')} help={t('again_address')}>
                            {(id, help) => <Input id={id} aria-describedby={help} dir='ltr' type='url' autoComplete='off' value={secret} maxLength={2048} onChange={(event) => setSecret(event.target.value)} />}
                        </Field>
                    ) : (
                        <>
                            <Field label={t(byKey ? 'ssh_key' : kind === 'git' ? 'git_token' : 'password')} help={t('again_password', { user: one.source.user ?? '', host: one.source.host ?? one.label })}>
                                {(id, help) =>
                                    byKey ? (
                                        <TextArea id={id} aria-describedby={help} dir='ltr' className='impo-ssh' rows={5} spellCheck={false} value={secret} maxLength={20000} onChange={(event) => setSecret(event.target.value)} />
                                    ) : (
                                        <Secret id={id} aria-describedby={help} dir='ltr' autoComplete='off' value={secret} maxLength={1000} onValueChange={setSecret} />
                                    )
                                }
                            </Field>
                            {byKey && <Field label={t('passphrase')}>{(id) => <Secret id={id} dir='ltr' autoComplete='off' value={passphrase} maxLength={1000} onValueChange={setPassphrase} />}</Field>}
                            {kind === 'sftp' && (
                                <button type='button' className='impo-link' onClick={() => (setByKey(!byKey), setSecret(''))}>
                                    {t(byKey ? 'with_password' : 'with_key')}
                                </button>
                            )}
                        </>
                    ))}
                {empties && (
                    <>
                        {!one.mine && <p>{t('goes_by', { name: one.by })}</p>}
                        <Goes onSeen={(goes) => setWish((before) => ({ ...before, goes }))} />
                        {wish.goes && (
                            <label className='impo-check'>
                                <Checkbox checked={yes} onChange={setYes} />
                                {t('goes_yes')}
                            </label>
                        )}
                    </>
                )}
                {on ? (
                    <Runs uuid={api.uuid} may={about.may.stop} stop={wish.stop} onChange={(stop) => setWish({ ...wish, stop })} />
                ) : (
                    <Here uuid={api.uuid} about={about} archive={false} fixed wish={wish} bare onChange={setWish} onBare={() => undefined} />
                )}
                {problem && (
                    <Alert type='danger' className='impo-problem'>
                        {problem}
                    </Alert>
                )}
            </div>
            <Dialog.Footer>
                <Button color='grey' isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={busy} disabled={(empties && (!yes || !wish.goes)) || (asks && kind !== 'ftp' && !secret) || (on ? runs && !wish.stop : !isReady(wish, about, runs, true))} onClick={() => void start()}>
                    {t(on ? (partial ? 'retry' : 'go_on') : 'start')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
