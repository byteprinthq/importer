import { Alert, Button, Checkbox, Input, Select, Spinner, TextArea } from '@pterodactyl/sdk';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { codeOf, unknownOf, useApi, why, type About, type Kind, type PanelDetails, type PanelServer, type Seen, type Source, type Unknown } from './api';
import { Confirm } from './Confirm';
import { Field, Secret } from './ui';
import { hours, useWords } from './words';

export interface Panel {
    address: string;
    key: string;
    server: string;
}
export interface Signed {
    source: Source;
    seen: Seen;
    keepAs: string | null;
    panel: Panel | null;
    details: PanelDetails | null;
}

const ports = { sftp: '22', ftp: '21' };

/** Step two: who and where. Ends with a look at the other side, so whoever goes on knows that it works. */
export function Login({ kind, about, before, onBack, onDone }: { kind: Kind; about: About; before: Signed | null; onBack: () => void; onDone: (signed: Signed) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const folders = kind === 'sftp' || kind === 'ftp' || kind === 'panel';
    const first = before?.source;
    const [panel, setPanel] = useState<Panel>(before?.panel ?? { address: '', key: '', server: '' });
    const [servers, setServers] = useState<PanelServer[] | null>(null);
    const [details, setDetails] = useState<PanelDetails | null>(before?.details ?? null);
    const [host, setHost] = useState(first?.host ?? '');
    const [port, setPort] = useState(String(first?.port ?? (kind === 'ftp' ? ports.ftp : ports.sftp)));
    const [user, setUser] = useState(first?.user ?? '');
    const [password, setPassword] = useState(first?.password ?? '');
    const [byKey, setByKey] = useState(Boolean(first?.key));
    const [key, setKey] = useState(first?.key ?? '');
    const [passphrase, setPassphrase] = useState(first?.passphrase ?? '');
    const [tls, setTls] = useState(first?.tls ?? 'explicit');
    const [address, setAddress] = useState(first?.address ?? '');
    const [closed, setClosed] = useState(Boolean(first?.password) && kind === 'git');
    const [keep, setKeep] = useState(before?.keepAs !== null && before?.keepAs !== undefined);
    const [keepAs, setKeepAs] = useState(before?.keepAs ?? '');
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const [unknown, setUnknown] = useState<Unknown | null>(null);
    const card = useRef<HTMLFormElement>(null);
    const asking = kind === 'panel' && !details;
    useEffect(() => card.current?.querySelector<HTMLInputElement>('input')?.focus(), [asking]);

    const source = (): Source => {
        if (folders) {
            const login = { host: host.trim(), port: Number(port), user: user.trim() };
            if (kind === 'ftp') return { kind, ...login, password, tls };
            return { kind: 'sftp', ...login, ...(byKey ? { key: `${key.trim()}\n`, passphrase } : { password }) };
        }
        return kind === 'git' ? { kind, address: address.trim(), ...(closed ? { user: user.trim(), password } : {}) } : { kind: 'archive', address: address.trim() };
    };
    const run = async (work: () => Promise<void>) => {
        setBusy(true);
        setProblem(null);
        try {
            await work();
        } catch (error) {
            const key = unknownOf(error);
            setUnknown(key);
            if (!key) setProblem(why(error));
            // The key was not right: the field is where it goes on.
            if (codeOf(error) === 'key_wrong') setServers(null);
        } finally {
            setBusy(false);
        }
    };
    const connect = (confirm?: string, changed = false) =>
        run(async () => {
            const ready = source();
            const seen = await api.post<Seen>('/look', { source: ready, folder: '', confirm, changed });
            setUnknown(null);
            onDone({ source: ready, seen, keepAs: keep ? keepAs.trim() || seen.label.slice(0, 80) : null, panel: details ? panel : null, details });
        });
    const list = () => run(async () => setServers((await api.post<{ servers: PanelServer[] }>('/panel', panel)).servers));
    const choose = (server: string) =>
        run(async () => {
            const found = await api.post<PanelDetails>('/panel/server', { ...panel, server });
            setPanel({ ...panel, server });
            setHost(found.host);
            setPort(String(found.port));
            setUser(found.user);
            setDetails(found);
        });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        void (asking ? list() : connect());
    };
    const plain = { dir: 'ltr' as const, autoCapitalize: 'off', autoComplete: 'off', spellCheck: false };

    return (
        <form ref={card} className='impo-login impo-stack' onSubmit={submit} onInput={() => setProblem(null)}>
            {asking ? (
                <>
                    <Field label={t('panel_address')} help={t('panel_address_help')}>
                        {(id, help) => <Input id={id} aria-describedby={help} {...plain} inputMode='url' placeholder='panel.example.com' value={panel.address} maxLength={500} required onChange={(event) => (setServers(null), setPanel({ ...panel, address: event.target.value }))} />}
                    </Field>
                    <Field label={t('panel_key')} help={t('panel_key_help')}>
                        {(id, help) => <Secret id={id} aria-describedby={help} {...plain} value={panel.key} maxLength={200} required onValueChange={(key) => (setServers(null), setPanel({ ...panel, key }))} />}
                    </Field>
                    {servers && (
                        <div className='impo-field impo-rise'>
                            <p className='impo-label'>{t(servers.length ? 'panel_which' : 'panel_none')}</p>
                            {servers.length > 0 && (
                                <ul className='impo-list impo-servers'>
                                    {servers.map((one) => (
                                        <li key={one.id}>
                                            <button type='button' className='impo-row' disabled={busy} onClick={() => void choose(one.id)}>
                                                <span className='impo-row-name'>{one.name}</span>
                                                <span className='impo-row-more'>{one.node}</span>
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    )}
                </>
            ) : folders ? (
                <>
                    {details && (
                        <p className='impo-from-panel'>
                            {t('panel_found', { name: details.name, panel: details.panel })}{' '}
                            <button type='button' className='impo-link' onClick={() => setDetails(null)}>
                                {t('panel_other')}
                            </button>
                        </p>
                    )}
                    <div className='impo-host'>
                        <Field label={t('host')}>{(id) => <Input id={id} {...plain} placeholder='old.example.com' value={host} maxLength={253} required onChange={(event) => setHost(event.target.value)} />}</Field>
                        <Field label={t('port')}>{(id) => <Input id={id} {...plain} inputMode='numeric' pattern='[0-9]{1,5}' value={port} maxLength={5} required onChange={(event) => setPort(event.target.value)} />}</Field>
                    </div>
                    {kind === 'ftp' && (
                        <>
                            <Field label={t('tls')} help={t('tls_help')}>{(id) => <Select id={id} value={tls} onChange={(value) => (setTls(String(value)), setPort(value === 'implicit' && port === '21' ? '990' : value !== 'implicit' && port === '990' ? '21' : port))} options={['explicit', 'implicit', ...(about.open_ftp ? ['none'] : [])].map((value) => ({ value, label: t(`tls_${value}`) }))} />}</Field>
                            {tls === 'none' && (
                                <Alert type='warning' className='impo-open impo-rise'>
                                    {t('tls_warning')}
                                </Alert>
                            )}
                        </>
                    )}
                    <Field label={t('user')} help={kind === 'sftp' ? t('user_help') : undefined}>
                        {(id, help) => <Input id={id} aria-describedby={help} {...plain} value={user} maxLength={255} required onChange={(event) => setUser(event.target.value)} />}
                    </Field>
                    {byKey ? (
                        <>
                            <Field label={t('ssh_key')} help={t('ssh_key_help')}>
                                {(id, help) => <TextArea id={id} aria-describedby={help} {...plain} className='impo-ssh' rows={6} value={key} maxLength={20000} required placeholder='-----BEGIN OPENSSH PRIVATE KEY-----' onChange={(event) => setKey(event.target.value)} />}
                            </Field>
                            <Field label={t('passphrase')} help={t('passphrase_help')}>
                                {(id, help) => <Secret id={id} aria-describedby={help} {...plain} value={passphrase} maxLength={1000} onValueChange={setPassphrase} />}
                            </Field>
                        </>
                    ) : (
                        <Field label={t('password')} help={details ? t('password_panel') : undefined}>
                            {(id, help) => <Secret id={id} aria-describedby={help} {...plain} value={password} maxLength={1000} required={kind !== 'ftp'} onValueChange={setPassword} />}
                        </Field>
                    )}
                    {kind !== 'ftp' && (
                        <button type='button' className='impo-link' onClick={() => setByKey(!byKey)}>
                            {t(byKey ? 'with_password' : 'with_key')}
                        </button>
                    )}
                </>
            ) : (
                <>
                    <Field label={t(kind === 'git' ? 'git_address' : 'archive_address')} help={t(kind === 'git' ? 'git_help' : 'archive_help')}>
                        {(id, help) => <Input id={id} aria-describedby={help} {...plain} type='url' placeholder={kind === 'git' ? 'https://github.com/me/server.git' : 'https://example.com/backup.tar.gz'} value={address} maxLength={2048} required onChange={(event) => setAddress(event.target.value)} />}
                    </Field>
                    {kind === 'git' && (
                        <label className='impo-check'>
                            <Checkbox checked={closed} onChange={setClosed} />
                            {t('git_closed')}
                        </label>
                    )}
                    {closed && (
                        <div className='impo-pair impo-rise'>
                            <Field label={t('user')}>{(id) => <Input id={id} {...plain} value={user} maxLength={255} required onChange={(event) => setUser(event.target.value)} />}</Field>
                            <Field label={t('git_token')}>{(id) => <Secret id={id} {...plain} value={password} maxLength={1000} required onValueChange={setPassword} />}</Field>
                        </div>
                    )}
                </>
            )}
            {!asking && about.can_keep && (
                <div className='impo-field'>
                    <label className='impo-check'>
                        <Checkbox aria-label={t('keep')} checked={keep} onChange={setKeep} />
                        {t('keep')}
                    </label>
                    {about.keep_hours > 0 && <p className='impo-help'>{t('keep_note', { hours: hours(about.keep_hours, locale) })}</p>}
                    {keep && (
                        <div className='impo-rise'>
                            <Field label={t('keep_name')} help={t('keep_help')}>
                                {(id, help) => <Input id={id} aria-describedby={help} value={keepAs} maxLength={80} onChange={(event) => setKeepAs(event.target.value)} />}
                            </Field>
                        </div>
                    )}
                </div>
            )}
            {problem && (
                <Alert type='danger' className='impo-problem impo-rise'>
                    {problem}
                </Alert>
            )}
            <div className='impo-foot'>
                <Button color='grey' isSecondary onClick={onBack}>
                    {t('back')}
                </Button>
                {asking && servers ? (
                    busy && <Spinner size='small' />
                ) : (
                    <Button type='submit' isLoading={busy}>
                        {t(asking ? 'panel_list' : 'connect')}
                    </Button>
                )}
            </div>
            {unknown && <Confirm unknown={unknown} host={host} busy={busy} onYes={(key, changed) => void connect(key, changed)} onClose={() => setUnknown(null)} />}
        </form>
    );
}
