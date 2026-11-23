import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { MouseEvent as ReactMouseEvent } from 'react';

import { getWordPressLexiconTermsQueryOptions } from '@/shared/query-options/wordpress';
import { deleteWordPressLexiconTerm, type LexiconTerm } from '@/shared/api/wordpress';
import { applyLexiconNowMutationOptions } from '@/shared/mutation-options/admin';
import { getStaleTranslations } from '@/shared/api/admin';
import { getQuota } from '@/shared/api/quota';
import { quotaCostSentence } from '@/shared/lib/retranslationScope';
import { getLanguageNameFromLocale } from '@/shared/lib/languages';
import { ConfirmDialog } from '@/shared/components/confirmDialog';
import { useConfirmDialog } from '@/shared/components/confirmDialog/useConfirmDialog';

import { LexiconTable, type LexiconRow } from '@/apps/admin/components/Lexicon/LexiconTable';
import { AddLexiconDrawer } from '@/apps/admin/components/Lexicon/AddLexiconDrawer';
import { LexiconCandidates } from '@/apps/admin/components/Lexicon/Candidates';
import { PAGE_INSET, PageBody, PageHeader } from '@/apps/admin/components/PageLayout';
import { siteScanSuggestionsQueryOptions } from '@/shared/query-options/siteScanSuggestions';
import { managerCan } from '@/shared/lib/access';

