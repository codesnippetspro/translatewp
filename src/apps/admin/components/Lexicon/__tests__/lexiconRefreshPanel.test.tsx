import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { jest } from '@jest/globals';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import type { LexiconRefreshStatus } from '@/shared/api/admin';
import { confirmLexiconRefresh, getLexiconRefresh } from '@/shared/api/admin';

jest.mock('@/shared/api/admin', () => ({
    ...jest.requireActual<typeof import('@/shared/api/admin')>('@/shared/api/admin'),
    confirmLexiconRefresh: jest.fn(),
    getLexiconRefresh: jest.fn(),
}));

import { LexiconRefreshPanel, RefreshPanel } from '@/apps/admin/components/Lexicon/LexiconRefreshPanel';
import { LEXICON_REFRESH_QUERY_KEY } from '@/shared/lib/lexiconRefresh';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const shown: LexiconRefreshStatus = {
    engine: true,
    run: null,
    plan: { id: 'p1', state: 'found', scope: 'terms', more: false, texts: 3, pages: 2, languages: 1, translations: 3, rows: 0, lookedAt: 9, wide: '', sentence: 'This change affects 3 texts on 2 pages in 1 language.' },
};

let root: Root | null = null;
let client: QueryClient;

const render = async (status: LexiconRefreshStatus): Promise<HTMLElement> =>
{
    const container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    client = new QueryClient({ defaultOptions: { mutations: { retry: false } } });
    await act(async () => { root!.render(<QueryClientProvider client={client}><LexiconRefreshPanel status={status} /></QueryClientProvider>); });
    return container;
};

const press = async (container: HTMLElement, label: string) =>
{
    const button = Array.from(container.querySelectorAll('button')).find(candidate => candidate.textContent === label)!;
    expect(button).toBeDefined();
    await act(async () => { button.click(); });
    await act(async () => { await new Promise(resolve => setTimeout(resolve, 0)); });
};

describe('Lexicon refresh panel', () =>
{
    beforeEach(() =>
    {
        window.TranslateWP = { ...window.TranslateWP, can: { edit: false, retranslate: true, settings: false, lexicon: true } } as typeof window.TranslateWP;
        jest.mocked(confirmLexiconRefresh).mockReset();
    });
    afterEach(async () =>
    {
        await act(async () => { root?.unmount(); });
        root = null;
        client.clear();
        document.body.innerHTML = '';
    });

    it('confirms exactly the proposal it shows and keeps the answer', async () =>
    {
        const started: LexiconRefreshStatus = { engine: true, plan: null, run: { id: 'p1', state: 'sending', scope: 'terms', translations: 3, sent: 0, wide: '' } };
        jest.mocked(confirmLexiconRefresh).mockResolvedValue({ started: true, status: started });
        const container = await render(shown);
        expect(container.textContent).toContain('This change affects 3 texts on 2 pages in 1 language.');
        await press(container, 'Refresh these texts');
        expect(confirmLexiconRefresh).toHaveBeenCalledWith('p1');
        expect(client.getQueryData(LEXICON_REFRESH_QUERY_KEY)).toEqual(started);
    });

    it('a number that changed since it was shown is not started, and the owner is told to look again', async () =>
    {
        const changed: LexiconRefreshStatus = { ...shown, plan: { ...shown.plan!, id: 'p2', texts: 5, sentence: 'This change affects 5 texts on 2 pages in 1 language.' } };
        jest.mocked(confirmLexiconRefresh).mockResolvedValue({ started: false, status: changed });
        const container = await render(shown);
        await press(container, 'Refresh these texts');
        expect(container.textContent).toContain('The number changed since it was shown. Check the new number and confirm again.');
        expect(client.getQueryData(LEXICON_REFRESH_QUERY_KEY)).toEqual(changed);
    });

    it('offers no button to someone who may not retranslate', async () =>
    {
        window.TranslateWP = { ...window.TranslateWP, can: { edit: false, retranslate: false, settings: false, lexicon: true } } as typeof window.TranslateWP;
        const container = await render(shown);
        expect(container.textContent).toContain('This change affects 3 texts');
        expect(container.querySelector('button')).toBeNull();
    });

    it('on a settings page, shows a refresh of every text with its button, and nothing while the engine is off', async () =>
    {
        const all: LexiconRefreshStatus = { engine: true, run: null, plan: { ...shown.plan!, scope: 'all', texts: 6, pages: 3, sentence: 'This change affects all 6 texts on 3 pages in 1 language.' } };
        const mount = async (status: LexiconRefreshStatus): Promise<HTMLElement> =>
        {
            await act(async () => { root?.unmount(); });
            jest.mocked(getLexiconRefresh).mockResolvedValue(status);
            const container = document.createElement('div');
            document.body.appendChild(container);
            root = createRoot(container);
            client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
            await act(async () => { root!.render(<QueryClientProvider client={client}><RefreshPanel /></QueryClientProvider>); });
            await act(async () => { await new Promise(resolve => setTimeout(resolve, 0)); });
            return container;
        };

        expect((await mount({ ...all, engine: false })).textContent).toBe('');
        const container = await mount(all);
        expect(container.textContent).toContain('This change affects all 6 texts on 3 pages in 1 language.');
        expect(Array.from(container.querySelectorAll('button')).map(button => button.textContent)).toEqual(['Refresh these texts']);
    });
});
