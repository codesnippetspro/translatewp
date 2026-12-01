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
            original: 3,
            recent: [
                { address: 'https://example.com/shop/', language: 'it', missing: 2, texts: ['Sale', 'Cart'], at: 1 },
                { address: 'https://example.com/new/', language: 'de', missing: null, texts: [], at: 2 },
            ],
        });
        expect(container.textContent).toContain('12 pages translated, 3 pages in the original language');
        expect(container.textContent).toContain('https://example.com/shop/');
        expect(container.textContent).toContain('2 texts on this page are not translated yet: "Sale", "Cart"');
        expect(container.textContent).toContain('Nothing on this page is translated yet.');
        act(() => root.unmount());
    });

    it('words the reason for one missing text in the singular', () =>
    {
        expect(fallbackReason({ missing: 1, texts: ['Sale'] })).toBe('1 text on this page is not translated yet: "Sale"');
        expect(fallbackReason({ missing: 5, texts: [] })).toBe('5 texts on this page are not translated yet');
    });
});
