import { bytesToString, Icon, Input, Label } from '@pterodactyl/sdk';
import { Eye, EyeOff } from 'lucide-react';
import { useId, useState, type ComponentProps, type KeyboardEvent, type ReactNode } from 'react';
import type { SourceShown } from './api';
import { apart } from './texts';
import { useWords } from './words';

export const size = (bytes: number): string => apart(bytesToString(bytes));

/** Two places on one host are told apart by the user and the port. */
export const exactly = (source: SourceShown): string => (source.host ? `${source.user ? `${source.user}@` : ''}${source.host}:${source.port ?? ''}` : `${(source.address ?? '').replace(/^https:\/\//, '')}${source.branch ? ` (${source.branch})` : ''}`);

/** A label, its field and one line of help. */
export function Field({ label, help, wrong, children }: { label: string; help?: ReactNode; wrong?: string | null; children: (id: string, about: string | undefined) => ReactNode }) {
    const id = useId();
    const about = help || wrong ? `${id}-help` : undefined;
    return (
        <div className='impo-field'>
            <Label htmlFor={id}>{label}</Label>
            {children(id, about)}
            {about && (
                <p id={about} className={wrong ? 'impo-help impo-wrong' : 'impo-help'}>
                    {wrong ?? help}
                </p>
            )}
        </div>
    );
}

/** A password that exists already somewhere else: it can be looked at, but not made up like in the panel's own field. */
export function Secret({ onValueChange, ...rest }: Omit<ComponentProps<typeof Input>, 'type' | 'onChange'> & { onValueChange: (value: string) => void }) {
    const { t } = useWords();
    const [open, setOpen] = useState(false);
    return (
        <div className='impo-secret'>
            <Input {...rest} type={open ? 'text' : 'password'} onChange={(event) => onValueChange(event.target.value)} />
            <button type='button' className='impo-plain' aria-label={t(open ? 'hide' : 'show')} title={t(open ? 'hide' : 'show')} onClick={() => setOpen(!open)}>
                <Icon icon={open ? EyeOff : Eye} />
            </button>
        </div>
    );
}

export interface Option<T extends string> {
    value: T;
    name: string;
    help?: string;
    off?: boolean;
}
/** A few choices, one below the other. What is chosen has an edge in the accent colour. */
export function Choices<T extends string>({ label, value, options, onChange }: { label: string; value: T; options: Option<T>[]; onChange: (value: T) => void }) {
    const id = useId();
    const move = (event: KeyboardEvent<HTMLDivElement>) => {
        const step = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[event.key];
        const open = options.filter((one) => !one.off);
        if (!step || !open.length) return;
        event.preventDefault();
        const next = open[(open.findIndex((one) => one.value === value) + step + open.length) % open.length];
        if (!next) return;
        onChange(next.value);
        event.currentTarget.querySelector<HTMLElement>(`[data-value="${next.value}"]`)?.focus();
    };
    return (
        <div className='impo-field'>
            <p id={id} className='impo-label'>
                {label}
            </p>
            <div className='impo-choices' role='radiogroup' aria-labelledby={id} onKeyDown={move}>
                {options.map((one) => (
                    <button key={one.value} type='button' role='radio' aria-checked={one.value === value} tabIndex={one.value === value ? 0 : -1} data-value={one.value} disabled={one.off} className='impo-choice' onClick={() => onChange(one.value)}>
                        <span className='impo-choice-name'>{one.name}</span>
                        {one.help && <span className='impo-help'>{one.help}</span>}
                    </button>
                ))}
            </div>
        </div>
    );
}

export const Fact = ({ name, children }: { name: string; children: ReactNode }) => (
    <div className='impo-fact'>
        <dt>{name}</dt>
        <dd>{children}</dd>
    </div>
);
