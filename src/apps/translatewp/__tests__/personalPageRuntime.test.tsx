import { TextEncoder } from 'util';

if (typeof globalThis.TextEncoder === 'undefined')
{
    globalThis.TextEncoder = TextEncoder as typeof globalThis.TextEncoder;
}

import apiFetch from '@wordpress/api-fetch';
import { act } from 'react';
import { createRoot } from 'react-dom/client';

import { TranslateWP } from '@/apps/translatewp';
import { scheduleHydration } from '@/shared/lib/translations/hydrationScheduler';
import { loadAddress } from '@/shared/lib/loadAddress';
import golden from '../../../../tests/fixtures/translation-fingerprint-golden.json';

jest.mock('@/shared/lib/loadAddress', () => ({ loadAddress: jest.fn() }));
jest.mock('@wordpress/api-fetch', () => ({ __esModule: true, default: jest.fn(() => Promise.resolve({})) }));
jest.mock('@/shared/lib/translations/hydrationScheduler', () => ({
    ...jest.requireActual('@/shared/lib/translations/hydrationScheduler'),
    scheduleHydration: jest.fn(() => () => undefined),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const API_BASE = 'https://api.example.test';
const TRANSLATION_BASE = 'http://localhost/wp-json/translatewp/v1/translation';
const goldenSettings = (golden.vectors as Array<{ id: string; settings: unknown }>)
    .find((vector) => vector.id === 'basic-proxy-fixture')!.settings;
const languages = {
    en: { locale: 'en', slug: 'en', active: true, default: true },
    es: { locale: 'es', slug: 'es', active: true, default: false },
};
const roots: Array<ReturnType<typeof createRoot>> = [];
const originalFetch = globalThis.fetch;
let requests: string[] = [];

const installContext = (personal: boolean, serverTranslated = false): void =>
{
    Object.defineProperty(window, 'TranslateWP', {
        value: {
            context: {
                home_url: 'http://localhost',
                domain: 'localhost',
                site_id: 'site-1',
                nonce: 'nonce-1',
                remote_api_base: API_BASE,
                admin_base_url: 'http://localhost/wp-json/translatewp/v1/admin',
                translation_base_url: TRANSLATION_BASE,
                connected: true,
                personal,
                server_translates: serverTranslated,
                page_placement: { kind: 'anchor', selector: '#not-on-this-page', position: 'before' },
            },
            options: {
                languages: { list: languages, switcher: { type: 'dropdown' }, seo: {} },
                auto_translate: false,
                extraction_options: { includeAlt: false, includeAttributes: false },
                ai_settings: goldenSettings,
            },
        },
        configurable: true,
        writable: true,
    });
};

const settle = async (ms = 0): Promise<void> =>
{
    await act(async () =>
    {
        await new Promise(resolve => setTimeout(resolve, ms));
    });
};

const visit = async (personal: boolean, serverTranslated = false): Promise<void> =>
{
    installContext(personal, serverTranslated);
    document.body.innerHTML = '<h1>Your order</h1><p>Order 1042 for Jane Doe, 12 Elm Street</p>';
    const container = document.createElement('div');
    document.body.appendChild(container);
    const root = createRoot(container);
    roots.push(root);
    await act(async () =>
    {
        root.render(<TranslateWP />);
    });
    await settle(20);
};

const switchToSpanish = async (): Promise<void> =>
{
    await act(async () =>
    {
        (document.querySelector('.twp-trigger') as HTMLButtonElement).click();
    });
    const spanish = Array.from(document.querySelectorAll('.twp-dropdown-item'))
        .find((item) => item.textContent?.includes('Español')) as HTMLButtonElement;
    act(() =>
    {
        spanish.click();
    });
    await settle(50);
};

const insertContent = async (): Promise<void> =>
{
    const added = document.createElement('p');
    added.textContent = 'Delivery to Jane Doe on Friday';
    document.body.insertBefore(added, document.body.firstChild);
    await settle(50);
    await settle(50);
};

beforeEach(() =>
{
    requests = [];
    globalThis.fetch = jest.fn(async (input: RequestInfo | URL) =>
    {
        requests.push(String(input));
        return { ok: false, status: 404, json: async () => ({}), text: async () => '' } as Response;
    }) as unknown as typeof fetch;
});

afterEach(async () =>
{
    for (const root of roots.splice(0))
    {
        act(() =>
        {
            root.unmount();
        });
    }
    await settle();
    globalThis.fetch = originalFetch;
    jest.clearAllMocks();
    document.body.innerHTML = '';
    document.cookie = 'translatewp_last_choice=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT';
    window.history.replaceState(null, '', '/');
    delete (window as { TranslateWP?: unknown }).TranslateWP;
});

it('a personal page schedules no hydration, reports no missing anchor and sends nothing through a language switch and new content', async () =>
{
    await visit(true);
    await switchToSpanish();
    await insertContent();

    expect(scheduleHydration).not.toHaveBeenCalled();
    expect(requests).toEqual([]);
    expect(apiFetch).not.toHaveBeenCalled();
});

it('a signed-in source-language page loads the new language\'s address instead of switching in place, and sends nothing', async () =>
{
    await visit(true, true);
    await switchToSpanish();

    expect(loadAddress).toHaveBeenCalledWith('/es/', false);
    expect(window.location.pathname).toBe('/');
    expect(requests).toEqual([]);
    expect(apiFetch).not.toHaveBeenCalled();
});

it('a signed-in source-language page with a remembered language moves on by replacing the history entry, so Back does not return to it', async () =>
{
    document.cookie = 'translatewp_last_choice=es; path=/';
    await visit(true, true);

    expect(loadAddress).toHaveBeenCalledTimes(1);
    expect(loadAddress).toHaveBeenCalledWith('/es/', true);
    expect(requests).toEqual([]);
});

it('an ordinary page schedules hydration, reports its missing anchor and looks its text up after a language switch', async () =>
{
    await visit(false);
    await switchToSpanish();
    await insertContent();

    expect(scheduleHydration).toHaveBeenCalled();
    expect(requests).toContain(`${TRANSLATION_BASE}/anchor-missing`);
    expect(requests.some(url => url.startsWith(`${API_BASE}/v1/translation/cache/lookup?`))).toBe(true);
    expect(console).toHaveWarned();
});
