import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import { FullList, Preview } from '..';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

type Item = { id: string; name: string; count: number };
const items = (count: number): Item[] => Array.from({ length: count }, (_, i) => ({ id: `i${i}`, name: `Item ${String(i + 1).padStart(3, '0')}`, count: i % 5 }));
const list = {
	rowKey: (item: Item) => item.id,
	searchText: (item: Item) => item.name,
	sorts: [
		{ value: 'count', label: 'Most', compare: (a: Item, b: Item) => b.count - a.count || a.name.localeCompare(b.name) },
		{ value: 'name', label: 'A–Z', compare: (a: Item, b: Item) => a.name.localeCompare(b.name) },
	],
	columns: [{ label: 'Name', cell: (item: Item) => item.name }, { label: 'Count', end: true, cell: (item: Item) => item.count }],
	searchLabel: 'Find an item',
	noMatch: 'No matching items',
};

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

const rows = (scope: ParentNode = container) => Array.from(scope.querySelectorAll('tbody tr')).map(row => row.textContent);

test('a list that fits one page is shown whole, with no search, sort or pager', () => {
	act(() => root.render(<FullList items={items(10)} {...list} />));

	expect(rows()).toHaveLength(10);
	expect(container.querySelector('input[type="search"]')).toBeNull();
	expect(container.querySelector('select')).toBeNull();
	expect(container.textContent).not.toContain('Next');
});

test('a longer list sorts, finds and pages, and says when nothing matches', () => {
	act(() => root.render(<FullList items={items(25)} {...list} />));

	expect(rows()).toHaveLength(10);
	expect(rows()[0]).toBe('Item 0054');
	expect(container.textContent).toContain('1–10 of 25');

	const search = container.querySelector('input[type="search"]') as HTMLInputElement;
	const setValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;
	act(() => {
		setValue.call(search, 'Item 02');
		search.dispatchEvent(new Event('input', { bubbles: true }));
	});
	expect(rows()).toHaveLength(6);
	act(() => {
		setValue.call(search, 'none');
		search.dispatchEvent(new Event('input', { bubbles: true }));
	});
	expect(container.textContent).toContain('No matching items');
});

test('a list that shrinks under the page being read shows its last page instead of an empty one', () => {
	act(() => root.render(<FullList items={items(25)} {...list} />));
	const next = () => Array.from(container.querySelectorAll('button')).find(button => button.textContent === 'Next') as HTMLButtonElement;
	act(() => next().click());
	act(() => next().click());
	expect(container.textContent).toContain('21–25 of 25');

	act(() => root.render(<FullList items={items(14)} {...list} />));
	expect(rows()).toHaveLength(4);
	expect(container.textContent).toContain('11–14 of 14');
	expect(next().disabled).toBe(true);
});

test('a preview shows the first items in their order and opens every item', () => {
	act(() => root.render(
		<Preview items={items(7)} count={4} rowKey={item => item.id} renderItem={item => item.name}
			viewAll={total => `View all ${total}`} title="Everything" caption={(shown, total) => `${shown} of ${total}`} list={list} />
	));

	expect(Array.from(container.querySelectorAll('li')).map(item => item.textContent)).toEqual(['Item 001', 'Item 002', 'Item 003', 'Item 004']);
	expect(container.textContent).toContain('4 of 7');
	const viewAll = Array.from(container.querySelectorAll('button')).find(button => button.textContent === 'View all 7') as HTMLButtonElement;
	act(() => viewAll.click());
	expect(rows(document.querySelector('[role="dialog"]') as HTMLElement)).toHaveLength(7);
});

test('a preview of a short list shows every item and no View all', () => {
	act(() => root.render(
		<Preview items={items(3)} count={4} rowKey={item => item.id} renderItem={item => item.name}
			viewAll={total => `View all ${total}`} title="Everything" list={list} />
	));

	expect(container.querySelectorAll('li')).toHaveLength(3);
	expect(container.querySelector('button')).toBeNull();
});
