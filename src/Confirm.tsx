import { Button, Checkbox, Dialog } from '@pterodactyl/sdk';
import { useState } from 'react';
import type { Unknown } from './api';
import { useWords } from './words';

/** The first time: compare and confirm. Another key than last time: a warning, and going on takes a deliberate step. */
export function Confirm({ unknown, host, busy, onYes, onClose }: { unknown: Unknown; host: string; busy: boolean; onYes: (key: string, changed: boolean) => void; onClose: () => void }) {
    const { t, dir } = useWords();
    const [sure, setSure] = useState(false);
    const changed = unknown.before !== null;
    return (
        <Dialog open onClose={onClose} title={t(changed ? 'key_changed' : 'key_new')}>
            <div className='impo-confirm impo-stack' dir={dir}>
                <p>{t(changed ? 'key_changed_about' : unknown.ssh ? 'key_new_about' : 'cert_new_about', { host })}</p>
                {changed && (
                    <div>
                        <p className='impo-label'>{t('key_before')}</p>
                        <code className='impo-key'>{unknown.before}</code>
                    </div>
                )}
                <div>
                    <p className='impo-label'>{t(changed ? 'key_now' : 'key_shown')}</p>
                    <code className='impo-key'>{unknown.key}</code>
                </div>
                {changed && (
                    <label className='impo-check'>
                        <Checkbox checked={sure} onChange={setSure} />
                        {t('key_sure')}
                    </label>
                )}
            </div>
            <Dialog.Footer>
                <Button color='grey' isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button color={changed ? 'red' : undefined} disabled={changed && !sure} isLoading={busy} onClick={() => onYes(unknown.key, changed)}>
                    {t(changed ? 'key_use' : 'key_yes')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
