import { __, _n, sprintf } from '@wordpress/i18n';

import { getLexiconRefresh, type LexiconRefreshStatus } from '@/shared/api/admin';

export const LEXICON_REFRESH_QUERY_KEY = ['getLexiconRefresh'] as const;

const BUSY_POLL_MS = 5000;
const IDLE_POLL_MS = 30000;

const running = (status?: LexiconRefreshStatus | null): boolean =>
    !!status?.run && status.run.state !== 'done';

export const lexiconRefreshQueryOptions = () => ({
    queryKey: LEXICON_REFRESH_QUERY_KEY,
    queryFn: getLexiconRefresh,
    refetchInterval: (query: { state: { data?: LexiconRefreshStatus } }) =>
        query.state.data?.plan?.state === 'walking' || running(query.state.data) ? BUSY_POLL_MS : IDLE_POLL_MS,
});

/** Whether a change of terms, tone, brief, model or formats is proposed as a refresh the owner confirms later, instead of asked about first. */
export const engineRefreshes = async (): Promise<boolean> =>
    (await getLexiconRefresh().catch(() => null))?.engine === true;

export type LexiconRefreshOffer = {
    planId: string;
    sentence: string;
    canConfirm: boolean;
    waitsForRun: boolean;
    wide: boolean;
};

export const lexiconRefreshOffer = (status?: LexiconRefreshStatus | null): LexiconRefreshOffer | null =>
{
    const plan = status?.engine ? status.plan : null;
    if (!plan) return null;

    const wide = plan.wide !== '';
    const something = plan.state === 'found' && (wide || plan.translations > 0);

    return {
        planId: plan.id,
        sentence: plan.sentence,
        canConfirm: something && !running(status),
        waitsForRun: something && running(status),
        wide,
    };
};

export const lexiconRefreshProgress = (status?: LexiconRefreshStatus | null): string | null =>
{
    const run = status?.engine ? status.run : null;
    if (!run) return null;
    const total = run.translations;

    if (run.wide !== '') {
        return run.state === 'done' && !status?.plan
            /* translators: %s: number of pages, counted once per language. */
            ? sprintf(_n('%s page is being translated again.', '%s pages are being translated again.', total, 'translate'), total.toLocaleString())
            : null;
    }

    switch (run.state) {
        case 'sending':
            /* translators: 1: translations queued so far, 2: translations in all. */
            return sprintf(__('Refreshing the texts: %1$s of %2$s translations queued.', 'translate'), run.sent.toLocaleString(), total.toLocaleString());
        case 'waiting':
            /* translators: %s: number of translations. */
            return sprintf(_n('Refreshing the texts: %s translation is being made.', 'Refreshing the texts: %s translations are being made.', total, 'translate'), total.toLocaleString());
        case 'settling':
            return __('Refreshing the texts: putting the new translations on your pages.', 'translate');
        default:
            if (status?.plan) return null;
            return run.scope === 'all'
                /* translators: %s: number of translations. */
                ? sprintf(_n('Refreshed %s translation with the current settings.', 'Refreshed %s translations with the current settings.', run.sent, 'translate'), run.sent.toLocaleString())
                /* translators: %s: number of translations. */
                : sprintf(_n('Refreshed %s translation with the current terms.', 'Refreshed %s translations with the current terms.', run.sent, 'translate'), run.sent.toLocaleString());
    }
};

export const lexiconRefreshNextAction = (status?: LexiconRefreshStatus | null): string | null =>
{
    const offer = lexiconRefreshOffer(status);

    return offer?.canConfirm ? offer.sentence : null;
};
