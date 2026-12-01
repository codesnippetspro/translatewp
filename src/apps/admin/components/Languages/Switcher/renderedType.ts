import type { SwitcherType } from '@/apps/admin/stores/settingsStore';
import { getProState, isProActive } from '@/shared/lib/pro/proState';

/**
 * The type the site renders: a stored Side tab is the dropdown while Pro is
 * not active, as on the public site. The stored value is kept for a renewal.
 */
export const renderedSwitcherType = (type: SwitcherType): SwitcherType =>
    type === 'side_tab' && !isProActive(getProState()) ? 'dropdown' : type;

/** A Pro placement in the page turns a stored Side tab into the dropdown, on the site and so in the preview. */
export const sitePlacedInPage = (switcher: { type: SwitcherType; inline_placement?: unknown }): boolean =>
    switcher.type === 'side_tab' && Boolean(switcher.inline_placement) && isProActive(getProState());
