import { dateI18n, getSettings } from '@wordpress/date';
import { addFilter, removeFilter } from '@wordpress/hooks';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const mockDriver = {
    fetchIndexStatus: jest.fn(),
    runReadSite: jest.fn(),
    startTranslation: jest.fn(),
    syncNow: jest.fn(),
    rereadChanged: jest.fn(),
    runExtractionLoop: jest.fn(),
    retryFailed: jest.fn(),
};
const mockApi = {
    getConnectStatus: jest.fn(),
    getStaleTranslations: jest.fn(),
    getJobEvents: jest.fn(),
    getRetranslationEstimate: jest.fn(),
    applyLexiconNow: jest.fn(),
    applyLocalizerNow: jest.fn(),
    getLexiconRefresh: jest.fn(),
};

const defaultLanguages = [
    { locale: 'en-us', slug: 'en', active: true, default: true },
    { locale: 'de', slug: 'de', active: true, default: false },
];
let mockLanguages = defaultLanguages;

jest.mock('@/shared/hooks/useTranslationReadiness', () => ({ useTranslationReadiness: () => undefined }));
jest.mock('@/apps/admin/stores/settingsStore', () => ({
    useAdminSettingsStore: (selector: (state: unknown) => unknown) => selector({
        settings: { 'languages.list': mockLanguages },
    }),
}));
jest.mock('@/apps/admin/components/Translations/Indexing/extractionDriver', () => ({
    fetchIndexStatus: (...args: unknown[]) => mockDriver.fetchIndexStatus(...args),
    runReadSite: (...args: unknown[]) => mockDriver.runReadSite(...args),
    startTranslation: (...args: unknown[]) => mockDriver.startTranslation(...args),
    syncNow: (...args: unknown[]) => mockDriver.syncNow(...args),
    rereadChanged: (...args: unknown[]) => mockDriver.rereadChanged(...args),
    runExtractionLoop: (...args: unknown[]) => mockDriver.runExtractionLoop(...args),
    retryFailed: (...args: unknown[]) => mockDriver.retryFailed(...args),
}));
jest.mock('@/shared/api/quota', () => ({ getQuota: () => Promise.resolve({ percentAvailable: 60 }) }));
jest.mock('@/shared/api/connect', () => ({ getConnectStatus: (...args: unknown[]) => mockApi.getConnectStatus(...args) }));
jest.mock('@/shared/api/admin', () => ({
    getStaleTranslations: (...args: unknown[]) => mockApi.getStaleTranslations(...args),
    getJobEvents: (...args: unknown[]) => mockApi.getJobEvents(...args),
    getRetranslationEstimate: (...args: unknown[]) => mockApi.getRetranslationEstimate(...args),
    applyLexiconNow: (...args: unknown[]) => mockApi.applyLexiconNow(...args),
    applyLocalizerNow: (...args: unknown[]) => mockApi.applyLocalizerNow(...args),
    getLexiconRefresh: (...args: unknown[]) => mockApi.getLexiconRefresh(...args),
}));

import { OverviewNextAction } from '@/apps/admin/components/Dashboard/OverviewNextAction';

const status = (overrides: Record<string, unknown>) => ({
    firstPassDone: false,
    languages: {},
    read: { pages: 0, pending: 0, failed: 0, segments: 0 },
    changedPages: 0,
    scheduledTasksLate: false,
    drainScheduled: false,
    lastRun: null,
    failed: [],
    pins: [],
    ...overrides,
});

const render = async (): Promise<HTMLElement> =>
{
    const container = document.createElement('div');
    document.body.appendChild(container);
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () =>
    {
        createRoot(container).render(
            <QueryClientProvider client={queryClient}>
                <OverviewNextAction />
            </QueryClientProvider>
        );
    });
    await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });
    return container;
};

