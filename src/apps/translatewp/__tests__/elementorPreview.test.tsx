import { TextEncoder } from 'util';

if (typeof globalThis.TextEncoder === 'undefined')
{
    globalThis.TextEncoder = TextEncoder as typeof globalThis.TextEncoder;
}

import { act } from 'react';

import { mountPreviews, type ElementorPreviewData } from '@/apps/translatewp/elementorPreview';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const data: ElementorPreviewData = {
    languages: [
        { locale: 'en', slug: 'en', active: true, default: true },
        { locale: 'it', slug: 'it', active: true, default: false },
        { locale: 'fr', slug: 'fr', active: false, default: false },
    ],
    switcher: { type: 'dropdown', trigger: 'name_flag', show_flag: true, native_names: true, regional_names: 'full' },
};

const page = (): HTMLElement =>
{
    document.body.innerHTML = '<div class="twp-elementor-switcher"><span data-twp-elementor-preview><span class="twp-elementor-standin">stand-in</span></span></div>';
    return document.body;
};

afterEach(() => { document.body.innerHTML = ''; });

test('the configured switcher replaces the stand-in', async () =>
{
    const scope = page();
    await act(async () => { mountPreviews(scope, data); });
    expect(scope.querySelector<HTMLElement>('.twp-elementor-standin')!.style.display).toBe('none');
    expect(scope.querySelector('.twp-elementor-live')!.textContent).toContain('English');
});

test('choosing a language in the preview changes nothing', async () =>
{
    const scope = page();
    const before = window.location.href;
    await act(async () => { mountPreviews(scope, data); });
    await act(async () => { scope.querySelector<HTMLElement>('.twp-elementor-live button')!.click(); });
    const option = Array.from(scope.querySelectorAll<HTMLElement>('.twp-elementor-live [role="option"], .twp-elementor-live a, .twp-elementor-live li button'))
        .find(node => /italiano/i.test(node.textContent ?? ''));
    expect(option).toBeDefined();
    await act(async () => { option!.click(); });
    expect(window.location.href).toBe(before);
    expect(document.cookie).not.toContain('translatewp');
    expect(scope.querySelector('.twp-elementor-live')!.textContent).toContain('English');
});

test('a host is filled once even when the page is scanned again', async () =>
{
    const scope = page();
    await act(async () => { mountPreviews(scope, data); });
    await act(async () => { mountPreviews(scope, data); });
    expect(scope.querySelectorAll('.twp-elementor-live').length).toBe(1);
});

test('without usable data the stand-in stays', async () =>
{
    const scope = page();
    await act(async () => { mountPreviews(scope, undefined); });
    await act(async () => { mountPreviews(scope, { languages: [], switcher: {} } as ElementorPreviewData); });
    expect(scope.querySelector<HTMLElement>('.twp-elementor-standin')!.style.display).toBe('');
    expect(scope.querySelector('.twp-elementor-live')).toBeNull();
});

test('a failure while drawing brings the stand-in back', async () =>
{
    const scope = page();
    const broken = { languages: data.languages, switcher: { ...data.switcher, padding: { toString: () => { throw new Error('no'); } } } } as unknown as ElementorPreviewData;
    const log = jest.spyOn(console, 'error').mockImplementation(() => {});
    await act(async () => { mountPreviews(scope, { ...broken, languages: [{ locale: 'en', active: true, default: true } as never, null as never] }); });
    log.mockRestore();
    expect(scope.querySelector<HTMLElement>('.twp-elementor-standin')!.style.display).toBe('');
    expect(scope.querySelector('.twp-elementor-live')).toBeNull();
});

test('no link in the preview navigates, the branding line included', async () =>
{
    const scope = page();
    await act(async () => { mountPreviews(scope, data); });
    await act(async () => { scope.querySelector<HTMLElement>('.twp-elementor-live button')!.click(); });
    const link = scope.querySelector<HTMLAnchorElement>('.twp-elementor-live a[href]');
    expect(link).not.toBeNull();
    const events = [new MouseEvent('click', { bubbles: true, cancelable: true }), new MouseEvent('auxclick', { bubbles: true, cancelable: true, button: 1 })];
    events.forEach(event => link!.dispatchEvent(event));
    expect(events.map(event => event.defaultPrevented)).toEqual([true, true]);
});

test('a host Elementor draws away is unmounted and its document handlers go with it', async () =>
{
    const added: string[] = [];
    const removed: string[] = [];
    const add = jest.spyOn(document, 'addEventListener').mockImplementation(((type: string) => { added.push(type); }) as never);
    const remove = jest.spyOn(document, 'removeEventListener').mockImplementation(((type: string) => { removed.push(type); }) as never);
    const scope = page();
    for (let i = 0; i < 5; i += 1)
    {
        await act(async () => { mountPreviews(scope, data); });
        scope.innerHTML = '<div class="twp-elementor-switcher"><span data-twp-elementor-preview><span class="twp-elementor-standin">stand-in</span></span></div>';
    }
    await act(async () => { mountPreviews(scope, data); });
    add.mockRestore();
    remove.mockRestore();
    const open = (type: string) => added.filter(name => name === type).length - removed.filter(name => name === type).length;
    expect(scope.querySelectorAll('.twp-elementor-live').length).toBe(1);
    expect(open('mousedown')).toBeLessThanOrEqual(1);
    expect(open('touchstart')).toBeLessThanOrEqual(1);
});

test('a branding line the server hid stays hidden in the preview', async () =>
{
    const scope = page();
    await act(async () => { mountPreviews(scope, { ...data, switcher: { ...data.switcher, hide_branding: true } }); });
    await act(async () => { scope.querySelector<HTMLElement>('.twp-elementor-live button')!.click(); });
    expect(scope.querySelector('.twp-elementor-live')!.textContent).not.toContain('by TranslateWP');
});
