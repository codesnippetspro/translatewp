import { TextEncoder } from 'node:util';
import { act } from 'react';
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

// The sibling Indexed-pages table is a TanStack Query unit with its own test;
// stub it so this suite exercises only the header action area and notice.
jest.mock('../RetranslatePages', () => ({
    __esModule: true,
    RetranslatePages: () => null,
}));

import apiFetch from '@wordpress/api-fetch';
import { useAdminSettingsStore } from '@/apps/admin/stores/settingsStore';
import type { Language } from '@/shared/components/languageTable';
import type { IndexStatus } from '../extractionDriver';
import { LanguagesIndexing } from '../index';
import { forgetSharedIndexStatus } from '../sharedStatusRequest';

const apiFetchMock = apiFetch as unknown as jest.Mock;

const statusFixture = (scheduledTasksLate: boolean, readPending = 0, languagePendingExtract = 0, readPages = 3): IndexStatus => ({
    languages: languagePendingExtract > 0
        ? { de: { total: 3, done: 3 - languagePendingExtract, dead: 0, pending_extract: languagePendingExtract, pending_push: 0, complete: false, reported: false } }
        : {},
    read: { pages: readPages, pending: readPending, failed: 0, segments: 30 },
    drainScheduled: false,
    scheduledTasksLate,
    lastRun: null,
    failed: [],
    pins: [],
});

const originalTranslateWP = window.TranslateWP;
const pristineStoreState = useAdminSettingsStore.getState();

function installTranslateWP(): void
{
    Object.defineProperty(window, 'TranslateWP', {
        value: {
            context: {
                home_url: 'https://example.com',
                site_id: 'site-1',
                nonce: 'nonce-1',
                remote_api_base: 'https://api.example.test',
                translation_base_url: 'https://example.com/wp-json/translatewp/v1/translation',
            },
            lexicon_terms: [],
            host: { version: 1 },
        },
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
}

let container: HTMLDivElement;
let root: Root;

async function renderTab(scheduledTasksLate: boolean, readPending = 0, languagePendingExtract = 0, readPages = 3): Promise<void>
{
    apiFetchMock.mockImplementation(async (options: { path: string }) =>
    {
        if (options.path.endsWith('/status')) return statusFixture(scheduledTasksLate, readPending, languagePendingExtract, readPages);
        if (options.path.endsWith('/claim-extract')) return { rows: [] };
        throw new Error(`Unexpected apiFetch path: ${options.path}`);
    });

    await mountTab();
}

async function mountTab(): Promise<void>
{
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);

    await act(async () =>
    {
        root.render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><LanguagesIndexing /></QueryClientProvider>);
    });
    await act(async () =>
    {
        await Promise.resolve();
    });
}

function buttonWithText(text: string): HTMLButtonElement | undefined
{
    return Array.from(container.querySelectorAll('button'))
        .find(button => button.textContent?.trim() === text) as HTMLButtonElement | undefined;
}

beforeEach(() =>
{
    installTranslateWP();
    apiFetchMock.mockReset();
    forgetSharedIndexStatus();
});

afterEach(() =>
{
    act(() => root.unmount());
    container.remove();
    useAdminSettingsStore.setState(pristineStoreState, true);
    Object.defineProperty(window, 'TranslateWP', {
        value: originalTranslateWP,
        configurable: true,
        writable: true,
    });
});

describe('LanguagesIndexing header action area', () =>
{
    it('offers one primary "Read my site again" action and drops the old buttons', async () =>
    {
        await renderTab(false);

        expect(buttonWithText('Read my site again')).toBeDefined();
        expect(buttonWithText('Queue warm-up index')).toBeUndefined();
        expect(buttonWithText('Extract in this tab')).toBeUndefined();
    });

    it('removes "Sync now" from the button row', async () =>
    {
        await renderTab(false);

        expect(buttonWithText('Sync now')).toBeUndefined();
    });

    it('renders "Sync now" only inside the scheduled-tasks-late notice', async () =>
    {
        await renderTab(true);

        const notice = Array.from(container.querySelectorAll('[role="status"]'))
            .find(element => element.textContent?.includes('not running its scheduled tasks on time'));
        expect(notice).toBeDefined();

        const syncNow = buttonWithText('Sync now');
        expect(syncNow).toBeDefined();
        expect(notice!.contains(syncNow!)).toBe(true);
    });
});

