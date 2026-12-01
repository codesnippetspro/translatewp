import { TextEncoder } from 'node:util';
import { act, StrictMode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

if (typeof globalThis.TextEncoder === 'undefined')
{
    (globalThis as Record<string, unknown>).TextEncoder = TextEncoder;
}

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

jest.mock('@wordpress/api-fetch', () => ({
    __esModule: true,
    default: jest.fn(),
}));

// The sibling table asks the tab for an explicit status refresh after its
// actions; capture that callback so the test can call it.
let explicitRefresh: (() => void | Promise<void>) | undefined;
jest.mock('../RetranslatePages', () => ({
    __esModule: true,
    RetranslatePages: ({ onStatusRefresh }: { onStatusRefresh?: () => void | Promise<void> }) =>
    {
        explicitRefresh = onStatusRefresh;
        return null;
    },
}));

import apiFetch from '@wordpress/api-fetch';
import { useAdminSettingsStore } from '@/apps/admin/stores/settingsStore';
import type { Language } from '@/shared/components/languageTable';
import { LanguagesIndexing } from '../index';
import { forgetSharedIndexStatus } from '../sharedStatusRequest';

const apiFetchMock = apiFetch as unknown as jest.Mock;

const POLL_MS = 5000;

const statusFixture = () => ({
    languages: {},
    read: { pages: 3, pending: 0, failed: 0, segments: 30 },
    drainScheduled: false,
    scheduledTasksLate: false,
    lastRun: null,
    failed: [],
    pins: [],
});

type Pending = { resolve: () => void; reject: () => void };
let pending: Pending[];

const statusCalls = () => apiFetchMock.mock.calls
    .filter(([options]) => String((options as { path: string }).path).endsWith('/indexing/status')).length;

const pristineStoreState = useAdminSettingsStore.getState();
const originalTranslateWP = window.TranslateWP;
let container: HTMLDivElement;
let root: Root;

const elapse = async (ms: number): Promise<void> =>
{
    await act(async () =>
    {
        jest.advanceTimersByTime(ms);
        await Promise.resolve();
    });
};

const settle = async (index: number, outcome: 'resolve' | 'reject' = 'resolve'): Promise<void> =>
{
    await act(async () =>
    {
        pending[index][outcome]();
        await Promise.resolve();
    });
    await elapse(0);
};

const mountTab = async (strict = false): Promise<void> =>
{
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () =>
    {
        const content = <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><LanguagesIndexing /></QueryClientProvider>;
        root.render(strict ? <StrictMode>{content}</StrictMode> : content);
    });
};

beforeEach(() =>
{
    jest.useFakeTimers();
    forgetSharedIndexStatus();
    pending = [];
    explicitRefresh = undefined;
    Object.defineProperty(window, 'TranslateWP', {
        value: { context: { home_url: 'https://example.com', site_id: 'site-1', nonce: 'nonce-1', remote_api_base: 'https://api.example.test', translation_base_url: 'https://example.com/wp-json/translatewp/v1/translation' }, lexicon_terms: [], host: { version: 1 } },
        configurable: true,
        writable: true,
    });
    const languages = [
        { locale: 'en', slug: 'en', active: true, default: true },
        { locale: 'de', slug: 'de', active: true, default: false },
    ] as unknown as Language[];
    useAdminSettingsStore.setState({
        isInitialized: true,
        isLoading: false,
        persistedSettings: { ...pristineStoreState.persistedSettings, 'languages.list': languages },
        settings: { ...pristineStoreState.settings, 'languages.list': languages },
    });
    apiFetchMock.mockReset();
    apiFetchMock.mockImplementation((options: { path: string }) =>
    {
        if (options.path.endsWith('/indexing/status'))
        {
            return new Promise((resolve, reject) =>
            {
                pending.push({ resolve: () => resolve(statusFixture()), reject: () => reject(new Error('status failed')) });
            });
        }
        return Promise.reject(new Error(`Unexpected apiFetch path: ${options.path}`));
    });
});

