import { Button, Card, Icon, invalidateServerData, PageHeading, ServerContentBlock, Spinner, toast } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { useApi, why, type About, type Import } from './api';
import { Running } from './Running';
import { Wizard } from './Wizard';
import { day } from './texts';
import { exactly } from './ui';
import { useWords } from './words';
import { useAddress } from './step';

export default function Page() {
    const { t, locale, silent, dir } = useWords();
    const api = useApi();
    const queries = useQueryClient();
    const { data, error, isPending, refetch } = useQuery({
        queryKey: api.key,
        queryFn: () => api.get<About>('/'),
        refetchInterval: (query) => (query.state.data?.imports.some((one) => one.status === 'running') ? 1500 : false),
    });
    // Nothing chosen: the running one, else the way in.
    const [asked, go] = useAddress();
    const open = asked.startsWith('import-') ? asked.slice(7) : null;
    const setOpen = (id: string | null, instead = false) => go(id ? `import-${id}` : '', instead || id === null);
    const running = data?.imports.find((one) => one.status === 'running');
    const shown = data?.imports.find((one) => one.id === open) ?? running;

    // It ended while the page was open: it stays in view, and the rest of the panel has something new to show.
    const before = useRef<string | null>(null);
    useEffect(() => {
        if (before.current && before.current !== running?.id) {
            if (!open) setOpen(before.current, true);
            void invalidateServerData(api.uuid, ['files', 'resources', 'backups']);
        }
        before.current = running?.id ?? null;
    }, [running?.id, api.uuid]);

    const changed = (made?: Import) => {
        if (made) {
            queries.setQueryData<About>(api.key, (about) => about && { ...about, imports: [made, ...about.imports.filter((one) => one.id !== made.id)] });
            setOpen(made.id, true);
        }
        void refetch();
    };
    const remove = async (one: Import) => {
        try {
            await api.delete(`/imports/${one.id}`);
            if (open === one.id) setOpen(null);
        } catch (error) {
            toast.error(why(error));
        }
        void refetch();
    };
    const others = data?.imports.filter((one) => one !== shown) ?? [];

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir}>
                <PageHeading title={t('title')} description={t('about')} />
            </div>
            {isPending || silent ? (
                <div className='impo-loading'>
                    <Spinner />
                </div>
            ) : !data ? (
                <Card className='impo-broken'>
                    <div className='impo-foot'>
                        <p>{why(error)}</p>
                        <Button onClick={() => void refetch()}>{t('again')}</Button>
                    </div>
                </Card>
            ) : (
                <div className='impo-page' dir={dir}>
                    {shown ? <Running key={shown.id} one={shown} about={data} onChanged={changed} onClose={() => setOpen(null)} /> : <Wizard about={data} onStarted={changed} onChanged={() => void refetch()} />}
                    {others.length > 0 && (
                        <section className='impo-history'>
                            <h2 className='impo-heading'>{t('history')}</h2>
                            <ul className='impo-list'>
                                {others.map((one) => (
                                    <li key={one.id}>
                                        <button type='button' className='impo-row' disabled={Boolean(running)} onClick={() => (setOpen(one.id), window.scrollTo({ top: 0 }))}>
                                            <span className='impo-row-name'>
                                                <span className='impo-dot' data-state={one.status} aria-hidden />
                                                <bdi dir='ltr'>{exactly(one.source) || one.label}</bdi>
                                            </span>
                                            <span className='impo-row-more'>
                                                {t(one.trial ? 'compared' : `state_${one.status}`)}, <bdi>{day(one.at, locale)}</bdi>, <bdi>{one.by}</bdi>
                                            </span>
                                        </button>
                                        <button type='button' className='impo-plain' aria-label={t('remove', { name: one.label })} title={t('remove', { name: one.label })} onClick={() => void remove(one)}>
                                            <Icon icon={X} />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                </div>
            )}
        </ServerContentBlock>
    );
}
