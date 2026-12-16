import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import { LanguageTable, type Language } from '..';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const LOCALES = ['de', 'fr', 'it', 'es', 'nl', 'pl', 'sv', 'da', 'fi', 'cs', 'lv', 'el'];
const list = (): Language[] => LOCALES.map((locale, index) => ({ locale, slug: locale, active: index % 3 !== 0, default: false }));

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

const render = (languages: Language[], saved?: Language[], setLanguages = jest.fn()) =>
	act(() => root.render(<LanguageTable languages={languages} setLanguages={setLanguages} onEditLanguage={jest.fn()} onDeleteLanguage={jest.fn()} onAddLanguage={jest.fn()} saved={saved} />));
const shownLocales = () => Array.from(container.querySelectorAll('tbody tr[draggable]')).map(row => row.querySelectorAll('td')[2]?.textContent);
const type = (text: string) => {
	const input = container.querySelector('input[type="search"]') as HTMLInputElement;
	const setValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;
	act(() => { setValue.call(input, text); input.dispatchEvent(new Event('input', { bubbles: true })); });
};
const show = (value: string) => {
	const select = container.querySelector('select') as HTMLSelectElement;
	act(() => { select.value = value; select.dispatchEvent(new Event('change', { bubbles: true })); });
};

test('ten languages or fewer: the table as before, every row draggable, no filter', () => {
	render(list().slice(0, 10));
	expect(container.querySelector('input[type="search"]')).toBeNull();
	expect(container.querySelectorAll('tbody tr[draggable="true"]')).toHaveLength(10);
});

test('more than ten: a summary, a search and a status filter; the order can change only with nothing filtered', () => {
	render(list(), list());
	expect(container.querySelector('[data-language-summary]')?.textContent).toBe('12 languages, 8 active');
	expect(container.querySelectorAll('tbody tr[draggable="true"]')).toHaveLength(12);

	type('fr');
	expect(shownLocales()).toHaveLength(1);
	expect(container.querySelectorAll('tbody tr[draggable="true"]')).toHaveLength(0);
	expect(container.textContent).toContain('Showing 1 of 12 languages. Clear the search and show all languages to change their order.');

	type('');
	show('inactive');
	expect(shownLocales()).toHaveLength(4);
	show('all');
	expect(container.querySelectorAll('tbody tr[draggable="true"]')).toHaveLength(12);
});

test('a language changed or added and not saved yet stays shown whatever the filter, and is counted', () => {
	const saved = list().slice(0, 11);
	const edited = list().map(language => (language.locale === 'it' ? { ...language, active: !language.active } : language));
	render(edited, saved);

	type('fr');
	expect(container.querySelectorAll('[data-language-unsaved]')).toHaveLength(2);
	expect(container.textContent).toContain('Showing 3 of 12 languages.');
	expect(container.textContent).toContain('2 languages not saved yet stay shown.');
});

test('dropping a row moves it in the whole list', () => {
	const setLanguages = jest.fn();
	render(list(), list(), setLanguages);
	const rows = container.querySelectorAll('tbody tr[draggable]');
	act(() => {
		rows[0].dispatchEvent(new Event('dragstart', { bubbles: true }));
		rows[2].dispatchEvent(new Event('drop', { bubbles: true }));
	});
	const update = setLanguages.mock.calls[0][0] as (previous: Language[]) => Language[];
	expect(update(list()).map(language => language.locale).slice(0, 3)).toEqual(['fr', 'it', 'de']);
});

test('deleting the only match keeps the search and an empty-result line with a way to clear it', () => {
	render(list(), list());
	type('fr');
	const remaining = list().filter(language => language.locale !== 'fr');
	render(remaining, remaining);

	expect(shownLocales()).toHaveLength(0);
	expect(container.querySelector('input[type="search"]')).not.toBeNull();
	expect(container.textContent).toContain('Showing 0 of 11 languages.');
	expect(container.textContent).toContain('No language matches.');

	const later = remaining.filter(language => language.locale !== 'de');
	render(later, later);
	act(() => { (container.querySelector('[data-language-filter-clear]') as HTMLButtonElement).click(); });
	expect(container.querySelector('input[type="search"]')).toBeNull();
	expect(container.querySelectorAll('tbody tr[draggable="true"]')).toHaveLength(10);
});

test('a status filter that outlives the list falling to ten can still be cleared', () => {
	render(list(), list());
	show('active');
	const ten = list().slice(0, 10);
	render(ten, ten);

	expect(shownLocales().length).toBeLessThan(10);
	act(() => { (container.querySelector('[data-language-filter-clear]') as HTMLButtonElement).click(); });
	expect(shownLocales()).toHaveLength(10);
});

test('while filtered a drop never moves anything, however it arrives', () => {
	const setLanguages = jest.fn();
	render(list(), list(), setLanguages);
	type('e');
	const rows = container.querySelectorAll('tbody tr[draggable]');
	act(() => {
		rows[0].querySelector('td')?.dispatchEvent(new Event('dragstart', { bubbles: true }));
		rows[1].dispatchEvent(new Event('drop', { bubbles: true }));
	});
	expect(setLanguages).not.toHaveBeenCalled();
});
