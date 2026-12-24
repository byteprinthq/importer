import { http, httpErrorToHuman, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useMemo } from 'react';

export type Kind = 'panel' | 'sftp' | 'ftp' | 'archive' | 'git';
export type Replace = 'always' | 'never' | 'newer';

/** What the panel tells about a source. Never a password. */
export interface SourceShown {
    kind: Exclude<Kind, 'panel'>;
    host?: string;
    port?: number;
    user?: string;
    tls?: string;
    address?: string;
    branch?: string;
    has_secret: boolean;
}
/** What is sent. */
export interface Source {
    kind: Exclude<Kind, 'panel'>;
    host?: string;
    port?: number;
    user?: string;
    password?: string;
    key?: string;
    passphrase?: string;
    tls?: string;
    address?: string;
    branch?: string;
}
export interface Place {
    id: number;
    name: string;
    source: SourceShown;
}
export interface Compared {
    files: number;
    bytes: number;
    same: number;
    missing: number;
    missing_bytes: number;
    different: number;
    newer_here: number;
    newer_there: number;
    other_size: number;
    time_unknown?: number;
    left_out: number;
    differ: [string, string][];
}
export interface Sums {
    files?: number;
    bytes?: number;
    same?: number;
    kept?: number;
    left_out?: number;
    failed?: number;
    problems?: [string, string][];
}
export interface Import {
    id: string;
    kind: Kind;
    label: string;
    status: 'running' | 'done' | 'partial' | 'failed' | 'stopped';
    step: 'slot' | 'look' | 'off' | 'copy' | 'empty' | 'fetch' | 'own' | 'unpack' | 'check';
    stopping: boolean;
    trial: boolean;
    plan: { replace: Replace; empty: boolean; copy: boolean; stop: boolean; to: string; apart?: string[]; parts: { folder: string; names: string[]; to: string }[] };
    state: {
        done?: number;
        total?: number;
        files?: number;
        total_files?: number;
        now?: string;
        rate?: number | null;
        waits?: 'node' | 'program' | 'backup' | 'silent' | null;
        copied?: boolean;
        emptied?: boolean;
        by_wings?: boolean;
        looked?: Compared;
        checked?: Compared;
        sums?: Sums;
        /** How many files should be here and are not, or not whole. */
        lacks: number;
        /** Names that came after the person said yes to emptying. */
        stayed?: string[];
        unchecked?: boolean;
        settled?: boolean;
    };
    problem: { code: string; text: string } | null;
    by: string;
    mine: boolean;
    ready: boolean;
    source: SourceShown;
    from_panel: boolean;
    at: string;
    ended: string | null;
}
export interface About {
    ready: boolean;
    why: string | null;
    kinds: Kind[];
    /** Set by the plan of the server. 0: no limit. */
    limits: { bytes: number; daily: number; used: number };
    open_ftp: boolean;
    keep_hours: number;
    may: { stop: boolean; empty: boolean; copy: boolean; settings: boolean; variables: boolean };
    backups: { kept: number; most: number };
    can_keep: boolean;
    places: Place[];
    imports: Import[];
}
export interface Item {
    name: string;
    kind: 'folder' | 'file' | 'other';
    size: number;
    modified: number | null;
}
export interface Seen {
    label: string;
    items?: Item[];
    more?: boolean;
    format?: string;
    size?: number | null;
    main?: string;
    branches?: string[];
    tags?: string[];
}
export interface PanelServer {
    id: string;
    name: string;
    node: string;
}
export interface PanelDetails {
    panel: string;
    id: string;
    name: string;
    host: string;
    port: number;
    user: string;
    variables: number;
    databases: { name: string }[];
}
export interface Change {
    file: string;
    line: number;
    now: string;
    want: string;
    why: 'port' | 'bound' | 'address';
}
export interface After {
    settings: Change[] | null;
    start: { env: string; name: string; now: string; files: string[] } | null;
    variables: { env: string; name: string; here: string; there: string; secret: boolean; fits: boolean }[];
    databases: { name: string; user: string; host: string; port: number }[];
}
/** The key of the other machine, which the person has to confirm. */
export interface Unknown {
    key: string;
    before: string | null;
    ssh: boolean;
}

/** Another machine may take most of a minute to answer. */
const patient = { timeout: 70_000 };

export function useApi() {
    const { uuid } = useCurrentServerRequired().attributes;
    return useMemo(() => {
        const base = `/api/client/servers/${uuid}/extensions/importer`;
        const post = async <T>(path: string, body: object) => (await http.post<T>(base + path, body, patient)).data;
        return {
            uuid,
            key: ['importer', uuid] as const,
            get: async <T>(path: string) => (await http.get<T>(base + path, patient)).data,
            post,
            delete: async (path: string) => void (await http.delete(base + path, patient)),
        };
    }, [uuid]);
}

interface Refusal {
    message?: unknown;
    code?: unknown;
    errors?: Record<string, unknown> | { meta?: unknown }[];
}
const refusal = (error: unknown) => (error as { response?: { data?: Refusal } } | null)?.response?.data;

/** Laravel puts a plain refusal in `message`, the panel in `errors`; both are for people. */
export function why(error: unknown): string {
    const message = refusal(error)?.message;
    return typeof message === 'string' && message ? message : httpErrorToHuman(error);
}
export const codeOf = (error: unknown) => String(refusal(error)?.code ?? '');
export function unknownOf(error: unknown): Unknown | null {
    const data = refusal(error);
    return data?.code === 'confirm' ? (data as unknown as Unknown) : null;
}
