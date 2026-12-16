import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import { LanguageProgress, type LanguageProgressRow } from '../LanguageProgress';
import { ReadinessInsights, readinessPercent } from '../ReadinessInsights';
import type { IndexStatus } from '../../Translations/Indexing/extractionDriver';
import type { DashboardMetrics } from '@/shared/api/admin';

jest.mock('@/apps/admin/stores/settingsStore', () => ({
	useAdminSettingsStore: (select: (state: unknown) => unknown) => select({
		persistedSettings: { 'languages.list': [{ locale: 'de', active: true }, { locale: 'en', active: true, default: true }] },
	}),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const row = (name: string, ready: number, total = 129): LanguageProgressRow => ({ locale: name.toLowerCase(), name, ready, total });
const many = (count: number) => Array.from({ length: count }, (_, i) => row(`Language ${String(i + 1).padStart(3, '0')}`, 129 - (i % 7), 129));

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

const render = (rows: LanguageProgressRow[]) => act(() => root.render(<LanguageProgress rows={rows} />));
const cardRows = () => Array.from(container.querySelectorAll('li')).map(item => item.textContent);
const dialog = () => document.querySelector('[role="dialog"]') as HTMLElement;
const listRows = () => Array.from(dialog().querySelectorAll('tbody tr')).map(item => item.textContent);
const click = (element: Element) => act(() => { (element as HTMLElement).click(); });
const button = (scope: ParentNode, text: string) => Array.from(scope.querySelectorAll('button')).find(item => item.textContent?.includes(text)) as HTMLButtonElement;

const overview = (fill: IndexStatus['fill'], indexed = 34) => {
	const status = {
		languages: { de: { ready: indexed, readyTotal: indexed, total: indexed + 1 } },
		read: { pages: indexed, segments: 10 },
		fill,
	} as IndexStatus;
	act(() => root.render(<ReadinessInsights data={{} as DashboardMetrics} status={status} unconfirmed={false} />));
};

test('the ring, language bars and full list keep published coverage through completion, refresh and an edit', () => {
	const states = [
		{ running: true, ready: { de: 3, it: 2, es: 2 }, indexed: 4, count: 7, percent: 7 },
		{ running: true, ready: { de: 6, it: 6, es: 6 }, indexed: 9, count: 18, percent: 18 },
		{ running: true, ready: { de: 32, it: 33, es: 33 }, indexed: 34, count: 98, percent: 99 },
		{ running: false, ready: { de: 33, it: 33, es: 33 }, indexed: 34, count: 99, percent: 100 },
		{ running: false, ready: { de: 32, it: 32, es: 32 }, indexed: 34, count: 96, percent: 97 },
		{ running: false, ready: { de: 33, it: 33, es: 33 }, indexed: 34, count: 99, percent: 100 },
	];
	for (const { running, ready, indexed, count, percent } of states) {
		overview({ running, ready, pages: 33 }, indexed);
		expect(container.textContent).toContain(`${percent}%${count} of 99 page translations are ready.`);
		expect(container.textContent).toContain('Published pages in active languages, including pages not yet read.');
		expect(container.textContent).toContain(count === 99 ? 'All 3 languages ready' : `${99 - count} page translation${count === 98 ? '' : 's'} left`);
		const bars = Array.from(container.querySelectorAll('[role="progressbar"]'));
		expect(bars.map(bar => bar.getAttribute('aria-valuemax'))).toEqual(['33', '33', '33']);
		expect(bars.map(bar => Number(bar.getAttribute('aria-valuenow'))).sort()).toEqual(Object.values(ready).sort());
		if (count === 99) {
			act(() => root.render(null));
			overview({ running, ready, pages: 33 }, indexed);
			expect(container.textContent).toContain('99 of 99 page translations are ready.');
		}
	}
	click(button(container, 'View page counts'));
	expect(listRows()).toHaveLength(3);
	expect(listRows().every(text => text?.includes('33 / 33Ready'))).toBe(true);
});

test.each([undefined, null])('without fill the ring measures indexed pages, not queue rows (%s)', fill => {
	overview(fill, 4);
	expect(container.textContent).toContain('100%4 of 4 indexed page translations are ready.');
	expect(container.textContent).toContain('Active languages only. Pages outside the index are not measured.');
	expect(cardRows()).toHaveLength(1);
});

test('a few languages are all shown, labelled with what is left or Ready', () => {
	render([row('German', 129), row('French', 125)]);

	expect(cardRows()).toEqual(['French4 left', 'GermanReady']);
	expect(container.textContent).toContain('4 page translations left');
	expect(container.textContent).not.toContain('Most pages left');
	expect(button(container, 'View page counts')).toBeTruthy();
	const bar = container.querySelector('[role="progressbar"]') as HTMLElement;
	expect([bar.getAttribute('aria-valuenow'), bar.getAttribute('aria-valuemax')]).toEqual(['125', '129']);
});

test('more than four languages show the four with most pages left and a count of all', () => {
	render([row('Italian', 127), row('Catalan', 125), row('Arapaho', 125), row('Avestan', 129), row('Neapolitan', 120), row('Basque', 128)]);

	expect(cardRows()).toEqual(['Neapolitan9 left', 'Arapaho4 left', 'Catalan4 left', 'Italian2 left']);
	expect(container.textContent).toContain('Most pages left · 4 of 6 languages');
	expect(button(container, 'View all 6 languages')).toBeTruthy();
});

test('when every language is ready the card says so and still offers the full list', () => {
	render(many(11).map(item => ({ ...item, ready: item.total })));

	expect(container.textContent).toContain('All 11 languages ready');
	expect(container.textContent).toContain('Showing 4 of 11 languages');
	expect(cardRows().every(text => text?.endsWith('Ready'))).toBe(true);
});

test('the full list finds, sorts and pages every language with exact counts', () => {
	render(many(120));
	click(button(container, 'View all 120 languages'));

	expect(listRows()).toHaveLength(10);
	expect(dialog().textContent).toContain('1–10 of 120');
	expect(listRows()[0]).toBe('Language 007123 / 1296');

	click(button(dialog(), 'Next'));
	expect(dialog().textContent).toContain('11–20 of 120');

	const sort = dialog().querySelector('select') as HTMLSelectElement;
	act(() => {
		sort.value = 'name';
		sort.dispatchEvent(new Event('change', { bubbles: true }));
	});
	expect(dialog().textContent).toContain('1–10 of 120');
	expect(listRows()[0]).toBe('Language 001129 / 129Ready');

	const search = dialog().querySelector('input[type="search"]') as HTMLInputElement;
	const setValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;
	act(() => {
		setValue.call(search, '11');
		search.dispatchEvent(new Event('input', { bubbles: true }));
	});
	expect(listRows().map(text => text?.slice(0, 12))).toEqual(['Language 011', 'Language 110', 'Language 111', 'Language 112', 'Language 113', 'Language 114', 'Language 115', 'Language 116', 'Language 117', 'Language 118']);
	expect(dialog().textContent).toContain('1–10 of 11');

	act(() => {
		setValue.call(search, 'Klingon');
		search.dispatchEvent(new Event('input', { bubbles: true }));
	});
	expect(dialog().textContent).toContain('No matching languages');
});

test('a language with no indexed pages yet is not called ready', () => {
	render([row('Welsh', 0, 0), row('German', 129)]);

	expect(cardRows()).toEqual(['GermanReady', 'WelshNo pages yet']);
	click(button(container, 'View page counts'));
	expect(listRows()[1]).toBe('Welsh0 / 0No pages yet');
});

test('no languages, no progress block', () => {
	render([]);
	expect(container.textContent).toBe('');
});

test('the readiness ring stays below a full circle while any page translation is left', () => {
	expect(Math.round(readinessPercent(1399, 1400))).toBe(99);
	expect(readinessPercent(64, 140)).toBeCloseTo(45.71, 1);
	expect(readinessPercent(1400, 1400)).toBe(100);
});