afterEach(() =>
{
    act(() => root.unmount());
    container.remove();
    jest.useRealTimers();
    useAdminSettingsStore.setState(pristineStoreState, true);
    Object.defineProperty(window, 'TranslateWP', { value: originalTranslateWP, configurable: true, writable: true });
});

describe('Indexing status polling', () =>
{
    it('shares the pending status request when React replays the tab effects', async () =>
    {
        await mountTab(true);
        expect(statusCalls()).toBe(1);

        await settle(0);
        await elapse(POLL_MS);

        expect(statusCalls()).toBe(2);
    });

    it('leaving the tab and reopening it before the status answers sends no second request', async () =>
    {
        await mountTab();
        expect(statusCalls()).toBe(1);

        act(() => root.unmount());
        container.remove();
        await mountTab();

        expect(statusCalls()).toBe(1);
        await settle(0);
        await elapse(POLL_MS);
        expect(statusCalls()).toBe(2);
    });

    it('a status answer that arrives after the tab was reopened is shown by the new tab', async () =>
    {
        await mountTab();
        act(() => root.unmount());
        container.remove();
        await mountTab();

        await settle(0);

        expect(container.textContent).not.toContain('Indexing status could not be loaded');
        expect(statusCalls()).toBe(1);
    });

    it('a refresh asked for by an action that finishes after the tab closed sends no request', async () =>
    {
        await mountTab();
        const closingRefresh = explicitRefresh!;
        await settle(0);

        act(() => root.unmount());
        void closingRefresh();
        await elapse(0);

        expect(statusCalls()).toBe(1);
        root = createRoot(container);
    });

    it('sends no second status request while one is still running', async () =>
    {
        await mountTab();
        expect(statusCalls()).toBe(1);

        await elapse(POLL_MS * 6);

        expect(statusCalls()).toBe(1);
    });

    it('starts the next poll five seconds after the previous one finished', async () =>
    {
        await mountTab();
        await elapse(POLL_MS * 3);
        await settle(0);

        await elapse(POLL_MS - 1);
        expect(statusCalls()).toBe(1);

        await elapse(1);
        expect(statusCalls()).toBe(2);
    });

    it('polls again five seconds after a failed request', async () =>
    {
        await mountTab();
        await settle(0, 'reject');

        await elapse(POLL_MS);

        expect(statusCalls()).toBe(2);
    });

    it('stops polling when the tab closes', async () =>
    {
        await mountTab();
        await settle(0);
        await elapse(POLL_MS);
        expect(statusCalls()).toBe(2);

        act(() => root.unmount());
        await elapse(POLL_MS * 4);
        expect(statusCalls()).toBe(2);

        root = createRoot(container);
    });

    it('does not poll again when the tab closes while a request is still running', async () =>
    {
        await mountTab();
        act(() => root.unmount());
        await settle(0);

        await elapse(POLL_MS * 4);

        expect(statusCalls()).toBe(1);
        root = createRoot(container);
    });

    it('an explicit refresh during a running request reuses it', async () =>
    {
        await mountTab();
        expect(explicitRefresh).toBeDefined();

        let refreshed = false;
        void Promise.resolve(explicitRefresh!()).then(() => { refreshed = true; });
        await elapse(0);
        expect(statusCalls()).toBe(1);
        expect(refreshed).toBe(false);

        await settle(0);

        expect(refreshed).toBe(true);
        expect(statusCalls()).toBe(1);
    });

    it('an explicit refresh between polls runs at once and the poll waits for it', async () =>
    {
        await mountTab();
        await settle(0);
        expect(statusCalls()).toBe(1);

        void explicitRefresh!();
        await elapse(0);
        expect(statusCalls()).toBe(2);

        await elapse(POLL_MS * 2);
        expect(statusCalls()).toBe(2);

        await settle(1);
        await elapse(POLL_MS);
        expect(statusCalls()).toBe(3);
    });
});