describe('LanguagesIndexing reading again', () =>
{
    const readCalls = () => apiFetchMock.mock.calls
        .filter(([options]) => String((options as { path: string }).path).endsWith('/read-site'));

    const click = async (element: HTMLElement | undefined): Promise<void> =>
    {
        await act(async () =>
        {
            element?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
            await Promise.resolve();
        });
    };

    it('reading again on a read site asks first', async () =>
    {
        await renderTab(false);

        await click(buttonWithText('Read my site again'));

        const dialog = document.querySelector('[role="dialog"]');
        expect(dialog).not.toBeNull();
        expect(dialog?.textContent).toContain('Are you sure');
        expect(dialog?.textContent).toMatch(/allowance/);
        expect(readCalls()).toHaveLength(0);

        await click(Array.from(dialog?.querySelectorAll('button') ?? []).find(button => button.textContent === 'Cancel') as HTMLElement | undefined);

        expect(document.querySelector('[role="dialog"]')).toBeNull();
        expect(readCalls()).toHaveLength(0);
    });

    it('a site never read is read at once, under the name "Read my site"', async () =>
    {
        await renderTab(false, 0, 0, 0);

        expect(buttonWithText('Read my site again')).toBeUndefined();
        await click(buttonWithText('Read my site'));

        expect(document.querySelector('[role="dialog"]')).toBeNull();
        expect(readCalls()).toHaveLength(1);
    });
});

