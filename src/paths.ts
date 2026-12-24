/** Paths on the other side: '' is where the sign-in leads, '/' the root of the machine. */
export const join = (folder: string, name: string) => (folder === '' || folder.endsWith('/') ? folder + name : `${folder}/${name}`);
export const clean = (path: string) => {
    const root = path.trim().startsWith('/') ? '/' : '';
    const steps: string[] = [];
    for (const step of path.trim().split('/')) {
        if (step === '..') steps.pop();
        else if (step && step !== '.') steps.push(step);
    }
    return root + steps.join('/');
};
export const crumbs = (folder: string) => {
    const root = folder.startsWith('/') ? '/' : '';
    const steps = folder.split('/').filter(Boolean);
    return steps.map((name, at) => ({ name, folder: root + steps.slice(0, at + 1).join('/') }));
};

/** What is ticked: folder => names in it. */
export type Ticks = Record<string, string[]>;

/** A folder that is ticked brings everything below it. */
export const isInside = (ticks: Ticks, folder: string) => {
    const all = crumbs(folder);
    return all.some(({ name }, at) => ticks[at === 0 ? (folder.startsWith('/') ? '/' : '') : (all[at - 1]?.folder ?? '')]?.includes(name));
};
export const toggle = (ticks: Ticks, folder: string, name: string): Ticks => {
    const names = ticks[folder] ?? [];
    const next = names.includes(name) ? names.filter((one) => one !== name) : [...names, name];
    const path = join(folder, name);
    // What was ticked below it is now part of it.
    const rest = Object.fromEntries(Object.entries(ticks).filter(([one]) => one !== folder && !(next.includes(name) && (one === path || one.startsWith(`${path}/`)))));
    return next.length ? { ...rest, [folder]: next } : rest;
};
export const count = (ticks: Ticks) => Object.values(ticks).reduce((sum, names) => sum + names.length, 0);
