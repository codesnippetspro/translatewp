import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { jest } from '@jest/globals';

jest.mock('@wordpress/i18n', () => ({
    ...(jest.requireActual('@wordpress/i18n') as object),
    __: (text: string) => `T:${text}`,
}));

const mockSettingsState = {
    settings: {
        'translations.settings': {
            translate_all_content: false,
            post_types: [],
            categories: ['140'],
            preserve_html_attributes: false,
            translate_image_alt_tags: true,
            preserve_branded_terms: false,
            localized_date_time_formats: false,
            enable_units_conversion: false,
            translate_comments: true,
            translate_menus: true,
            translate_widgets: true,
            translate_protected_pages: false,
        },
    },
    setSetting: jest.fn(),
};

jest.mock('@/apps/admin/stores/settingsStore', () => ({
    useAdminSettingsStore: (selector: (state: unknown) => unknown) => selector(mockSettingsState),
}));

let mockCategories: { options: { label: string; value: string }[]; complete: boolean } = { options: [], complete: true };
jest.mock('@tanstack/react-query', () => ({
    useQuery: (options: { categories?: boolean }) => ({ data: options?.categories ? mockCategories : undefined }),
    useMutation: () => ({ mutate: () => {}, isPending: false }),
    useQueryClient: () => ({ invalidateQueries: () => {} }),
}));

jest.mock('@/shared/api/admin', () => ({
    getRetranslationEstimate: () => Promise.resolve(null),
    getStaleTranslations: () => Promise.resolve({ localizer: {} }),
}));
jest.mock('@/shared/mutation-options/admin', () => ({ applyLocalizerNowMutationOptions: () => ({}) }));
jest.mock('@/shared/query-options/wordpress', () => ({
    getWordPressPostTypesQueryOptions: {},
    getWordPressCategoriesQueryOptions: { categories: true },
}));

import { TranslationsSettings } from '@/apps/admin/components/Translations/Settings';

const categories = (count: number) => Array.from({ length: count }, (_, i) => ({ label: `Category ${i + 1}`, value: String(i + 1) }));
let container: HTMLDivElement;
let root: Root;

beforeEach(() =>
{
    (globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
});
afterEach(() =>
{
    act(() => root.unmount());
    container.remove();
});

const categoryBoxes = () => Array.from(container.querySelectorAll('label')).filter(label => /^Category \d+$/.test(label.textContent ?? ''));

test('a few categories stay a grid of checkboxes', () =>
{
    mockCategories = { options: categories(5), complete: true };
    act(() => root.render(<TranslationsSettings />));

    expect(categoryBoxes()).toHaveLength(5);
});

test('many categories become a searchable list that shows an excluded category beyond the first hundred', () =>
{
    mockCategories = { options: categories(150), complete: true };
    act(() => root.render(<TranslationsSettings />));

    expect(categoryBoxes()).toHaveLength(0);
    expect(container.querySelector('input[placeholder="T:Find a category"]')).not.toBeNull();
    expect(container.textContent).toContain('Category 140');
});

test('a site with more categories than are loaded says which ones the list holds', () =>
{
    mockCategories = { options: categories(5000), complete: false };
    act(() => root.render(<TranslationsSettings />));

    expect(container.textContent).toContain('T:Showing the first 5,000 categories, A to Z. Categories after them cannot be chosen here.');
});

test('a complete list has no such note', () =>
{
    mockCategories = { options: categories(150), complete: true };
    act(() => root.render(<TranslationsSettings />));

    expect(container.textContent).not.toContain('Showing the first');
});
