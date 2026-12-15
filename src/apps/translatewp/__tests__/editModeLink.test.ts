import { loadAddress } from '@/shared/lib/loadAddress';

import { editMode, enterEditModeFromUrl, EDIT_MODE_PARAM } from '../editMode';

jest.mock('@/shared/lib/loadAddress', () => ({ loadAddress: jest.fn() }));

// Settings > Switcher links to the site with ?twp-edit=1 so an administrator
// lands on the page already in edit mode.
describe('the edit mode link from Settings', () =>
{
    beforeEach(() =>
    {
        editMode.set(false);
        window.history.replaceState(null, '', '/');
    });

    it('uses the twp-edit query parameter', () =>
    {
        expect(EDIT_MODE_PARAM).toBe('twp-edit');
    });

    it('a manager arriving with ?twp-edit=1 starts in edit mode and the parameter is removed', () =>
    {
        window.history.replaceState(null, '', '/about/?twp-edit=1&keep=yes#top');
        enterEditModeFromUrl(true);

        expect(editMode.get()).toBe(true);
        expect(window.location.search).toBe('?keep=yes');
        expect(window.location.pathname).toBe('/about/');
        expect(window.location.hash).toBe('#top');
    });

    it('a visitor with the same link never enters edit mode', () =>
    {
        window.history.replaceState(null, '', '/?twp-edit=1');
        enterEditModeFromUrl(false);

        expect(editMode.get()).toBe(false);
    });

    it('a manager without the parameter stays out of edit mode', () =>
    {
        enterEditModeFromUrl(true);

        expect(editMode.get()).toBe(false);
    });
});

describe('edit mode on a page the site translated', () =>
{
    afterEach(() =>
    {
        delete (window as { TranslateWP?: unknown }).TranslateWP;
        jest.mocked(loadAddress).mockClear();
        editMode.set(false);
    });

    it('loads a translated page again as written, with the edit parameter, instead of editing the translation', () =>
    {
        (window as { TranslateWP?: unknown }).TranslateWP = { context: { server_translates: true, requested_locale: 'de' } };
        window.history.replaceState(null, '', '/de/about/?keep=yes');
        editMode.set(true);

        expect(editMode.get()).toBe(false);
        expect(loadAddress).toHaveBeenCalledWith('http://localhost/de/about/?keep=yes&twp-edit=1');
    });

    it('enters edit mode in place on the source language, which the site does not translate', () =>
    {
        (window as { TranslateWP?: unknown }).TranslateWP = { context: { server_translates: true, requested_locale: '' } };
        editMode.set(true);

        expect(editMode.get()).toBe(true);
        expect(loadAddress).not.toHaveBeenCalled();
    });

    it('enters edit mode in place on a page the browser translates', () =>
    {
        (window as { TranslateWP?: unknown }).TranslateWP = { context: { server_translates: false, requested_locale: 'de' } };
        editMode.set(true);

        expect(editMode.get()).toBe(true);
        expect(loadAddress).not.toHaveBeenCalled();
    });
});
