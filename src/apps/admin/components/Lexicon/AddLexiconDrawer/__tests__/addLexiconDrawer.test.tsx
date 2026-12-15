import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { jest } from '@jest/globals';

const translated: string[] = [];

jest.mock('@wordpress/i18n', () => ({
    ...(jest.requireActual('@wordpress/i18n') as object),
    __: (text: string) =>
    {
        translated.push(text);
        return text;
    },
}));

// Stable references: fresh arrays on every render would re-run the drawer's
// reset effect forever.
const mockCategories = { data: [] };
const mockSettingsState = { settings: { 'languages.list': [{ locale: 'de_DE', active: true }] } };

jest.mock('@tanstack/react-query', () => ({
    queryOptions: (options: unknown) => options,
    useQuery: () => mockCategories,
    useMutation: () => ({ mutate: () => {}, isPending: false }),
    useQueryClient: () => ({ invalidateQueries: () => {} }),
}));

jest.mock('@/apps/admin/stores/settingsStore', () => ({
    useAdminSettingsStore: (selector: (state: unknown) => unknown) =>
        selector(mockSettingsState),
}));

jest.mock('@/shared/components/drawer', () => ({
    Drawer: ({ isOpen, title, children }: { isOpen: boolean; title?: string; children: React.ReactNode }) =>
        isOpen ? <section data-title={title}>{children}</section> : null,
}));

jest.mock('@/shared/components/form/multiselect', () => ({
    Multiselect: ({ value }: { value: string[] }) => <div data-multiselect-value>{value.join(',')}</div>,
}));

import { AddLexiconDrawer } from '@/apps/admin/components/Lexicon/AddLexiconDrawer';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root | null = null;
let container: HTMLDivElement | null = null;

afterEach(async () =>
{
    await act(async () =>
    {
        root?.unmount();
    });
    container?.remove();
    root = null;
    container = null;
    translated.length = 0;
});

const renderDrawer = async () =>
{
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () =>
    {
        root!.render(
            <AddLexiconDrawer
                isDrawerOpen
                setIsDrawerOpen={() => {}}
                drawerContext="add"
                editingTerm={null}
            />
        );
    });
    return container;
};

// Issue 39: the drawer confirms with Save, and its labels go through the
// translation functions.
describe('AddLexiconDrawer', () =>
{
    it("the drawer's actions are Cancel and Save", async () =>
    {
        const element = await renderDrawer();
        const labels = Array.from(element.querySelectorAll('button'))
            .map((button) => button.textContent?.trim())
            .filter((label) => label === 'Cancel' || label === 'Save' || label === 'Done');

        expect(labels).toEqual(['Cancel', 'Save']);
        expect(translated).toEqual(expect.arrayContaining(['Cancel', 'Save']));
        expect(element.textContent).not.toContain('Done');
    });

    it("the drawer's labels are translatable", async () =>
    {
        await renderDrawer();

        expect(translated).toEqual(expect.arrayContaining([
            'Add term',
            'Term',
            'Required',
            'For example: Black Friday',
            'Context',
            'Optional',
            'When and how to translate this term.',
            'For example: Keep it in English. It is the name of our yearly sale.',
            'All translations',
            'Apply context to',
            'Categories',
            'What are categories?',
            'Filter categories',
            'No categories available',
        ]));
    });
});

describe('AddLexiconDrawer languages', () =>
{
    const LOCALES = ['de', 'fr', 'it', 'es', 'nl', 'pl', 'sv', 'da', 'fi', 'cs', 'lv', 'el', 'pt'];
    const original = mockSettingsState.settings['languages.list'];
    afterEach(() => { mockSettingsState.settings['languages.list'] = original; });

    it('a few languages stay a grid of checkboxes, All translations first', async () =>
    {
        mockSettingsState.settings['languages.list'] = [{ locale: 'de', active: true }, { locale: 'fr', active: true }];
        const element = await renderDrawer();
        expect(element.querySelector('[data-lexicon-languages-picker]')).toBeNull();
        const labels = Array.from(element.querySelectorAll('label')).map(label => label.textContent);
        expect(labels.slice(labels.indexOf('All translations'), labels.indexOf('All translations') + 3)).toEqual(['All translations', 'German', 'French']);
    });

    it('many languages become a searchable list with All translations and a count of the chosen', async () =>
    {
        mockSettingsState.settings['languages.list'] = LOCALES.map(locale => ({ locale, active: true }));
        const element = await renderDrawer();
        const picker = element.querySelector('[data-lexicon-languages-picker]') as HTMLElement;
        expect(picker.textContent).toContain('13 of 13 languages chosen');
        expect(picker.querySelector('[data-multiselect-value]')?.textContent).toBe(LOCALES.join(','));

        const all = picker.querySelector('input[type="checkbox"]') as HTMLInputElement;
        await act(async () => { all.click(); });
        expect(picker.textContent).toContain('0 of 13 languages chosen');
        await act(async () => { all.click(); });
        expect(picker.textContent).toContain('13 of 13 languages chosen');
    });
});