export const Lexicon = () =>
{
    const queryClient = useQueryClient();
    const [isDrawerOpen, setIsDrawerOpen] = useState(false);
    const [drawerContext, setDrawerContext] = useState<'add' | 'edit'>('add');
    const [selectedTerm, setSelectedTerm] = useState<LexiconTerm | null>(null);

    // The Dashboard's empty Lexicon card links here with #add to open the drawer at once.
    useEffect(() =>
    {
        if (window.location.hash !== '#add') return;
        window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
        setDrawerContext('add');
        setSelectedTerm(null);
        setIsDrawerOpen(true);
    }, []);
    const [page, setPage] = useState(1);
    const perPage = 10;
    const [applyNotice, setApplyNotice] = useState<string | null>(null);
    const { requestConfirmation, confirmDialogProps } = useConfirmDialog();

    const termsQuery = useQuery({
        ...getWordPressLexiconTermsQueryOptions(perPage, page),
        placeholderData: previous => previous,
    });
    const [lastTerms, setLastTerms] = useState<typeof termsQuery.data>(undefined);
    useEffect(() =>
    {
        if (termsQuery.isSuccess && !termsQuery.isPlaceholderData) setLastTerms(termsQuery.data);
    }, [termsQuery.data, termsQuery.isSuccess, termsQuery.isPlaceholderData]);
    const lexiconTermsResponse = termsQuery.data ?? lastTerms;
    const { isFetching } = termsQuery;

    const { data: stale } = useQuery({
        queryKey: ['getStaleTranslations'],
        queryFn: getStaleTranslations,
        refetchInterval: 5000,
    });
    const refill = stale?.refill;
    const wasRefilling = useRef(false);
    useEffect(() => {
        if (!refill) return;
        if (wasRefilling.current && refill.pending === 0 && refill.failed === 0) {
            setApplyNotice(__('Translations now use your current terms.', 'translate'));
        }
        wasRefilling.current = refill.pending > 0;
    }, [refill?.pending, refill?.failed]);
    const staleLexicon = stale?.lexicon ?? {};
    const stalePages = Object.values(staleLexicon).reduce((sum, count) => sum + count, 0);
    const staleLocales = Object.keys(staleLexicon);
    // Three names read; past that the count says more than a list would.
    const staleLanguages = staleLocales.length > 3
        /* translators: %d: number of languages. */
        ? sprintf(_n('%d language', '%d languages', staleLocales.length, 'translate'), staleLocales.length)
        : staleLocales.map(locale => getLanguageNameFromLocale(locale)).join(', ');

    const applyLexiconMutation = useMutation({
        ...applyLexiconNowMutationOptions(),
        onSuccess: async (result) => {
            setApplyNotice(
                result.requeued > 0
                    /* translators: %s: number of pages. */
                    ? sprintf(__('%s pages are being translated again with the current terms.', 'translate'), result.requeued.toLocaleString())
                    : __('No additional pages were queued. Current progress is shown below.', 'translate')
            );
            await queryClient.invalidateQueries({ queryKey: ['getStaleTranslations'] });
        },
        onError: () => {
            setApplyNotice(__('The retranslation could not be queued. Try again in a moment.', 'translate'));
        },
    });

    const handleApplyLexicon = async () =>
    {
        setApplyNotice(null);
        const quota = await getQuota().catch(() => null);
        const message = sprintf(
            /* translators: 1: number of pages, 2: language names, 3: the quota sentence. */
            __('%1$s pages in %2$s were translated before the latest lexicon change. %3$s', 'translate'),
            stalePages.toLocaleString(),
            staleLanguages,
            quotaCostSentence({ pages: stalePages, languages: 1 }, quota)
        );
        const confirmed = await requestConfirmation({
            title: __('Retranslate with the current terms?', 'translate'),
            message,
            confirmLabel: __('Retranslate', 'translate'),
            tone: 'proceed',
        });
        if (confirmed) {
            applyLexiconMutation.mutate();
        }
    };

    const { mutate: deleteLexiconTerm, isPending: isDeleting } = useMutation({
        mutationFn: (id: number) => deleteWordPressLexiconTerm(id),
        onSuccess: async (_data, deletedId) => {
            void queryClient.invalidateQueries({ queryKey: siteScanSuggestionsQueryOptions.queryKey });
            if (selectedTerm?.id === deletedId) {
                setSelectedTerm(null);
                setIsDrawerOpen(false);
            }

            const itemsOnPage = lexiconTermsResponse?.items?.length ?? 0;
            if (itemsOnPage <= 1 && page > 1) {
                setPage((current) => Math.max(1, current - 1));
            }

            await queryClient.invalidateQueries({ queryKey: ['getWordPressLexiconTerms'] });
        }
    });

    const rows: LexiconRow[] = (lexiconTermsResponse?.items ?? []).map((item) => ({
        id: item.id,
        term: item.term,
        languages: item.languages,
        categories: item.categories.map((category) => category.name)
    }));

    const pagination = lexiconTermsResponse?.pagination;

    const paginationButton = useRef<HTMLButtonElement | null>(null);
    const paginationAnnouncement = pagination ? sprintf(
        /* translators: 1: current page, 2: total pages, 3: total terms. */
        __('Page %1$d of %2$d (%3$d terms)', 'translate'),
        pagination.page, Math.max(1, pagination.total_pages), pagination.total
    ) : '';
    const lastPaginationAnnouncement = useRef('');
    useEffect(() =>
    {
        if (!isFetching) lastPaginationAnnouncement.current = paginationAnnouncement;
    }, [paginationAnnouncement, isFetching]);
    useEffect(() =>
    {
        const button = paginationButton.current;
        if (!button || isFetching) return;
        paginationButton.current = null;
        const active = document.activeElement;
        if (active !== button && active !== document.body) return;
        if (!pagination || !button.isConnected || button.disabled)
        {
            document.getElementById('lexicon-terms-results')?.focus();
        }
        else if (active === document.body) button.focus();
    });

    const handleDelete = async (id: number | string) =>
    {
        if (isDeleting) {
            return;
        }

        const term = rows.find((row) => row.id === Number(id))?.term ?? '';

        const confirmed = await requestConfirmation({
            /* translators: %s: lexicon term. */
            title: sprintf(__("Delete the term '%s'?", 'translate'), term),
            message: __('This removes the term and its translations from your lexicon.', 'translate'),
            confirmLabel: __('Delete', 'translate'),
            isDestructive: true,
        });

        if (!confirmed) {
            return;
        }

        deleteLexiconTerm(Number(id));
    };

    return (
        <div className="flex flex-col">
            <PageHeader
                title={__('Lexicon', 'translate')}
                description={__('Manage the lexicon of your website', 'translate')}
                actions={(
                    <>
                        <Button variant='primary' className='rounded-sm! w-fit' onClick={() => {
                            setDrawerContext('add');
                            setSelectedTerm(null);
                            setIsDrawerOpen(true);
                        }}>{__('Add term', 'translate')}</Button>
                        {stalePages > 0 && managerCan().retranslate && (
                            <Button
                                variant='secondary'
                                className='rounded-sm! w-fit'
                                disabled={applyLexiconMutation.isPending}
                                isBusy={applyLexiconMutation.isPending}
                                onClick={() => { void handleApplyLexicon(); }}
                            >
                                {applyLexiconMutation.isPending ? __('Queueing…', 'translate') : __('Retranslate with current terms', 'translate')}
                            </Button>
                        )}
                    </>
                )}
            />

            <p className={`-mt-2 text-sm text-translatewp-muted ${PAGE_INSET}`}>
                {__('Saving a term refreshes translations in the background. This can update every translated page in your translation languages and counts toward your translation usage.', 'translate')}
            </p>
            {Boolean(refill?.pending) && (
                <p className={`text-sm text-translatewp-muted ${PAGE_INSET}`} role="status">
                    {sprintf(
                        /* translators: %d: remaining page translations. */
                        __('Still translating with your current terms: %d page translations remaining.', 'translate'),
                        refill?.pending ?? 0
                    )}
                </p>
            )}
            {Boolean(refill?.failed) && (
                <p className={`text-sm text-translatewp-muted ${PAGE_INSET}`} role="alert">
                    {sprintf(
                        /* translators: %d: failed page translations. */
                        __('%d page translations could not be updated. Review and retry the failed pages in the Dashboard.', 'translate'),
                        refill?.failed ?? 0
                    )}
                </p>
            )}
            {stalePages > 0 && !applyNotice && (
                <p className={`-mt-2 text-sm text-translatewp-muted ${PAGE_INSET}`} role="status">
                    {sprintf(
                        /* translators: 1: number of pages, 2: language names. */
                        __('%1$s translated pages in %2$s still use the previous terms. The background update starts shortly; you can start it now.', 'translate'),
                        stalePages.toLocaleString(),
                        staleLanguages
                    )}
                </p>
            )}

            {applyNotice && (
                <p className={`-mt-2 text-sm text-translatewp-muted ${PAGE_INSET}`} role="status">{applyNotice}</p>
            )}

            <PageBody className="gap-8 pt-4">
                <LexiconCandidates />

                <section
                    id="lexicon-terms-results"
                    aria-labelledby="lexicon-terms-heading"
                    tabIndex={-1}
                    aria-busy={isFetching}
                    className="flex flex-col gap-8"
                >
                    <h3 id="lexicon-terms-heading" className="screen-reader-text">
                        {__('Lexicon terms', 'translate')}
                    </h3>
                    <LexiconTable
                        rows={rows}
                        onAdd={() => {
                            setDrawerContext('add');
                            setSelectedTerm(null);
                            setIsDrawerOpen(true);
                        }}
                        onEdit={(id) => {
                            const termToEdit = (lexiconTermsResponse?.items ?? []).find((item) => item.id === Number(id)) ?? null;
                            setSelectedTerm(termToEdit);
                            setDrawerContext('edit');
                            setIsDrawerOpen(true);
                        }}
                        onDelete={handleDelete}
                    />
                    {termsQuery.isError && (
                        <div role="alert">
                            <p>{__('Terms could not be loaded. Try again.', 'translate')}</p>
                            <Button variant="secondary" className="rounded-sm!" onClick={() => void termsQuery.refetch()}>
                                {__('Retry', 'translate')}
                            </Button>
                        </div>
                    )}
                    <span className="screen-reader-text" role="status" aria-live="polite" aria-atomic="true">
                        {isFetching ? lastPaginationAnnouncement.current : paginationAnnouncement}
                    </span>
                    {pagination && (
                        <nav
                            className="flex flex-wrap items-center justify-between gap-4"
                            aria-label={__('Lexicon terms pages', 'translate')}
                        >
                            <span className="text-sm text-translatewp-muted">{paginationAnnouncement}</span>
                            <div className="flex items-center gap-2">
                                <Button
                                    variant="secondary" type="button" className="rounded-sm! min-w-20! justify-center"
                                    aria-label={__('Previous page of lexicon terms', 'translate')}
                                    aria-controls="lexicon-terms-results"
                                    disabled={!pagination?.has_prev || isFetching}
                                    onClick={(event: ReactMouseEvent<HTMLButtonElement>) =>
                                    {
                                        paginationButton.current = event.currentTarget;
                                        setPage(Math.max(1, (pagination?.page ?? 1) - 1));
                                    }}
                                >
                                    {__('Previous', 'translate')}
                                </Button>
                                <Button
                                    variant="secondary" type="button" className="rounded-sm! min-w-20! justify-center"
                                    aria-label={__('Next page of lexicon terms', 'translate')}
                                    aria-controls="lexicon-terms-results"
                                    disabled={!pagination?.has_next || isFetching}
                                    onClick={(event: ReactMouseEvent<HTMLButtonElement>) =>
                                    {
                                        paginationButton.current = event.currentTarget;
                                        setPage((pagination?.page ?? 1) + 1);
                                    }}
                                >
                                    {__('Next', 'translate')}
                                </Button>
                            </div>
                        </nav>
                    )}
                </section>
            </PageBody>

            <AddLexiconDrawer
                isDrawerOpen={isDrawerOpen}
                setIsDrawerOpen={setIsDrawerOpen}
                onSaved={() => {
                    void queryClient.invalidateQueries({ queryKey: siteScanSuggestionsQueryOptions.queryKey });
                }}
                drawerContext={drawerContext}
                editingTerm={selectedTerm}
            />

            <ConfirmDialog {...confirmDialogProps} />
        </div>
    );
}
