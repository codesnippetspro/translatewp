import type { LexiconRefreshPlan, LexiconRefreshRun, LexiconRefreshStatus } from '@/shared/api/admin';
import { lexiconRefreshNextAction, lexiconRefreshOffer, lexiconRefreshProgress } from '@/shared/lib/lexiconRefresh';

const plan = (over: Partial<LexiconRefreshPlan> = {}): LexiconRefreshPlan => ({
    id: 'p1', state: 'found', texts: 120, pages: 40, languages: 6, translations: 700, rows: 0, lookedAt: 900, wide: '', scope: 'terms', more: false,
    sentence: 'This change affects 120 texts on 40 pages in 6 languages.', ...over,
});
const run = (over: Partial<LexiconRefreshRun> = {}): LexiconRefreshRun => ({ id: 'r1', state: 'sending', scope: 'terms', translations: 700, sent: 210, wide: '', ...over });
const status = (over: Partial<LexiconRefreshStatus> = {}): LexiconRefreshStatus => ({ engine: true, plan: null, run: null, ...over });

describe('Lexicon refresh wording', () =>
{
    it('says nothing when the engine does not run the refresh', () =>
    {
        expect(lexiconRefreshOffer(status({ engine: false, plan: plan() }))).toBeNull();
        expect(lexiconRefreshProgress(status({ engine: false, run: run() }))).toBeNull();
    });

    it('offers the button only once the count is final and something needs it', () =>
    {
        expect(lexiconRefreshOffer(status({ plan: plan({ state: 'walking', sentence: 'Finding the texts' }) }))?.canConfirm).toBe(false);
        expect(lexiconRefreshOffer(status({ plan: plan({ translations: 0, texts: 0 }) }))?.canConfirm).toBe(false);
        expect(lexiconRefreshOffer(status({ plan: plan() }))).toEqual({ planId: 'p1', sentence: 'This change affects 120 texts on 40 pages in 6 languages.', canConfirm: true, waitsForRun: false, wide: false });
        expect(lexiconRefreshOffer(status({ plan: plan({ wide: 'most', translations: 0, rows: 80 }) }))?.canConfirm).toBe(true);
    });

    it('a new proposal made while a refresh runs waits for it', () =>
    {
        const offer = lexiconRefreshOffer(status({ plan: plan(), run: run({ state: 'waiting' }) }));
        expect([offer?.canConfirm, offer?.waitsForRun]).toEqual([false, true]);
        expect(lexiconRefreshNextAction(status({ plan: plan(), run: run({ state: 'waiting' }) }))).toBeNull();
        expect(lexiconRefreshNextAction(status({ plan: plan() }))).toBe('This change affects 120 texts on 40 pages in 6 languages.');
    });

    it('tells how far a confirmed refresh has got', () =>
    {
        expect(lexiconRefreshProgress(status({ run: run() }))).toBe('Refreshing the texts: 210 of 700 translations queued.');
        expect(lexiconRefreshProgress(status({ run: run({ state: 'waiting', sent: 700 }) }))).toBe('Refreshing the texts: 700 translations are being made.');
        expect(lexiconRefreshProgress(status({ run: run({ state: 'settling', sent: 700 }) }))).toBe('Refreshing the texts: putting the new translations on your pages.');
        expect(lexiconRefreshProgress(status({ run: run({ state: 'done', sent: 700 }) }))).toBe('Refreshed 700 translations with the current terms.');
        expect(lexiconRefreshProgress(status({ run: run({ state: 'done', sent: 700, scope: 'all' }) }))).toBe('Refreshed 700 translations with the current settings.');
        expect(lexiconRefreshProgress(status({ plan: plan(), run: run({ state: 'done', sent: 700 }) }))).toBeNull();
        expect(lexiconRefreshProgress(status({ run: run({ state: 'done', wide: 'many', translations: 80, sent: 80 }) }))).toBe('80 pages are being translated again.');
    });
});
