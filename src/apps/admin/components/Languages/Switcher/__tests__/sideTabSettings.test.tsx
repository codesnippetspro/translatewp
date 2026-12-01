import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';

import { LanguagesSwitcher } from '@/apps/admin/components/Languages/Switcher';
import { useAdminSettingsStore } from '@/apps/admin/stores/settingsStore';

jest.mock('@tanstack/react-query', () => ({
    queryOptions: (options: unknown) => options,
    useQuery: () => ({ data: undefined }),
    useMutation: () => ({ mutate: () => {}, isPending: false }),
    useQueryClient: () => ({ invalidateQueries: async () => {} }),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root | null = null;

const render = async (): Promise<HTMLElement> =>
{
    const container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await act(async () => { root?.render(<LanguagesSwitcher />); });
    return container;
};

const switcher = () => useAdminSettingsStore.getState().settings['languages.switcher'];
const typeCards = (container: HTMLElement) => Array.from(container.querySelectorAll<HTMLInputElement>('[data-option-cards="switcher-type"] input[type="radio"]'));
const sideTabCard = (container: HTMLElement) => typeCards(container).find(card => card.getAttribute('aria-label') === 'Side tab') as HTMLInputElement;

const setPro = (active: boolean) =>
{
    (window as unknown as { translatewpPro?: unknown }).translatewpPro = active
        ? { connected: true, entitled: true, installed: true, active: true, version: '1.0.0', upgradeUrl: '' }
        : { connected: true, entitled: false, installed: false, active: false, version: '', upgradeUrl: '' };
};

const store = (patch: Record<string, unknown>) =>
    useAdminSettingsStore.getState().setSetting('languages.switcher', previous => ({ ...previous, ...patch }));

afterEach(async () =>
{
    await act(async () => { root?.unmount(); });
    root = null;
    document.body.innerHTML = '';
});

describe('Settings, Switcher: the Side tab', () =>
{
    it('is the third switcher type; with Pro it is chosen like the others', async () =>
    {
        setPro(true);
        store({ type: 'dropdown', side_tab_position: null, floating_position: null });
        const container = await render();

        expect(typeCards(container).map(card => card.getAttribute('aria-label'))).toEqual([
            expect.stringContaining('Dropdown'), expect.stringContaining('Native dropdown'), expect.stringContaining('Side tab'),
        ]);
        expect(sideTabCard(container).parentElement?.textContent).toContain('Placed switchers stay dropdowns.');
        await act(async () => { sideTabCard(container).click(); });
        expect(switcher().type).toBe('side_tab');
    });

    it('without Pro it is locked with the Pro marker and cannot be chosen', async () =>
    {
        setPro(false);
        store({ type: 'dropdown' });
        const container = await render();

        const lock = container.querySelector('[data-option-cards="switcher-type"] button[aria-label*="side tab"]')?.parentElement as HTMLElement;
        expect(lock.parentElement?.parentElement?.querySelector('button[title="Upgrade to PRO"]')?.textContent).toBe('Pro');
        expect(lock.querySelector('button[aria-label*="side tab"]')).not.toBeNull();
        expect(sideTabCard(container).disabled).toBe(true);
        await act(async () => { sideTabCard(container).click(); });
        expect(switcher().type).toBe('dropdown');
    });

    it('says the switcher offset does not apply, and the preview draws a tab on the edge', async () =>
    {
        setPro(true);
        store({ type: 'side_tab', side_tab_position: null });
        const container = await render();

        expect(container.querySelector('[data-size-offset]')?.getAttribute('aria-disabled')).toBe('true');
        expect(container.textContent).toContain('The side tab sits on the screen edge, so the offset does not apply.');
        const tab = container.querySelector('[data-twp-switcher-preview] .twp-side-tab');
        expect(tab?.getAttribute('data-preview')).toBe('true');
    });

    it('names the edge in Preview, and Reset puts back only the side tab', async () =>
    {
        setPro(true);
        const floating = { anchor: 'bottom-left', x: 4, y: 5 };
        store({ type: 'side_tab', side_tab_position: null, floating_position: floating });
        let container = await render();
        expect(container.textContent).toContain('Current position: bottom edge, the default.');
        await act(async () => { root?.unmount(); });

        store({ side_tab_position: { edge: 'left', offset: 30 } });
        container = await render();
        expect(container.textContent).toContain('Current position: left edge, where you placed it in edit mode.');
        const reset = Array.from(container.querySelectorAll('button')).find(button => button.textContent === 'Reset position') as HTMLButtonElement;
        await act(async () => { reset.click(); });
        expect(switcher().side_tab_position).toBeNull();
        expect(switcher().floating_position).toEqual(floating);
    });

    it('after a lapse shows what the site renders, the dropdown, and keeps the stored Side tab', async () =>
    {
        setPro(false);
        store({ type: 'side_tab', side_tab_position: { edge: 'left', offset: 40 }, floating_position: null });
        const container = await render();

        expect(typeCards(container).map(card => card.checked)).toEqual([true, false, false]);
        expect(container.querySelector('[data-twp-switcher-preview] .twp-side-tab')).toBeNull();
        expect(container.textContent).toContain('Current position: Top right, the default.');
        expect(container.querySelector('[data-size-offset]')?.getAttribute('aria-disabled')).toBeNull();
        expect(switcher().type).toBe('side_tab');
    });
});

describe('Settings, Switcher: a Side tab with a placement in the page', () =>
{
    const placement = { kind: 'zone', zone: 'header' };

    it('shows the placement, the dropdown in the preview and a note, as the site does', async () =>
    {
        setPro(true);
        store({ type: 'side_tab', inline_placement: placement });
        const container = await render();

        expect(container.querySelector('[data-twp-where-it-shows]')?.getAttribute('data-twp-placed')).toBe('true');
        expect(container.querySelector('[data-twp-placed-current]')?.textContent).toContain('Current: Header');
        expect(container.querySelector('[data-twp-placement-details]')?.hasAttribute('open')).toBe(true);
        expect(container.querySelector('[data-twp-switcher-preview] .twp-side-tab')).toBeNull();
        expect(container.querySelector('[data-twp-switcher-preview] .twp-inline')).not.toBeNull();
        expect(container.querySelector('[data-twp-side-tab-placed]')).not.toBeNull();
    });

    it('leaves the Side tab alone once the placement is gone', async () =>
    {
        setPro(true);
        store({ type: 'side_tab', inline_placement: null });
        const container = await render();

        expect(container.querySelector('[data-twp-where-it-shows]')?.hasAttribute('data-twp-placed')).toBe(false);
        expect(container.querySelector('[data-twp-side-tab-placed]')).toBeNull();
        expect(container.querySelector('[data-twp-switcher-preview] .twp-side-tab')).not.toBeNull();
    });

    it('says no switcher shows on pages without the spot when that is the setting', async () =>
    {
        setPro(true);
        store({ type: 'dropdown', inline_placement: placement, anchor_fallback: 'none' });
        const container = await render();

        expect(container.querySelector('[data-twp-placed-current]')?.textContent).toContain('show no switcher');
    });

    it('still shows the placement when Pro has lapsed, as the site keeps it', async () =>
    {
        setPro(false);
        store({ type: 'dropdown', inline_placement: placement, anchor_fallback: 'floating' });
        const container = await render();

        expect(container.querySelector('[data-twp-where-it-shows]')?.getAttribute('data-twp-placed')).toBe('true');
    });
});