describe('the Overview next action, resolved and rendered', () =>
{
    beforeEach(() =>
    {
        (window as { TranslateWP?: unknown }).TranslateWP = { context: { home_url: 'https://example.com/' } };
        mockApi.getConnectStatus.mockResolvedValue({ connected: true, connectionStatus: 'connected', addressChange: null });
        mockApi.getStaleTranslations.mockResolvedValue({ lexicon: {}, localizer: {} });
        mockApi.getJobEvents.mockResolvedValue({ events: [] });
        mockApi.getLexiconRefresh.mockResolvedValue({ engine: false, plan: null, run: null });
    });

    afterEach(() =>
    {
        document.body.innerHTML = '';
        mockLanguages = defaultLanguages;
        jest.clearAllMocks();
    });

    it('runs the read from the Overview when nothing was read', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(status({ read: { pages: 0, pending: 0, failed: 0, segments: 0 } }));
        mockDriver.runReadSite.mockResolvedValue({ processed: 0, failed: 0 });
        mockDriver.startTranslation.mockResolvedValue({ queued: 0, status: status({}) });
        const container = await render();

        const button = Array.from(container.querySelectorAll('button')).find((element) => element.textContent === 'Read my site') ?? null;
        expect(button).not.toBeNull();
        await act(async () =>
        {
            button?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
        expect(mockDriver.runReadSite).toHaveBeenCalledTimes(1);
    });

    it('says the hourly pause lifts by itself and offers no allowance link while the latest event is an hourly block', async () =>
    {
        (window as { translatewpPro?: unknown }).translatewpPro = { upgradeUrl: 'https://portal.example/upgrade' };
        mockApi.getJobEvents.mockResolvedValue({ events: [{ id: '1', siteId: 's', accountId: 'a', kind: 'rate_limit_block', occurredAt: '2026-09-14T12:00:00.000Z' }] });
        mockDriver.fetchIndexStatus.mockResolvedValue(status({ read: { pages: 4, pending: 0, failed: 0, segments: 10 } }));
        const container = await render();

        expect(container.textContent).toContain('Paused until the hourly limit resets');
        expect(container.textContent).not.toContain('Raise the allowance');
        expect(container.querySelector('a[href="https://portal.example/upgrade"]')).toBeNull();
        delete (window as { translatewpPro?: unknown }).translatewpPro;
    });

    it('keeps the allowance link while the latest event is a quota block', async () =>
    {
        (window as { translatewpPro?: unknown }).translatewpPro = { upgradeUrl: 'https://portal.example/upgrade' };
        mockApi.getJobEvents.mockResolvedValue({ events: [{ id: '1', siteId: 's', accountId: 'a', kind: 'quota_block', occurredAt: '2026-09-14T12:00:00.000Z' }] });
        mockDriver.fetchIndexStatus.mockResolvedValue(status({ read: { pages: 4, pending: 0, failed: 0, segments: 10 } }));
        const container = await render();

        expect(container.textContent).toContain('Raise the allowance');
        expect(container.textContent).not.toContain('hourly limit');
        delete (window as { translatewpPro?: unknown }).translatewpPro;
    });

    it('marks a language ready on the Overview once any one of its pages is ready', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            read: { pages: 3, pending: 0, failed: 0, segments: 12 },
            languages: { de: { ready: 1, readyTotal: 3, readyComplete: false, total: 3, done: 1, dead: 0, pending_extract: 0, pending_push: 0, complete: false, reported: false } },
        }));
        const container = await render();

        const spans = Array.from(container.querySelectorAll('span'));
        expect(spans.some((element) => element.textContent === 'German')).toBe(true);
        expect(spans.some((element) => element.textContent === 'German…')).toBe(false);
    });

    const row = (overrides: Record<string, unknown>) => ({ ready: 0, readyTotal: 10, readyComplete: false, total: 10, done: 0, dead: 0, pending_extract: 0, pending_push: 0, repairing: 0, retranslating: 0, confirming: 0, translated: 0, complete: false, reported: false, ...overrides });
    const textOf = (container: HTMLElement) => container.textContent ?? '';

    it('says what is happening after the first pass instead of a first pass that never ends', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 7, pending_push: 3 }) },
        }));
        const container = await render();
        expect(textOf(container)).not.toContain('first pass');
        expect(textOf(container)).toContain('Updating translations after your changes (3 left).');
        expect(textOf(container)).not.toContain('rest of your site');
    });

    it('shows the published total before more pages have been read and links to the pending pages', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 4 },
            languages: { de: row({ total: 4, ready: 4, readyTotal: 4, readyComplete: true }) },
            fill: { pages: 33, running: true, ready: { de: 3, it: 2, es: 2 } },
        }));
        const container = await render();
        expect(textOf(container)).toContain('Your main pages are ready. Translating the rest of your site in the background.');
        expect(textOf(container)).toContain('7 of 99 page translations are ready. You can leave this page.');
        expect(container.querySelector('[data-filling-site] a')?.textContent).toBe('See what is left');
        expect(container.querySelector('[data-filling-site] a')?.getAttribute('href')).toContain('pending-pages');
    });

    it.each([
        { running: true, ready: 32, text: '98 of 99 page translations are ready. You can leave this page.' },
        { running: false, ready: 33, text: 'Preview in' },
        { running: true, ready: 33, text: 'Preview in' },
        { running: false, ready: 30, text: 'Updating translations after your changes (3 left).' },
    ])('selects the activity for $ready ready in the last language, running: $running', async ({ running, ready, text }) =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 34 },
            languages: { de: row({ total: 34, ready: ready === 33 ? 34 : 33, readyTotal: 34, readyComplete: ready === 33 }) },
            fill: { pages: 33, running, ready: { de: ready, it: 33, es: 33 } },
        }));
        const container = await render();
        expect(textOf(container)).toContain(text);
        if (!running || ready === 33) expect(textOf(container)).not.toContain('rest of your site');
        if (ready === 33) expect(textOf(container)).not.toContain('Updating translations');
    });

    it('says the own key is rate limited, by the provider\'s name when Pro gives it, and when translation continues', async () =>
    {
        const until = Math.floor(Date.now() / 1000) + 600;
        const time = dateI18n(getSettings().formats.time, until * 1000);
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 7, pending_push: 0, waiting_push: 3, held_reasons: { byok_rate_limited: 3 }, key_wait: { until, provider: 'openai' } }) },
        }));
        addFilter('translatewp.slot.providerLabel', 'test/provider-label', (label: string, provider: string) => (provider === 'openai' ? 'OpenAI' : label));
        let container = await render();
        expect(textOf(container)).toContain('Translation into German waits for your AI provider.');
        expect(textOf(container)).toContain(`Your OpenAI key is rate limited. Translation continues at ${time}.`);
        removeFilter('translatewp.slot.providerLabel', 'test/provider-label');
        document.body.innerHTML = '';

        container = await render();
        expect(textOf(container)).toContain(`Your AI provider key is rate limited. Translation continues at ${time}.`);
        document.body.innerHTML = '';
    });

    it('says the own AI provider holds a language back, why, and where to fix it', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 7, pending_push: 0, waiting_push: 3, held_reasons: { byok_invalid_key: 3 } }) },
        }));
        let container = await render();
        expect(textOf(container)).toContain('Translation into German waits for your AI provider.');
        expect(textOf(container)).toContain('Your provider rejected the API key. Check the key; the waiting pages continue on their own.');
        expect(textOf(container)).not.toContain('Updating translations after your changes');
        expect(Array.from(container.querySelectorAll('a')).some((link) => link.textContent === 'Open AI models' && (link.getAttribute('href') ?? '').includes('ai-model'))).toBe(true);
        document.body.innerHTML = '';

        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 7, pending_push: 0, waiting_push: 3, held_reasons: { byok_model_unavailable: 3 } }) },
        }));
        container = await render();
        expect(textOf(container)).toContain('The provider does not offer this model to your key. Pick another model.');
        document.body.innerHTML = '';

        mockLanguages = [...defaultLanguages, { locale: 'fr', slug: 'fr', active: true, default: false }, { locale: 'it', slug: 'it', active: true, default: false }];
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: {
                de: row({ ready: 7, pending_push: 0, waiting_push: 3, held_reasons: { byok_invalid_key: 3 } }),
                fr: row({ ready: 7, pending_push: 0, waiting_push: 3, held_reasons: { byok_model_unavailable: 3 } }),
                it: row({ ready: 7, pending_push: 0, waiting_push: 4, held_reasons: { byok_invalid_key: 2, byok_model_unavailable: 2 } }),
            },
        }));
        container = await render();
        const statusBox = container.querySelector('[role="status"]');
        const parts = Array.from(statusBox?.children ?? []).map(child => child.textContent ?? '');
        expect(parts).toContain('Translation into German, Italian waits for your AI provider.Your provider rejected the API key. Check the key; the waiting pages continue on their own.');
        expect(parts).toContain('Translation into French, Italian waits for your AI provider.The provider does not offer this model to your key. Pick another model.');
        expect(textOf(container)).not.toContain('German, French');
        document.body.innerHTML = '';
        mockLanguages = defaultLanguages;

        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 7, pending_push: 0, waiting_push: 3, held_reasons: { busy: 3 } }) },
        }));
        container = await render();
        expect(textOf(container)).not.toContain('waits for your AI provider');
    });

    it('names a repair and a retranslation after a change', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 8, pending_push: 2, repairing: 2 }) },
        }));
        let container = await render();
        expect(textOf(container)).toContain('Repairing 2 page translations');
        document.body.innerHTML = '';

        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 4, pending_push: 6, retranslating: 6 }) },
        }));
        container = await render();
        expect(textOf(container)).toContain('Applying your change to German: 4 of 10 page translations');
        document.body.innerHTML = '';

        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: Object.fromEntries(['de', 'fr', 'it', 'es'].map(locale => [locale, row({ ready: 5, pending_push: 5, retranslating: 5 })])),
        }));
        mockLanguages = [{ locale: 'en-us', slug: 'en', active: true, default: true }, ...['de', 'fr', 'it', 'es'].map(locale => ({ locale, slug: locale, active: true, default: false }))];
        container = await render();
        expect(textOf(container)).toContain('Applying your change to German, French, Italian and 1 more: 20 of 40 page translations');
    });

    const linkTo = (container: HTMLElement, hash: string) =>
        Array.from(container.querySelectorAll('a')).find(link => (link.getAttribute('href') ?? '').endsWith(hash));

    it('while page translations are still pending, links to those pages on the Indexing tab', async () =>
    {
        const states = [
            { read: { pages: 3, pending: 0, failed: 0, segments: 12 }, languages: { de: row({ ready: 2, readyTotal: 3, total: 3 }) } },
            { firstPassDone: true, read: { pages: 10, pending: 0, failed: 0, segments: 40 }, languages: { de: row({ ready: 8, pending_push: 2, repairing: 2 }) } },
            { firstPassDone: true, read: { pages: 10, pending: 0, failed: 0, segments: 40 }, languages: { de: row({ ready: 4, pending_push: 6, retranslating: 6 }) } },
            { firstPassDone: true, read: { pages: 10, pending: 0, failed: 0, segments: 40 }, languages: { de: row({ ready: 7, pending_push: 3 }) } },
        ];
        for (const state of states)
        {
            mockDriver.fetchIndexStatus.mockResolvedValue(status(state));
            const container = await render();
            const link = linkTo(container, '#indexing/pending-pages');
            expect(link?.textContent).toBe('See the pages still pending');
            expect(linkTo(container, '#indexing')).toBeUndefined();
            const inProgressBlock = state !== states[0];
            expect(link?.classList.contains('self-end')).toBe(inProgressBlock);
            if (inProgressBlock) expect(link?.parentElement?.classList.contains('flex-col')).toBe(true);
            document.body.innerHTML = '';
        }
    });

    it('lists pages that could not be delivered with a Retry that re-queues them', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 8, dead: 2, readyComplete: true }) },
        }));
        mockDriver.retryFailed.mockResolvedValue({ retried: 2, status: status({ firstPassDone: true, languages: { de: row({ ready: 8, pending_push: 2 }) } }) });
        mockDriver.runExtractionLoop.mockResolvedValue({ processed: 2, failed: 0 });
        mockDriver.syncNow.mockResolvedValue({ status: status({ firstPassDone: true, languages: { de: row({ ready: 10, readyComplete: true }) } }) });
        mockDriver.fetchIndexStatus.mockResolvedValueOnce(status({
            firstPassDone: true,
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: { de: row({ ready: 8, dead: 2, readyComplete: true }) },
        }));
        const container = await render();
        expect(textOf(container)).toContain('2 page translations could not be delivered');
        const retry = Array.from(container.querySelectorAll('button')).find((element) => element.textContent === 'Retry') ?? null;
        expect(retry).not.toBeNull();
        await act(async () => { retry?.dispatchEvent(new MouseEvent('click', { bubbles: true })); await new Promise((resolve) => setTimeout(resolve, 0)); });
        expect(mockDriver.retryFailed).toHaveBeenCalledTimes(1);
        expect(mockDriver.runExtractionLoop).toHaveBeenCalledTimes(1);
        expect(mockDriver.syncNow).toHaveBeenCalledTimes(1);
    });

    const fullyTranslated = (locales: string[]) => status({
        read: { pages: 5, pending: 0, failed: 0, segments: 20 },
        languages: Object.fromEntries(locales.map((locale) => [locale, { ready: 5, readyTotal: 5, readyComplete: true, total: 5, done: 5, dead: 0, pending_extract: 0, pending_push: 0, complete: true, reported: true }])),
    });

    it('offers a real preview link once everything is read and translated', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(fullyTranslated(['de']));
        const container = await render();

        expect(container.textContent).toContain('Preview in');
        const link = Array.from(container.querySelectorAll('a')).find((element) => element.textContent?.includes('German'));
        expect(link).toBeDefined();
        expect(link?.getAttribute('href')).toContain('lang=de');
    });

    it('the preview row shows a flag button for every translation language and no underlined link', async () =>
    {
        mockLanguages = [...defaultLanguages, { locale: 'fr', slug: 'fr', active: true, default: false }];
        mockDriver.fetchIndexStatus.mockResolvedValue(fullyTranslated(['de', 'fr']));
        const container = await render();

        const links = Array.from(container.querySelectorAll('a'));
        expect(links.map((link) => new URL(link.getAttribute('href') ?? '').searchParams.get('lang'))).toEqual(['de', 'fr']);
        links.forEach((link) =>
        {
            expect(link.querySelector('.lang-icon')).not.toBeNull();
            expect(link.classList.contains('components-button')).toBe(true);
            expect(link.classList.contains('underline')).toBe(false);
        });
        expect(links[0].textContent).toBe('German');
        expect(links[1].textContent).toBe('French');
    });

    it('with more than five translation languages the preview row shows flags only, the name on hover', async () =>
    {
        const extra = ['fr', 'es', 'it', 'pt', 'nl'];
        mockLanguages = [...defaultLanguages, ...extra.map(locale => ({ locale, slug: locale, active: true, default: false }))];
        mockDriver.fetchIndexStatus.mockResolvedValue(fullyTranslated(['de', ...extra]));
        const container = await render();

        const row = container.querySelector('[data-preview-style]') as HTMLElement;
        expect(row.getAttribute('data-preview-style')).toBe('flags');
        const links = Array.from(row.querySelectorAll('a'));
        expect(links).toHaveLength(6);
        links.forEach((link) =>
        {
            expect(link.querySelector('.lang-icon')).not.toBeNull();
            expect(link.textContent?.trim()).toBe('');
            expect(link.getAttribute('aria-label')).toMatch(/^Preview in /);
        });
    });

    it('with many languages the preview row keeps eight buttons and offers the rest in a menu', async () =>
    {
        const extra = ['fr', 'es', 'it', 'pt', 'nl', 'pl', 'sv', 'da', 'fi', 'cs'];
        mockLanguages = [...defaultLanguages, ...extra.map(locale => ({ locale, slug: locale, active: true, default: false }))];
        mockDriver.fetchIndexStatus.mockResolvedValue(fullyTranslated(['de', ...extra]));
        const container = await render();

        const row = container.querySelector('[data-preview-style]') as HTMLElement;
        expect(row.querySelectorAll('a')).toHaveLength(8);
        const menu = row.querySelector('select') as HTMLSelectElement;
        expect(Array.from(menu.options).map(option => option.textContent)).toEqual(['3 more languages…', 'Danish', 'Finnish', 'Czech']);
    });

    it('a first pass in many languages lists six, those still translating first, and how many more', async () =>
    {
        const locales = ['fr', 'es', 'it', 'pt', 'nl', 'pl', 'sv', 'da'];
        mockLanguages = [...defaultLanguages, ...locales.map(locale => ({ locale, slug: locale, active: true, default: false }))];
        const done = { ready: 10, readyComplete: true, done: 10, complete: true };
        mockDriver.fetchIndexStatus.mockResolvedValue(status({
            read: { pages: 10, pending: 0, failed: 0, segments: 40 },
            languages: Object.fromEntries(['de', ...locales].map((locale, index) => [locale, row(index < 4 ? done : { ready: 0, pending_push: 10 })])),
        }));
        const container = await render();

        expect(textOf(container)).toContain('Translating your first pass');
        const strip = (container.querySelector('[data-more-languages]') as HTMLElement).parentElement as HTMLElement;
        const names = Array.from(strip.children).filter(child => child.tagName === 'SPAN').map(child => child.textContent);
        expect(names).toHaveLength(6);
        expect(names.slice(0, 5).every(name => name?.endsWith('…'))).toBe(true);
        expect(strip.querySelector('[data-more-languages]')?.textContent).toBe('+3 more');
    });

    it('the overview offers no re-read on a fully translated site', async () =>
    {
        mockDriver.fetchIndexStatus.mockResolvedValue(fullyTranslated(['de']));
        const container = await render();

        expect(container.textContent).not.toMatch(/re-?read/i);
        expect(container.querySelector('a[href*="indexing"]')).toBeNull();
    });
});