describe('LanguagesIndexing before the site status is known', () =>
{
    const callsTo = (route: string) => apiFetchMock.mock.calls
        .filter(([options]) => String((options as { path: string }).path).endsWith(route));

    const readButton = (): HTMLButtonElement | undefined => buttonWithText('Read my site') ?? buttonWithText('Read my site again');

    const click = async (element: HTMLElement | undefined): Promise<void> =>
    {
        await act(async () =>
        {
            element?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
            await Promise.resolve();
        });
    };

    const confirmReadAgain = async (): Promise<void> =>
    {
        const dialog = document.querySelector('[role="dialog"]');
        expect(dialog?.textContent).toContain('Are you sure');
        await click(Array.from(dialog?.querySelectorAll('button') ?? []).find(button => button.textContent === 'Read my site again') as HTMLElement | undefined);
        await act(async () =>
        {
            await new Promise(resolve => setTimeout(resolve, 0));
        });
    };

    const mockRoutes = (status: () => Promise<unknown>): void =>
    {
        apiFetchMock.mockImplementation((options: { path: string }) =>
        {
            if (options.path.endsWith('/status')) return status();
            if (options.path.endsWith('/read-site')) return Promise.resolve({ queued: 2 });
            if (options.path.endsWith('/claim-extract')) return Promise.resolve({ rows: [] });
            if (options.path.endsWith('/start-translation')) return Promise.resolve({ queued: 0 });
            return new Promise(() => undefined);
        });
    };

    it('reads the site while the status is still loading, after asking', async () =>
    {
        mockRoutes(() => new Promise(() => undefined));
        await mountTab();

        expect(readButton()?.disabled).toBe(false);
        await click(readButton());
        expect(callsTo('/read-site')).toHaveLength(0);

        await confirmReadAgain();

        expect(callsTo('/read-site')).toHaveLength(1);
        expect(callsTo('/claim-extract').length).toBeGreaterThan(0);
        expect(callsTo('/start-translation')).toHaveLength(1);
        // The first status request is still running: the read and its closing refresh start no other.
        expect(callsTo('/status')).toHaveLength(1);
    });

    it('reads the site when the status failed to load', async () =>
    {
        mockRoutes(() => Promise.reject(new Error('status failed')));
        await mountTab();

        expect(readButton()?.disabled).toBe(false);
        await click(readButton());
        await confirmReadAgain();

        expect(callsTo('/read-site')).toHaveLength(1);
        expect(callsTo('/start-translation')).toHaveLength(1);
    });

    it('claims waiting pages without a click when the status failed to load', async () =>
    {
        mockRoutes(() => Promise.reject(new Error('status failed')));
        await mountTab();
        await act(async () =>
        {
            await new Promise(resolve => setTimeout(resolve, 0));
        });

        expect(callsTo('/claim-extract').length).toBeGreaterThan(0);
    });

    const flush = async (): Promise<void> =>
    {
        for (let round = 0; round < 5; round++)
        {
            await act(async () =>
            {
                await new Promise(resolve => setTimeout(resolve, 0));
            });
        }
    };

    it('makes no extra claim when the status first fails during a manual read', async () =>
    {
        let failMountStatus: (error: Error) => void = () => undefined;
        let statusCalls = 0;
        apiFetchMock.mockImplementation((options: { path: string }) =>
        {
            if (options.path.endsWith('/status'))
            {
                statusCalls++;
                return 1 === statusCalls
                    ? new Promise((_resolve, reject) => { failMountStatus = reject; })
                    : Promise.reject(new Error('status failed'));
            }
            if (options.path.endsWith('/read-site'))
            {
                failMountStatus(new Error('status failed'));
                return Promise.resolve({ queued: 2 });
            }
            if (options.path.endsWith('/claim-extract')) return Promise.resolve({ rows: [] });
            if (options.path.endsWith('/start-translation')) return Promise.resolve({ queued: 0 });
            return new Promise(() => undefined);
        });
        await mountTab();

        await click(readButton());
        await confirmReadAgain();
        await flush();

        expect(callsTo('/read-site')).toHaveLength(1);
        expect(callsTo('/start-translation')).toHaveLength(1);
        expect(callsTo('/claim-extract')).toHaveLength(1);
    });

    it('starts no second read while the status fails with the confirmation open', async () =>
    {
        let failMountStatus: (error: Error) => void = () => undefined;
        let finishFirstClaim: (value: { rows: never[] }) => void = () => undefined;
        let statusCalls = 0;
        let claimsInFlight = 0;
        let mostClaimsInFlight = 0;
        apiFetchMock.mockImplementation((options: { path: string }) =>
        {
            if (options.path.endsWith('/status'))
            {
                statusCalls++;
                return 1 === statusCalls
                    ? new Promise((_resolve, reject) => { failMountStatus = reject; })
                    : Promise.reject(new Error('status failed'));
            }
            if (options.path.endsWith('/claim-extract'))
            {
                claimsInFlight++;
                mostClaimsInFlight = Math.max(mostClaimsInFlight, claimsInFlight);
                const claim = 1 === callsTo('/claim-extract').length
                    ? new Promise<{ rows: never[] }>(resolve => { finishFirstClaim = resolve; })
                    : Promise.resolve({ rows: [] as never[] });
                return claim.finally(() => { claimsInFlight--; });
            }
            if (options.path.endsWith('/read-site')) return Promise.resolve({ queued: 2 });
            if (options.path.endsWith('/start-translation')) return Promise.resolve({ queued: 0 });
            return new Promise(() => undefined);
        });
        await mountTab();

        await click(readButton());
        await act(async () => { failMountStatus(new Error('status failed')); });
        await flush();
        expect(callsTo('/claim-extract')).toHaveLength(1);

        await confirmReadAgain();
        await flush();
        expect(callsTo('/read-site')).toHaveLength(0);

        await act(async () => { finishFirstClaim({ rows: [] }); });
        await flush();

        expect(mostClaimsInFlight).toBe(1);
        expect(callsTo('/read-site')).toHaveLength(1);
        expect(callsTo('/start-translation')).toHaveLength(1);
    });

    // The status fails with the dialog open: a read of waiting pages starts and
    // holds its first claim until the test lets it finish.
    const openDialogThenStartWaitingRead = async (): Promise<() => void> =>
    {
        let failMountStatus: (error: Error) => void = () => undefined;
        let finishFirstClaim: (value: { rows: never[] }) => void = () => undefined;
        let statusCalls = 0;
        apiFetchMock.mockImplementation((options: { path: string }) =>
        {
            if (options.path.endsWith('/status'))
            {
                statusCalls++;
                return 1 === statusCalls
                    ? new Promise((_resolve, reject) => { failMountStatus = reject; })
                    : Promise.reject(new Error('status failed'));
            }
            if (options.path.endsWith('/claim-extract'))
            {
                return 1 === callsTo('/claim-extract').length
                    ? new Promise(resolve => { finishFirstClaim = resolve; })
                    : Promise.resolve({ rows: [] });
            }
            if (options.path.endsWith('/read-site')) return Promise.resolve({ queued: 2 });
            if (options.path.endsWith('/start-translation')) return Promise.resolve({ queued: 0 });
            return new Promise(() => undefined);
        });
        await mountTab();
        await click(readButton());
        await act(async () => { failMountStatus(new Error('status failed')); });
        await flush();
        await confirmReadAgain();
        await flush();

        return () => finishFirstClaim({ rows: [] });
    };

    it('starts no confirmed read when Stop is pressed while it waits', async () =>
    {
        const finishWaitingRead = await openDialogThenStartWaitingRead();

        await click(buttonWithText('Stop'));
        await act(async () => { finishWaitingRead(); });
        await flush();

        expect(callsTo('/read-site')).toHaveLength(0);
        expect(callsTo('/start-translation')).toHaveLength(0);
    });

    it('starts no confirmed read when the tab closes while it waits', async () =>
    {
        const finishWaitingRead = await openDialogThenStartWaitingRead();
        const statusCallsAtClose = callsTo('/status').length;

        act(() => root.unmount());
        root = createRoot(document.createElement('div'));
        await act(async () => { finishWaitingRead(); });
        await flush();

        expect(callsTo('/read-site')).toHaveLength(0);
        expect(callsTo('/start-translation')).toHaveLength(0);
        expect(callsTo('/status')).toHaveLength(statusCallsAtClose);
    });

    it('claims unknown waiting pages once, not again after a read', async () =>
    {
        let now = 1_000_000;
        const clock = jest.spyOn(Date, 'now').mockImplementation(() => now);
        mockRoutes(() => Promise.reject(new Error('status failed')));
        await mountTab();
        await act(async () =>
        {
            await new Promise(resolve => setTimeout(resolve, 0));
        });
        const claimsAfterMount = callsTo('/claim-extract').length;
        now += 60_000;

        await click(readButton());
        await confirmReadAgain();
        await act(async () =>
        {
            await new Promise(resolve => setTimeout(resolve, 0));
        });
        clock.mockRestore();

        expect(claimsAfterMount).toBeGreaterThan(0);
        expect(callsTo('/read-site')).toHaveLength(1);
        expect(callsTo('/claim-extract')).toHaveLength(claimsAfterMount + 1);
    });
});

describe('LanguagesIndexing waiting page reads', () =>
{
    const claimCalls = () => apiFetchMock.mock.calls
        .filter(([options]) => String((options as { path: string }).path).endsWith('/claim-extract'));

    it('reads pages waiting to be read without a click', async () =>
    {
        await renderTab(false, 1);
        await act(async () =>
        {
            await Promise.resolve();
        });

        expect(claimCalls().length).toBeGreaterThan(0);
    });

    it('extracts language rows waiting for extraction without a click', async () =>
    {
        await renderTab(false, 0, 2);
        await act(async () =>
        {
            await Promise.resolve();
        });

        expect(claimCalls().length).toBeGreaterThan(0);
    });

    it('starts no reading when no page is waiting', async () =>
    {
        await renderTab(false, 0);

        expect(claimCalls()).toHaveLength(0);
    });
});
