import { Alert, Button, Card, Dialog, Icon, Label, Select, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { ChevronRight, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useApi, why, unknownOf, type About, type Import, type Kind, type Place, type Seen, type SourceShown, type Unknown } from './api';
import { Confirm } from './Confirm';
import { Foot, Here, isReady, useRuns, type Wish } from './Here';
import { Login, type Signed } from './Login';
import { count, join } from './paths';
import { Picker, type Picked } from './Picker';
import { exactly, Fact, size } from './ui';
import { hours, number, useWords } from './words';
import { useAddress, sure } from './step';

type Step = 'from' | 'login' | 'pick' | 'here' | 'go';
const fresh: Wish = { to: '', replace: 'always', empty: false, copy: false, stop: false, unwrap: true };

/** What the plan of this server allows, before anybody runs into it. */
function Limits({ about }: { about: About }) {
    const { t, locale } = useWords();
    const { bytes, daily, used } = about.limits;
    if (!bytes && !daily) return null;
    return (
        <p className='impo-help impo-limits'>
            {bytes > 0 && <span>{t('limit_size', { size: size(bytes) })} </span>}
            {daily > 0 && <span>{t('limit_day', { used: number(used, locale), most: number(daily, locale) })}</span>}
        </p>
    );
}

const order: Step[] = ['from', 'login', 'pick', 'here', 'go'];

/** From the first question to Start, in one card. Nothing changes before the last button. */
export function Wizard({ about, onStarted, onChanged }: { about: About; onStarted: (made: Import) => void; onChanged: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [asked, go] = useAddress();
    const [kind, setKind] = useState<Kind | null>(null);
    const [place, setPlace] = useState<{ place: Place; seen: Seen } | null>(null);
    const [signed, setSigned] = useState<Signed | null>(null);
    const [branch, setBranch] = useState('');
    const [picked, setPicked] = useState<Picked | null>(null);
    const [wish, setWish] = useState<Wish>(fresh);
    const [bare, setBare] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [unknown, setUnknown] = useState<{ place: Place; unknown: Unknown } | null>(null);
    const [forget, setForget] = useState<Place | null>(null);
    const runs = useRuns(api.uuid);

    const seen = place?.seen ?? signed?.seen ?? null;
    const source: Partial<SourceShown> = place?.place.source ?? signed?.source ?? {};
    const folders = kind === 'panel' || kind === 'sftp' || kind === 'ftp';
    const steps: Step[] = ['from', ...(place ? [] : (['login'] as const)), ...(folders ? (['pick'] as const) : []), 'here', 'go'];
    // The browser's back button goes one step back. A step nothing is known for yet, as after a reload, is the first one.
    const wanted = steps.find((one) => one === asked) ?? 'from';
    const step: Step = (wanted === 'login' ? kind : seen) ? wanted : 'from';
    const at = steps.indexOf(step);
    useNavigationBlocker(signed !== null || place !== null, { confirm: ({ current, next }) => current.pathname === next.pathname || sure(t('leave_page'))() });
    const heading = useRef<HTMLHeadingElement>(null);
    const moved = useRef(false);
    const to = (next: Step) => {
        setProblem(null);
        moved.current = true;
        go(next === 'from' ? '' : next, order.indexOf(next) < order.indexOf(step));
    };
    useEffect(() => {
        if (!moved.current) return;
        heading.current?.focus({ preventScroll: true });
        heading.current?.scrollIntoView({ block: 'nearest' });
    }, [step]);

    const usePlace = async (one: Place, confirm?: string, changed = false) => {
        setBusy(`place-${one.id}`);
        setProblem(null);
        try {
            const found = await api.post<Seen>('/look', { place: one.id, folder: '', confirm, changed });
            setUnknown(null);
            setPlace({ place: one, seen: found });
            setSigned(null);
            setKind(one.source.kind);
            setPicked(null);
            setBranch(one.source.branch ?? '');
            to(one.source.kind === 'sftp' || one.source.kind === 'ftp' ? 'pick' : 'here');
        } catch (error) {
            const key = unknownOf(error);
            setUnknown(key && { place: one, unknown: key });
            if (!key) setProblem(why(error));
        } finally {
            setBusy(null);
        }
    };
    const forgetPlace = async () => {
        if (!forget) return;
        try {
            await api.delete(`/places/${forget.id}`);
            onChanged();
        } catch (error) {
            toast.error(why(error));
        }
        setForget(null);
    };
    const from = place ? { place: place.place.id } : { source: signed?.source };
    const start = async (trial: boolean) => {
        setBusy(trial ? 'trial' : 'start');
        setProblem(null);
        try {
            const ticks = picked && count(picked.ticks) ? Object.entries(picked.ticks).map(([folder, names]) => ({ folder, names })) : [{ folder: picked?.folder ?? '', names: [] }];
            const made = await api.post<Import>('/imports', {
                ...(place ? from : { source: { ...signed?.source, ...(kind === 'git' && branch ? { branch } : {}) } }),
                ...(folders ? { picked: ticks } : {}),
                keep_as: signed?.keepAs ?? undefined,
                panel: signed?.panel ?? undefined,
                ...wish,
                replace: wish.empty ? 'always' : wish.replace,
                trial,
            });
            onStarted(made);
        } catch (error) {
            setProblem(why(error));
        } finally {
            setBusy(null);
        }
    };
    const names = picked ? Object.entries(picked.ticks).flatMap(([folder, all]) => all.map((name) => join(folder, name))) : [];

    return (
        <Card className='impo-wizard'>
            <div className='impo-head'>
                <h2 ref={heading} tabIndex={-1}>
                    {t(`step_${step}`)}
                </h2>
                {at > 0 && <p className='impo-step'>{t('step_of', { at: at + 1, all: steps.length })}</p>}
            </div>
            {at > 0 && (
                <div className='impo-steps' aria-hidden>
                    {steps.map((one, number) => (
                        <span key={one} data-done={number <= at || undefined} />
                    ))}
                </div>
            )}
            <div key={step} className='impo-body impo-rise'>
                {step === 'from' && (
                    <div className='impo-stack'>
                        {!about.ready && (
                            <Alert type='warning' className='impo-no-program'>
                                {about.why} {about.kinds.includes('archive') && t('only_archive')}
                            </Alert>
                        )}
                        {about.places.length > 0 && (
                            <div>
                                <h3 className='impo-label'>{t('places')}</h3>
                                <ul className='impo-list impo-places'>
                                    {about.places.map((one) => (
                                        <li key={one.id}>
                                            <button type='button' className='impo-row' disabled={busy !== null || (!about.ready && one.source.kind !== 'archive')} onClick={() => void usePlace(one)} aria-busy={busy === `place-${one.id}`}>
                                                <span className='impo-row-name'>{one.name}</span>
                                                <span className='impo-row-more' dir='ltr'>
                                                    {exactly(one.source)}
                                                </span>
                                            </button>
                                            <button type='button' className='impo-plain' aria-label={t('place_forget', { name: one.name })} title={t('place_forget', { name: one.name })} onClick={() => setForget(one)}>
                                                <Icon icon={X} />
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                                <h3 className='impo-label impo-or'>{t('places_or')}</h3>
                            </div>
                        )}
                        <Limits about={about} />
                        <ul className='impo-kinds'>
                            {about.kinds.map((one) => (
                                <li key={one}>
                                    <button
                                        type='button'
                                        className='impo-kind'
                                        disabled={!about.ready && one !== 'archive'}
                                        onClick={() => {
                                            if (one !== kind || place) setSigned(null);
                                            setPlace(null);
                                            setPicked(null);
                                            setBranch('');
                                            setKind(one);
                                            to('login');
                                        }}
                                    >
                                        <span>
                                            <span className='impo-kind-name'>{t(`kind_${one}`)}</span>
                                            <span className='impo-help'>{t(`kind_${one}_help`)}</span>
                                        </span>
                                        <ChevronRight aria-hidden />
                                    </button>
                                </li>
                            ))}
                        </ul>
                        {about.kinds.length === 0 && <p className='impo-empty'>{t('kinds_none')}</p>}
                    </div>
                )}
                {step === 'login' && kind && (
                    <Login
                        kind={kind}
                        about={about}
                        before={signed}
                        onBack={() => to('from')}
                        onDone={(done) => {
                            setSigned(done);
                            setPicked(null);
                            setBranch(done.seen.main ?? '');
                            to(folders ? 'pick' : 'here');
                        }}
                    />
                )}
                {step === 'pick' && seen && <Picker from={from} first={seen} before={picked} onBack={() => to(place ? 'from' : 'login')} onDone={(done) => (setPicked(done), to('here'))} />}
                {step === 'here' && (
                    <div className='impo-stack'>
                        {kind === 'git' && seen && (
                            <div className='impo-field'>
                                <Label htmlFor='impo-branch'>{t('branch')}</Label>
                                <Select id='impo-branch' value={branch} onChange={(value) => setBranch(String(value))} options={[...(seen.branches ?? []), ...(seen.tags ?? [])].map((value) => ({ value, label: value }))} />
                            </div>
                        )}
                        <Here uuid={api.uuid} about={about} archive={kind === 'archive'} wish={wish} bare={bare} onChange={setWish} onBare={setBare} />
                        <Foot back={t('back')} onBack={() => to(folders ? 'pick' : place ? 'from' : 'login')}>
                            <Button disabled={!isReady(wish, about, runs, bare)} onClick={() => to('go')}>
                                {t('next')}
                            </Button>
                        </Foot>
                    </div>
                )}
                {step === 'go' && (
                    <div className='impo-stack'>
                        <dl className='impo-facts'>
                            <Fact name={t('sum_from')}>
                                <bdi>{signed?.details ? `${signed.details.name} (${signed.details.panel})` : (place?.place.name ?? seen?.label)}</bdi>
                                {branch && kind === 'git' && <bdi className='impo-more-line'>{branch}</bdi>}
                                {typeof seen?.size === 'number' && <span className='impo-more-line'>{size(seen.size)}</span>}
                                {source.tls === 'none' && <span className='impo-more-line'>{t('sum_open')}</span>}
                            </Fact>
                            <Fact name={t('sum_what')}>
                                {names.length ? (
                                    <>
                                        {names.slice(0, 6).map((name) => (
                                            <bdi key={name} className='impo-more-line' dir='ltr'>
                                                {name}
                                            </bdi>
                                        ))}
                                        {names.length > 6 && <span className='impo-more-line'>{t('sum_more', { count: names.length - 6 })}</span>}
                                    </>
                                ) : picked?.folder ? (
                                    t('sum_all_in', { folder: picked.folder })
                                ) : (
                                    t('sum_all')
                                )}
                            </Fact>
                            <Fact name={t('sum_to')}>
                                <bdi dir='ltr'>/{wish.to.replace(/^\/+/, '')}</bdi>
                            </Fact>
                            <Fact name={t('sum_there')}>
                                {t(wish.empty ? 'sum_empty' : about.ready ? `exists_${wish.replace}` : 'exists_always')}
                                {wish.empty &&
                                    wish.goes?.slice(0, 6).map((name) => (
                                        <bdi key={name} className='impo-more-line' dir='ltr'>
                                            {name}
                                        </bdi>
                                    ))}
                                {wish.empty && (wish.goes?.length ?? 0) > 6 && <span className='impo-more-line'>{t('sum_more', { count: (wish.goes?.length ?? 0) - 6 })}</span>}
                            </Fact>
                            <Fact name={t('sum_first')}>{runs && wish.stop && <span className='impo-more-line'>{t('do_off')}</span>}
                                {wish.copy ? <span className='impo-more-line'>{t('do_copy')}</span> : wish.empty ? t('sum_no_copy') : !(runs && wish.stop) && t('sum_nothing')}</Fact>
                            {signed?.keepAs && <Fact name={t('sum_keep')}>{signed.keepAs}</Fact>}
                        </dl>
                        <Limits about={about} />
                        <p className='impo-help'>{about.keep_hours ? t('go_about', { hours: hours(about.keep_hours, locale) }) : t('go_about_now')}</p>
                        {problem && (
                            <Alert type='danger' className='impo-problem impo-rise'>
                                {problem}
                            </Alert>
                        )}
                        <Foot back={t('back')} onBack={() => to('here')}>
                            {folders && (
                                <Button color='grey' isSecondary isLoading={busy === 'trial'} disabled={busy !== null} onClick={() => void start(true)}>
                                    {t('compare')}
                                </Button>
                            )}
                            <Button isLoading={busy === 'start'} disabled={busy !== null || (about.limits.daily > 0 && about.limits.used >= about.limits.daily)} onClick={() => void start(false)}>
                                {t('start')}
                            </Button>
                        </Foot>
                    </div>
                )}
                {step === 'from' && problem && (
                    <Alert type='danger' className='impo-problem impo-rise'>
                        {problem}
                    </Alert>
                )}
            </div>
            {unknown && <Confirm unknown={unknown.unknown} host={unknown.place.source.host ?? ''} busy={busy !== null} onYes={(key, changed) => void usePlace(unknown.place, key, changed)} onClose={() => setUnknown(null)} />}
            <Dialog.Confirm open={forget !== null} onClose={() => setForget(null)} title={t('place_forget_title')} confirm={t('forget')} onConfirmed={() => void forgetPlace()}>
                {t('place_forget_about', { name: forget?.name ?? '' })}
            </Dialog.Confirm>
        </Card>
    );
}
