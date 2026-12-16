import { loadAddress } from '@/shared/lib/loadAddress';

describe('loading an address', () =>
{
    afterEach(() => window.history.replaceState(null, '', '/'));

    it('adds a history entry for a move the visitor chose', () =>
    {
        const entries = window.history.length;
        loadAddress('#chosen');

        expect(window.location.hash).toBe('#chosen');
        expect(window.history.length).toBe(entries + 1);
    });

    it('replaces the history entry for a move the page decided', () =>
    {
        const entries = window.history.length;
        loadAddress('#decided', true);

        expect(window.location.hash).toBe('#decided');
        expect(window.history.length).toBe(entries);
    });
});
