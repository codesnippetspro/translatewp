import { resolveOverviewAction, type OverviewActionInput, type OverviewLanguageStatus } from '@/apps/admin/components/Dashboard/overviewAction';

const lang = (locale: string, overrides: Partial<OverviewLanguageStatus> = {}): OverviewLanguageStatus => ({
    locale,
    ready: 0,
    readyTotal: 0,
    readyComplete: false,
    total: 0,
    dead: 0,
    repairing: 0,
    retranslating: 0,
    heldReasons: [],
    ...overrides,
});

const base: OverviewActionInput = {
    connected: true,
    connectionStatus: 'connected',
    addressChanged: false,
    statusFailed: false,
    quotaPaused: false,
    scheduledTasksLate: false,
    hasTargetLanguage: true,
    readPages: 10,
    changedPages: 0,
    staleCount: 0,
    firstPassDone: true,
    languages: [lang('de', { total: 10, readyTotal: 10, ready: 10, readyComplete: true })],
};

const complete = (locale: string): OverviewLanguageStatus => lang(locale, { total: 10, readyTotal: 10, ready: 10, readyComplete: true });

describe('resolveOverviewAction, one next action per state', () =>
{
    it('defers to the connection surfaces when not paired', () =>
    {
        expect(resolveOverviewAction({ ...base, connected: false }).kind).toBe('connection');
    });

    it('defers to the connection surfaces when the pairing is invalidated', () =>
    {
        expect(resolveOverviewAction({ ...base, connectionStatus: 'invalidated' }).kind).toBe('connection');
    });

    it('defers to the connection surfaces when the address changed', () =>
    {
        expect(resolveOverviewAction({ ...base, addressChanged: true }).kind).toBe('connection');
    });

    it('offers Add a language when no target language is set', () =>
    {
        expect(resolveOverviewAction({ ...base, hasTargetLanguage: false, readPages: 0, languages: [] }).kind).toBe('addLanguage');
    });

    it('offers Read my site when languages are set but nothing was read', () =>
    {
        expect(resolveOverviewAction({ ...base, readPages: 0, languages: [lang('de')] }).kind).toBe('read');
    });

    it('shows the first pass only until it has completed once', () =>
    {
        const inFlight = lang('de', { total: 10, readyTotal: 10, ready: 3, readyComplete: false });
        expect(resolveOverviewAction({ ...base, firstPassDone: false, languages: [inFlight] }).kind).toBe('readiness');
        expect(resolveOverviewAction({ ...base, firstPassDone: true, languages: [inFlight] })).toEqual({ kind: 'translating', count: 7 });
    });

    it('only announces background translation after setup and behind pauses, provider waits and repairs', () =>
    {
        const input = {
            ...base,
            fill: { running: true, rows: [{ ready: 4, total: 33 }] },
            languages: [lang('de', { total: 10, readyTotal: 10, ready: 4 })],
        };
        expect(resolveOverviewAction(input).kind).toBe('fillingSite');
        expect(resolveOverviewAction({ ...input, firstPassDone: false }).kind).toBe('readiness');
        expect(resolveOverviewAction({ ...input, quotaPaused: true }).kind).toBe('quota');
        expect(resolveOverviewAction({ ...input, hourlyPaused: true }).kind).toBe('hourlyPause');
        expect(resolveOverviewAction({ ...input, languages: [lang('de', { heldReasons: ['byok_invalid_key'] })] }).kind).toBe('providerWait');
        expect(resolveOverviewAction({ ...input, languages: [lang('de', { repairing: 2 })] }).kind).toBe('repairing');
        expect(resolveOverviewAction({ ...input, languages: [lang('de', { retranslating: 1 })] }).kind).toBe('retranslating');
        expect(resolveOverviewAction({ ...input, fill: { ...input.fill, running: false }, languages: [complete('de')] }).kind).toBe('preview');
    });

    it('names a repair while cold pages are pushed again', () =>
    {
        const action = resolveOverviewAction({ ...base, languages: [lang('de', { total: 10, readyTotal: 10, ready: 8, repairing: 2 })] });
        expect(action).toEqual({ kind: 'repairing', count: 2 });
    });

    it('names a retranslation after a change, with the languages it touches', () =>
    {
        const action = resolveOverviewAction({ ...base, languages: [
            lang('de', { total: 10, readyTotal: 10, ready: 4, retranslating: 6 }),
            lang('it', { total: 10, readyTotal: 10, ready: 10, readyComplete: true }),
        ] });
        expect(action).toEqual({ kind: 'retranslating', locales: ['de'], done: 4, total: 10 });
    });

    it('reports pages that could not be delivered, with a retry, once nothing is in flight', () =>
    {
        const action = resolveOverviewAction({ ...base, languages: [lang('de', { total: 10, readyTotal: 10, ready: 8, dead: 2, readyComplete: true })] });
        expect(action).toEqual({ kind: 'failed', count: 2 });
    });

    it('keeps a dead page from holding the first pass open', () =>
    {
        const action = resolveOverviewAction({ ...base, firstPassDone: false, languages: [lang('de', { total: 10, readyTotal: 10, ready: 9, dead: 1, readyComplete: true })] });
        expect(action.kind).toBe('failed');
    });

    it('offers Translate a new language that has pages read but no rows yet', () =>
    {
        const action = resolveOverviewAction({ ...base, languages: [complete('de'), lang('it', { total: 0 })] });
        expect(action).toEqual({ kind: 'translateLanguage', locale: 'it' });
    });

    it('offers Re-read changed pages with a count', () =>
    {
        const action = resolveOverviewAction({ ...base, changedPages: 4 });
        expect(action).toEqual({ kind: 'rereadChanged', count: 4 });
    });

    it('offers Retranslate stale pages with a count', () =>
    {
        const action = resolveOverviewAction({ ...base, staleCount: 7 });
        expect(action).toEqual({ kind: 'retranslateStale', count: 7 });
    });

    it('points to a Lexicon refresh waiting for confirmation, after stale pages', () =>
    {
        const sentence = 'This change affects 3 texts on 2 pages in 1 language.';
        expect(resolveOverviewAction({ ...base, lexiconRefresh: sentence })).toEqual({ kind: 'lexiconRefresh', sentence });
        expect(resolveOverviewAction({ ...base, staleCount: 7, lexiconRefresh: sentence })).toEqual({ kind: 'retranslateStale', count: 7 });
    });

    it('offers Run sync now when scheduled tasks are late and content is otherwise settled', () =>
    {
        expect(resolveOverviewAction({ ...base, scheduledTasksLate: true }).kind).toBe('sync');
    });

    it('offers Preview when everything is read and translated with nothing changed', () =>
    {
        const action = resolveOverviewAction({ ...base, languages: [complete('de'), complete('it')] });
        expect(action).toEqual({ kind: 'preview', locales: ['de', 'it'] });
    });

    it('raises the allowance and hides read or retranslate while quota is paused', () =>
    {
        expect(resolveOverviewAction({ ...base, quotaPaused: true, changedPages: 5, staleCount: 5 }).kind).toBe('quota');
    });

    it('shows the hourly pause, with no allowance action, and hides read or retranslate while it lasts', () =>
    {
        expect(resolveOverviewAction({ ...base, hourlyPaused: true, changedPages: 5, staleCount: 5 }).kind).toBe('hourlyPause');
        expect(resolveOverviewAction({ ...base, hourlyPaused: false, quotaPaused: false }).kind).not.toBe('hourlyPause');
        expect(resolveOverviewAction({ ...base, quotaPaused: true, hourlyPaused: false }).kind).toBe('quota');
    });

    it('says which languages wait for the site own AI provider, before any progress', () =>
    {
        const languages = [
            lang('de', { total: 10, readyTotal: 10, ready: 2, heldReasons: ['byok_invalid_key'], repairing: 1 }),
            complete('fr'),
            lang('it', { total: 10, readyTotal: 10, ready: 2, heldReasons: ['byok_invalid_key'] }),
        ];
        expect(resolveOverviewAction({ ...base, languages, staleCount: 4 })).toEqual({ kind: 'providerWait', waits: [{ reason: 'byok_invalid_key', locales: ['de', 'it'] }] });
        expect(resolveOverviewAction({ ...base, hourlyPaused: true, languages }).kind).toBe('hourlyPause');
        expect(resolveOverviewAction({ ...base, languages: [complete('de')] }).kind).not.toBe('providerWait');
    });

    it('keeps each language with its own provider reasons', () =>
    {
        const languages = [
            lang('de', { total: 10, readyTotal: 10, heldReasons: ['byok_invalid_key'] }),
            lang('fr', { total: 10, readyTotal: 10, heldReasons: ['byok_model_unavailable'] }),
            lang('it', { total: 10, readyTotal: 10, heldReasons: ['byok_invalid_key', 'byok_model_unavailable'] }),
        ];
        expect(resolveOverviewAction({ ...base, languages })).toEqual({ kind: 'providerWait', waits: [
            { reason: 'byok_invalid_key', locales: ['de', 'it'] },
            { reason: 'byok_model_unavailable', locales: ['fr', 'it'] },
        ] });
        expect(resolveOverviewAction({ ...base, languages: [lang('de', { total: 10, readyTotal: 10, heldReasons: ['busy', 'site_budget'] })] }).kind).not.toBe('providerWait');
    });

    it('a rate limit on the own key waits until the earliest end, naming the provider only when the languages share one', () =>
    {
        const limited = (locale: string, until: number, provider: string) => lang(locale, { total: 10, readyTotal: 10, heldReasons: ['byok_rate_limited'], keyWait: { until, provider } });
        expect(resolveOverviewAction({ ...base, languages: [limited('de', 2000, 'openai'), limited('it', 1500, 'openai')] })).toEqual({ kind: 'providerWait', waits: [
            { reason: 'byok_rate_limited', locales: ['de', 'it'], until: 1500, provider: 'openai' },
        ] });
        expect(resolveOverviewAction({ ...base, languages: [limited('de', 2000, 'openai'), limited('it', 1500, 'anthropic')] })).toEqual({ kind: 'providerWait', waits: [
            { reason: 'byok_rate_limited', locales: ['de', 'it'], until: 1500, provider: '' },
        ] });
    });

    it('the daily limit on the own key is a wait for the provider too', () =>
    {
        expect(resolveOverviewAction({ ...base, languages: [lang('de', { total: 10, readyTotal: 10, heldReasons: ['byok_daily_limit'] })] })).toEqual({ kind: 'providerWait', waits: [
            { reason: 'byok_daily_limit', locales: ['de'] },
        ] });
    });

    it('offers Try again when the status failed to load', () =>
    {
        expect(resolveOverviewAction({ ...base, statusFailed: true, changedPages: 5 }).kind).toBe('retry');
    });

    it('reads before it worries about late scheduled tasks', () =>
    {
        expect(resolveOverviewAction({ ...base, readPages: 0, scheduledTasksLate: true, languages: [lang('de')] }).kind).toBe('read');
    });
});
