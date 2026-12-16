import { EntryType } from '@/shared/lib/translations/constants';
import { TranslatableEntry } from '@/shared/lib/translations/TranslatableEntry';
import {
    hasTranslatableWhitespaceText,
    trimTranslationWhitespace,
    withSourceEdges,
} from '@/shared/lib/translations/translationWhitespace';

const PARITY_CASES = [
    { input: '   ', expectedTrim: '', translatable: false },
    { input: '\u00A0', expectedTrim: '', translatable: false },
    { input: '\u00A0\u00A0', expectedTrim: '', translatable: false },
    { input: ' Hello ', expectedTrim: 'Hello', translatable: true },
    { input: '\u00A0Hello', expectedTrim: 'Hello', translatable: true },
    { input: 'Hello\nworld', expectedTrim: 'Hello\nworld', translatable: true },
] as const;

describe('translationWhitespace parity', () =>
{
    it.each(PARITY_CASES)('matches PHP trim semantics for $input', ({ input, expectedTrim, translatable }) =>
    {
        expect(trimTranslationWhitespace(input)).toBe(expectedTrim);
        expect(hasTranslatableWhitespaceText(input)).toBe(translatable);
    });

    it('preserves interior whitespace bytes unchanged', () =>
    {
        const value = 'Hello \u00A0 world';
        expect(trimTranslationWhitespace(value)).toBe(value);
    });
});

describe('translations keep the source text edges, as the server writes them', () =>
{
    const { cases } = jest.requireActual('../../../../../tests/fixtures/whitespace-edges.json') as { cases: Array<{ source: string; translation: string; expected: string }> };

    it.each(cases)('$source + $translation', ({ source, translation, expected }) =>
    {
        expect(withSourceEdges(source, translation)).toBe(expected);
    });

    it('a text node and an attribute written in the browser get the same edges', () =>
    {
        for (const { source, translation, expected } of cases)
        {
            const text = new TranslatableEntry({ id: 't', type: EntryType.TEXT, node: document.createTextNode(source), attributeName: null, value: source });
            const attribute = new TranslatableEntry({ id: 'a', type: EntryType.ATTRIBUTE, node: document.createElement('img'), attributeName: 'alt', value: source });
            expect(text.withTranslation(translation).value).toBe(expected);
            expect(attribute.withTranslation(translation).value).toBe(expected);
        }
    });

    it('putting the original back leaves it as it was', () =>
    {
        for (const value of ['  Hello\n', '\u00a0Hello\u2003', 'Hello\n\nworld'])
        {
            const entry = new TranslatableEntry({ id: 't', type: EntryType.TEXT, node: document.createTextNode(value), attributeName: null, value });
            expect(entry.withTranslation(entry.value).value).toBe(value);
        }
    });
});