describe('the Overview with the engine running Lexicon refreshes', () =>
{
    const settled = () => status({
        firstPassDone: true,
        read: { pages: 10, pending: 0, failed: 0, segments: 40 },
        languages: { de: { ready: 10, readyTotal: 10, readyComplete: true, total: 10, done: 10, dead: 0, pending_extract: 0, pending_push: 0, repairing: 0, retranslating: 0, confirming: 0, translated: 10, complete: true, reported: true } },
    });
    const sentence = 'This change affects 3 texts on 2 pages in 1 language.';

    beforeEach(() =>
    {
        (window as { TranslateWP?: unknown }).TranslateWP = { context: { home_url: 'https://example.com/' } };
        mockApi.getConnectStatus.mockResolvedValue({ connected: true, connectionStatus: 'connected', addressChange: null });
        mockApi.getJobEvents.mockResolvedValue({ events: [] });
        mockApi.getLexiconRefresh.mockResolvedValue({ engine: true, run: null, plan: { id: 'p1', state: 'found', scope: 'terms', more: false, texts: 3, pages: 2, languages: 1, translations: 3, rows: 0, lookedAt: 10, wide: '', sentence } });
        mockDriver.fetchIndexStatus.mockResolvedValue(settled());
    });

    afterEach(() =>
    {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    it('points to the refresh waiting on the Lexicon page instead of retranslating whole pages', async () =>
    {
        mockApi.getStaleTranslations.mockResolvedValue({ lexicon: { de: 3 }, localizer: {} });
        const container = await render();
        expect(container.textContent).toContain(sentence);
        expect(container.textContent).toContain('Review it on the Lexicon page');
        expect(container.textContent).not.toContain('Apply your changes');
    });

    it('points a refresh of every text to the translation settings', async () =>
    {
        const all = 'This change affects all 6 texts on 3 pages in 1 language.';
        mockApi.getLexiconRefresh.mockResolvedValue({ engine: true, run: null, plan: { id: 'p2', state: 'found', scope: 'all', more: false, texts: 6, pages: 3, languages: 1, translations: 6, rows: 0, lookedAt: 3, wide: '', sentence: all } });
        mockApi.getStaleTranslations.mockResolvedValue({ lexicon: {}, localizer: { de: 2 } });
        const container = await render();
        expect(container.textContent).toContain(all);
        const link = Array.from(container.querySelectorAll('a')).find(anchor => anchor.textContent === 'Review it in the translation settings');
        expect(link?.getAttribute('href')).toContain('translation');
        expect(container.textContent).not.toContain('Review it on the Lexicon page');
    });

    it('counts and applies neither Lexicon nor format changes, which the refresh proposes instead', async () =>
    {
        mockApi.getStaleTranslations.mockResolvedValue({ lexicon: { de: 3 }, localizer: { de: 2 } });
        const container = await render();
        expect(Array.from(container.querySelectorAll('button')).find(button => (button.textContent ?? '').startsWith('Apply your changes'))).toBeUndefined();
        expect(mockApi.applyLocalizerNow).not.toHaveBeenCalled();
        expect(mockApi.applyLexiconNow).not.toHaveBeenCalled();
    });
});

