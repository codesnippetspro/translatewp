import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const mockFetchIndexStatus = jest.fn();
jest.mock('@/apps/admin/components/Translations/Indexing/extractionDriver', () => ({
	fetchIndexStatus: (...args: unknown[]) => mockFetchIndexStatus(...args),
}));

import { IndexingSummary } from '../cards';

const language = (ready: number, total: number, dead = 0) => ({ ready, readyTotal: total, total, dead });

let container: HTMLDivElement;
let root: Root;
beforeEach(() => {
	container = document.createElement('div');
	document.body.appendChild(container);
	root = createRoot(container);
});
afterEach(() => {
	act(() => root.unmount());
	document.body.innerHTML = '';
});

const render = async (languages: Record<string, ReturnType<typeof language>>) => {
	mockFetchIndexStatus.mockResolvedValue({ languages });
	await act(async () => { root.render(<IndexingSummary />); });
};
const shown = () => Array.from(container.querySelectorAll('li')).map(item => item.textContent);

test('a few languages are all listed', async () => {
	await render({ de: language(14, 14), fr: language(12, 14) });

	expect(shown()).toEqual(['Français12 of 14 pages', 'Deutsch14 of 14 pages']);
	expect(container.textContent).not.toContain('View all');
});

test('published totals include targets without indexed rows and exclude inactive targets after completion', async () => {
	mockFetchIndexStatus.mockResolvedValue({
		languages: { de: language(34, 34), es: language(5, 6) },
		fill: { running: false, pages: 33, ready: { de: 33, fr: 0 } },
	});
	await act(async () => { root.render(<IndexingSummary />); });

	expect(shown()).toEqual(['Français0 of 33 pages', 'Deutsch33 of 33 pages']);
});

test('many languages show failures first, then most pages left, and count all of them', async () => {
	await render({
		de: language(14, 14), fr: language(12, 14), it: language(0, 14), es: language(5, 14, 3),
		nl: language(14, 14), pt: language(9, 14), ca: language(13, 14, 1),
	});

	expect(shown()).toEqual([
		'Español5 of 14 pages · 3 failed',
		'Català13 of 14 pages · 1 failed',
		'Italiano0 of 14 pages',
		'Português9 of 14 pages',
	]);
	expect(container.textContent).toContain('4 of 7 languages');
	expect(container.textContent).toContain('View all 7 languages');
});
