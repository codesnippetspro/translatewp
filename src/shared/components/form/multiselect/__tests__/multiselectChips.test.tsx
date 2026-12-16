import { act } from 'react';
import { createRoot } from 'react-dom/client';

import { Multiselect } from '..';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const options = Array.from({ length: 30 }, (_, i) => ({ label: `Option ${i + 1}`, value: String(i + 1) }));
const render = (value: string[]) => {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const root = createRoot(container);
	act(() => root.render(<Multiselect options={options} value={value} onChange={() => {}} />));
	return { container, root };
};

test('a few chosen options sit inline with the search', () => {
	const { container, root } = render(['1', '2', '3']);
	expect(container.querySelector('[data-multiselect-chips]')).toBeNull();
	expect(container.querySelectorAll('button[aria-label^="Remove"]')).toHaveLength(3);
	act(() => root.unmount());
});

test('many chosen options stay listed in their own scrolling area above the search, each removable', () => {
	const { container, root } = render(options.map(option => option.value));
	const chips = container.querySelector('[data-multiselect-chips]') as HTMLElement;
	expect(chips.className).toContain('overflow-y-auto');
	expect(chips.querySelectorAll('button[aria-label^="Remove"]')).toHaveLength(30);
	act(() => root.unmount());
});

test('the search keeps its name after typing and says how many options match', () => {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const root = createRoot(container);
	act(() => root.render(<Multiselect options={options} value={[]} onChange={() => {}} placeholder="Find a language" />));
	const input = container.querySelector('input') as HTMLInputElement;
	expect(input.getAttribute('aria-label')).toBe('Find a language');

	act(() => { input.focus(); input.click(); });
	const setValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;
	act(() => { setValue.call(input, 'Option 1'); input.dispatchEvent(new Event('input', { bubbles: true })); });
	expect(input.getAttribute('aria-label')).toBe('Find a language');
	expect(container.querySelector('[aria-live="polite"].sr-only')?.textContent).toMatch(/^\d+ options?$/);
	act(() => root.unmount());
});
