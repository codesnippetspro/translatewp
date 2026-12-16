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

import apiFetch from '@wordpress/api-fetch';
import { fallbackReason, SearchEngineOutcomes } from '../SearchEngineOutcomes';

const mockApiFetch = apiFetch as jest.MockedFunction<typeof apiFetch>;

const render = async (answer: unknown): Promise<{ container: HTMLElement; root: Root }> =>
{
    mockApiFetch.mockResolvedValue(answer as never);
    const container = document.createElement('div');
    document.body.appendChild(container);
    const root = createRoot(container);
    await act(async () =>
    {
        root.render(
            <QueryClientProvider client={new QueryClient()}>
                <SearchEngineOutcomes />
            </QueryClientProvider>,
        );
    });
    await act(async () =>
    {
        await new Promise(resolve => setTimeout(resolve, 0));
    });
    return { container, root };
};

describe('SearchEngineOutcomes', () =>
{
    afterEach(() =>
    {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    it('shows nothing until a search engine has visited', async () =>
    {
        const { container, root } = await render({ translated: 0, original: 0, recent: [] });
        expect(container.textContent).toBe('');
        expect(mockApiFetch).toHaveBeenCalledWith({ path: '/translatewp/v1/indexing/search-engines', method: 'GET' });
        act(() => root.unmount());
    });

    it('shows nothing, and does not break the tab, when the answer is not the expected shape', async () =>
    {
        const { container, root } = await render({});
        expect(container.textContent).toBe('');
        act(() => root.unmount());
    });

    it('shows the week and why each page went out in the original language', async () =>
    {
        const { container, root } = await render({
            translated: 12,
            tolerated: 4,
            original: 3,
            recent: [
                { address: 'https://example.com/shop/', language: 'it', missing: 2, texts: ['Sale', 'Cart'], at: 1 },
                { address: 'https://example.com/new/', language: 'de', missing: null, texts: [], at: 2 },
                { address: 'https://example.com/long/', language: 'it', missing: 12, texts: ['Footer'], at: 3, served: false, rule: 'nodes' },
                { address: 'https://example.com/title/', language: 'it', missing: 1, texts: [], at: 4, served: false, rule: 'heading' },
                { address: 'https://example.com/close/', language: 'de', missing: 2, texts: ['Note'], at: 5, served: true, rule: 'tolerated' },
            ],
        });
        expect(container.textContent).toContain('12 pages translated, 4 translated with a few texts still missing, 3 in the original language');
        expect(container.textContent).toContain('More than 8 texts are not translated yet.');
        expect(container.textContent).toContain('The main heading is not translated yet.');
        expect(container.textContent).toContain('Served translated; 2 texts are still in the original language: "Note"');
        expect(container.textContent).toContain('https://example.com/shop/');
        expect(container.textContent).toContain('2 texts on this page are not translated yet: "Sale", "Cart"');
        expect(container.textContent).toContain('Nothing on this page is translated yet.');
        act(() => root.unmount());
    });

    it('counts a page served with a few texts missing even when nothing else was recorded', async () =>
    {
        const { container, root } = await render({ translated: 0, tolerated: 2, original: 0, recent: [] });
        expect(container.textContent).toContain('0 pages translated, 2 translated with a few texts still missing, 0 in the original language');
        act(() => root.unmount());
    });

    it('words the reason for one missing text in the singular', () =>
    {
        expect(fallbackReason({ missing: 1, texts: ['Sale'] })).toBe('1 text on this page is not translated yet: "Sale"');
        expect(fallbackReason({ missing: 1, texts: [], served: true, rule: 'tolerated' })).toBe('Served translated; 1 text is still in the original language');
        expect(fallbackReason({ missing: 9, texts: [], served: false, rule: 'share' })).toBe('9 texts on this page are not translated yet. More than 5% of the text is not translated yet.');
        expect(fallbackReason({ missing: 5, texts: [] })).toBe('5 texts on this page are not translated yet');
    });
});
