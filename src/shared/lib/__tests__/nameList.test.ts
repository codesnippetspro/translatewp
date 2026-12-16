import { nameList } from '@/shared/lib/nameList';

test('up to three names are all named', () => {
	expect(nameList([])).toBe('');
	expect(nameList(['German'])).toBe('German');
	expect(nameList(['German', 'French', 'Latvian'])).toBe('German, French, Latvian');
});

test('past three names, the first three and how many more', () => {
	expect(nameList(['German', 'French', 'Latvian', 'Greek'])).toBe('German, French, Latvian and 1 more');
	expect(nameList(Array.from({ length: 120 }, (_, i) => `Language ${i + 1}`))).toBe('Language 1, Language 2, Language 3 and 117 more');
});

test('the separator between names is translatable', () => {
	const i18n = jest.requireActual('@wordpress/i18n') as typeof import('@wordpress/i18n');
	i18n.setLocaleData({ ', ': ['، '] }, 'translate');
	try {
		expect(nameList(['A', 'B', 'C', 'D'])).toBe('A، B، C and 1 more');
	} finally {
		i18n.resetLocaleData(undefined, 'translate');
	}
});
