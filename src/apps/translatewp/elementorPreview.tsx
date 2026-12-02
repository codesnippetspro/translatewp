import { Component, createRoot, useState } from '@wordpress/element';
import type { Root } from 'react-dom/client';
import type { ReactNode } from 'react';

import { SwitcherView } from '@/apps/translatewp/SwitcherView';
import type { LanguageItem, PublicSwitcherSettings } from '@/apps/translatewp/types';

export const PREVIEW_HOST = '[data-twp-elementor-preview]';
const STAND_IN = '.twp-elementor-standin';

export type ElementorPreviewData = { languages: LanguageItem[]; switcher: PublicSwitcherSettings };

// A render error leaves the labelled stand-in in place, which is what the editor showed before this bundle.
class KeepStandIn extends Component<{ onFailed: () => void; children: ReactNode }, { failed: boolean }>
{
    public state = { failed: false };

    public static getDerivedStateFromError = () => ({ failed: true });

    public componentDidCatch = (): void => this.props.onFailed();

    public render = () => (this.state.failed ? null : this.props.children);
}

// The switcher as visitors see it, drawn read-only: it opens and closes, and choosing a language changes nothing.
const EditorSwitcher = ({ data }: { data: ElementorPreviewData }) =>
{
    const [isOpen, setIsOpen] = useState(false);
    const languages = data.languages.filter(language => language.active);
    const selectedLocale = languages.find(language => language.default)?.locale ?? languages[0]?.locale ?? '';
    const type = data.switcher.type === 'side_tab' ? 'dropdown' : data.switcher.type;

    return (
        <SwitcherView
            languages={languages}
            switcher={{ ...data.switcher, type }}
            selectedLocale={selectedLocale}
            isOpen={isOpen}
            notice={null}
            variant="inline"
            onOpenChange={setIsOpen}
            onLanguageSelect={() => setIsOpen(false)}
            onDismissNotice={() => {}}
        />
    );
};

const usable = (data: ElementorPreviewData | undefined): data is ElementorPreviewData =>
    Array.isArray(data?.languages) && data.languages.some(language => language.active) && typeof data.switcher === 'object' && data.switcher !== null;

// One root per host. A host Elementor drew away is unmounted, so its document listeners and state go with it.
const mounted = new Map<Element, Root>();

const releaseRemoved = (): void =>
{
    mounted.forEach((root, host) =>
    {
        if (host.isConnected) return;
        mounted.delete(host);
        root.unmount();
    });
};

// The preview shows the switcher and nothing else: no link in it, such as the branding line, may navigate.
const keepLinksInert = (target: HTMLElement): void =>
{
    const stop = (event: Event) => { if ((event.target as Element | null)?.closest('a')) event.preventDefault(); };
    target.addEventListener('click', stop, true);
    target.addEventListener('auxclick', stop, true);
};

// The branding line follows the setting the server resolved for the site's plan.
const honourBranding = (data: ElementorPreviewData): void =>
{
    if (data.switcher.hide_branding !== true) return;
    const context = (window.TranslateWP?.context ?? {}) as NonNullable<Window['TranslateWP']>['context'];
    window.TranslateWP = { ...(window.TranslateWP ?? {}), context: { ...context, orbital: true } } as Window['TranslateWP'];
};

export const mountPreviews = (scope: ParentNode, data: ElementorPreviewData | undefined): number =>
{
    releaseRemoved();
    if (!usable(data)) return 0;
    honourBranding(data);
    let count = 0;
    scope.querySelectorAll<HTMLElement>(PREVIEW_HOST).forEach(host =>
    {
        if (mounted.has(host)) return;
        const target = document.createElement('span');
        target.className = 'twp-elementor-live';
        keepLinksInert(target);
        host.appendChild(target);
        const standIn = host.querySelector<HTMLElement>(STAND_IN);
        const failed = () => { target.remove(); if (standIn) standIn.style.display = ''; };
        if (standIn) standIn.style.display = 'none';
        const root = createRoot(target);
        mounted.set(host, root);
        root.render(<KeepStandIn onFailed={failed}><EditorSwitcher data={data} /></KeepStandIn>);
        count += 1;
    });
    return count;
};

// Elementor draws a widget's markup again whenever it changes, so new hosts are filled as they appear.
export const watchPreviews = (data: ElementorPreviewData | undefined): void =>
{
    mountPreviews(document, data);
    let queued = false;
    new MutationObserver(() =>
    {
        if (queued) return;
        queued = true;
        window.requestAnimationFrame(() => { queued = false; mountPreviews(document, data); });
    }).observe(document.body, { childList: true, subtree: true });
};
