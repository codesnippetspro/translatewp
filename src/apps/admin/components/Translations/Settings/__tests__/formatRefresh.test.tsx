import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { jest } from '@jest/globals';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import type { LexiconRefreshStatus } from '@/shared/api/admin';
import { getLexiconRefresh, getStaleTranslations } from '@/shared/api/admin';

jest.mock('@/shared/api/admin', () => ({
    ...jest.requireActual<typeof import('@/shared/api/admin')>('@/shared/api/admin'),
    getLexiconRefresh: jest.fn(),
    getStaleTranslations: jest.fn(),
}));
jest.mock('@/shared/query-options/wordpress', () => ({
    getWordPressPostTypesQueryOptions: { queryKey: ['postTypes'], queryFn: () => Promise.resolve([]) },
    getWordPressCategoriesQueryOptions: { queryKey: ['categories'], queryFn: () => Promise.resolve([]) },
}));

import { RefreshPanel } from '@/apps/admin/components/Lexicon/LexiconRefreshPanel';
import { TranslationsSettings } from '@/apps/admin/components/Translations/Settings';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const formatProposal: LexiconRefreshStatus = {
    engine: true,
    run: null,
    plan: { id: 'p1', state: 'found', scope: 'all', more: false, texts: 40, pages: 3, languages: 1, translations: 40, rows: 0, lookedAt: 9, wide: '', sentence: 'This change affects 40 texts on 3 pages in 1 language.' },
};

let root: Root | null = null;
let client: QueryClient;

const renderTab = async (refresh: LexiconRefreshStatus): Promise<HTMLElement> =>
{
    jest.mocked(getLexiconRefresh).mockResolvedValue(refresh);
    jest.mocked(getStaleTranslations).mockResolvedValue({ lexicon: {}, localizer: { fr_FR: 3 } } as never);
    const container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => { root!.render(<QueryClientProvider client={client}><RefreshPanel /><TranslationsSettings /></QueryClientProvider>); });
    await act(async () => { await new Promise(resolve => setTimeout(resolve, 0)); });
    return container;
};

const buttonNamed = (container: HTMLElement, label: string) =>
    Array.from(container.querySelectorAll('button')).find(button => button.textContent === label);

describe('Format changes on the Translation settings tab', () =>
{
    beforeEach(() =>
    {
        window.TranslateWP = { ...window.TranslateWP, can: { edit: false, retranslate: true, settings: true, lexicon: true } } as typeof window.TranslateWP;
    });
    afterEach(async () =>
    {
        await act(async () => { root?.unmount(); });
        root = null;
        client.clear();
        document.body.innerHTML = '';
    });

    it('with the engine off, the pages on the previous formats offer their own Retranslate and no refresh line shows', async () =>
    {
        const container = await renderTab({ engine: false, plan: null, run: null });

        expect(container.textContent).toContain('3 translated pages in');
        expect(container.textContent).toContain('still use the previous date, time and unit settings');
        expect(buttonNamed(container, 'Retranslate with current formats')).toBeDefined();
        expect(container.textContent).not.toContain('This change affects');
    });

    it('with the engine on, the refresh line replaces the Retranslate action for the previous formats', async () =>
    {
        const container = await renderTab(formatProposal);

        expect(container.textContent).toContain('This change affects 40 texts on 3 pages in 1 language.');
        expect(container.textContent).not.toContain('still use the previous date, time and unit settings');
        expect(buttonNamed(container, 'Retranslate with current formats')).toBeUndefined();
    });
});
