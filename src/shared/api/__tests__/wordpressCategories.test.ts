import apiFetch from '@wordpress/api-fetch';

import { getWordPressCategories, MAX_CATEGORY_PAGES } from '../wordpress';

jest.mock('@wordpress/api-fetch', () => jest.fn());

const mockApiFetch = apiFetch as unknown as jest.Mock;
const page = (from: number, count: number) => Array.from({ length: count }, (_, i) => ({ id: from + i, name: `Category ${from + i}` }));

test('every category is loaded, a hundred at a time, not only the first hundred', async () => {
	mockApiFetch.mockReset()
		.mockResolvedValueOnce(page(1, 100))
		.mockResolvedValueOnce(page(101, 100))
		.mockResolvedValueOnce(page(201, 30));

	const { categories, complete } = await getWordPressCategories();

	expect(categories).toHaveLength(230);
	expect(complete).toBe(true);
	expect(categories[229]).toEqual({ id: 230, name: 'Category 230' });
	expect(mockApiFetch.mock.calls.map(([options]) => (options as { path: string }).path.match(/[?&]page=(\d+)/)?.[1])).toEqual(['1', '2', '3']);
});

test('a site with fewer than a hundred categories asks once', async () => {
	mockApiFetch.mockReset().mockResolvedValueOnce(page(1, 7));

	expect((await getWordPressCategories()).categories).toHaveLength(7);
	expect(mockApiFetch).toHaveBeenCalledTimes(1);
});

test('a category name reads as written, not with its HTML entities', async () => {
	const { getWordPressCategoriesQueryOptions } = await import('@/shared/query-options/wordpress');
	mockApiFetch.mockReset().mockResolvedValueOnce([{ id: 3, name: 'Guides &amp; How-tos' }, { id: 4, name: 'News &#038; Announcements' }]);

	const options = await (getWordPressCategoriesQueryOptions.queryFn as () => Promise<unknown>)();

	expect(options).toEqual({ options: [{ label: 'Guides & How-tos', value: '3' }, { label: 'News & Announcements', value: '4' }], complete: true });
});

test('loading stops after fifty pages, five thousand categories, and says the list is not complete', async () => {
	mockApiFetch.mockReset().mockImplementation(async ({ path }: { path: string }) => page((Number(path.match(/[?&]page=(\d+)/)?.[1]) - 1) * 100 + 1, 100));

	const { categories, complete } = await getWordPressCategories();

	expect(mockApiFetch).toHaveBeenCalledTimes(MAX_CATEGORY_PAGES);
	expect(categories).toHaveLength(5000);
	expect(complete).toBe(false);
});
