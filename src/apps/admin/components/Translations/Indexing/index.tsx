import { useAdminSettingsStore } from '@/apps/admin/stores/settingsStore';
import { getCountryFlagFromLocale, getLanguageNameFromLocale } from '@/shared/lib/languages';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Button, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { CircleCheck, Search, X } from 'lucide-react';

import {
    defaultLocale,
    runExtractionLoop,
    runReadSiteAgain,
    searchContent,
    setPins,
    syncNow,
    type ExtractionProgress,
    type IndexPhase,
    type IndexStatus,
    type PageCountUnit,
    type PinnedObject,
    type SearchResult,
} from '@/apps/admin/components/Translations/Indexing/extractionDriver';
import { fetchSharedIndexStatus } from '@/apps/admin/components/Translations/Indexing/sharedStatusRequest';
import { elapsedLabel, indexFailureMessage, indexProgressMessage } from '@/apps/admin/components/Translations/Indexing/indexProgressMessage';
import { ScheduledTasksLateNotice } from '@/apps/admin/components/Translations/Indexing/ScheduledTasksLateNotice';
import { ScanProgressBar } from '@/shared/components/ScanProgressBar';
import { RetranslatePages } from '@/apps/admin/components/Translations/Indexing/RetranslatePages';
import { SearchEngineOutcomes } from '@/apps/admin/components/Translations/Indexing/SearchEngineOutcomes';
import { useTranslationReadiness } from '@/shared/hooks/useTranslationReadiness';
import { ConfirmDialog } from '@/shared/components/confirmDialog';
import { useConfirmDialog } from '@/shared/components/confirmDialog/useConfirmDialog';
import { Table, TableCell, TableHeaderRow, TableRow } from '@/shared/components/form/table';
import { useFullList } from '@/shared/components/fullList';

const STATUS_POLL_MS = 5000;
const WAITING_READ_RETRY_MS = 30000;

const languageName = (locale: string) => getLanguageNameFromLocale(locale) || locale;
const pagesLeft = (count: { ready?: number; readyTotal?: number; total: number }) => (count.readyTotal ?? count.total) - (count.ready ?? 0);

export const LanguagesIndexing = () =>
{
    const liveStatus = useTranslationReadiness();
    const { requestConfirmation, confirmDialogProps } = useConfirmDialog();
    const [status, setStatus] = useState<IndexStatus | null>(null);
    useEffect(() => { if (liveStatus) setStatus(liveStatus); }, [liveStatus]);
    const [statusFailed, setStatusFailed] = useState(false);
    const [isSyncing, setIsSyncing] = useState(false);
    const [isRunning, setIsRunning] = useState(false);
    const [phase, setPhase] = useState<IndexPhase | 'idle'>('idle');
    const [totalPages, setTotalPages] = useState(0);
    const [totalUnit, setTotalUnit] = useState<PageCountUnit>('pages');
    const [progress, setProgress] = useState<ExtractionProgress | null>(null);
    // Seconds since the read run started, shown next to the progress
    // line while the run is live so a slow host never looks stuck.
    const [elapsedSeconds, setElapsedSeconds] = useState(0);
    const [pins, setPinsState] = useState<PinnedObject[]>([]);
    const [searchResults, setSearchResults] = useState<SearchResult[]>([]);
    const [filterValue, setFilterValue] = useState('');
    const [isPinSelectOpen, setIsPinSelectOpen] = useState(false);
    const extractingRef = useRef(false);
    const waitingReadStartedAtRef = useRef(0);
    const waitingReadStoppedRef = useRef(false);
    const unknownWaitingReadRef = useRef(false);
    const waitingReadRunRef = useRef<Promise<void> | null>(null);
    const stopCountRef = useRef(0);
    const mountedRef = useRef(true);
    const pinSelectRef = useRef<HTMLDivElement | null>(null);

    useEffect(() =>
    {
        if (!isRunning)
        {
            return undefined;
        }
        const startedAt = Date.now();
        setElapsedSeconds(0);
        const timer = window.setInterval(() =>
        {
            setElapsedSeconds(Math.floor((Date.now() - startedAt) / 1000));
        }, 1000);
        return () => window.clearInterval(timer);
    }, [isRunning]);

    // A refresh asked for while a status request runs shares that request, also
    // across leaving and reopening the tab; one that finishes after the tab
    // closed starts none.
    const refreshStatus = async (): Promise<void> =>
    {
        if (!mountedRef.current)
        {
            return;
        }

        try
        {
            const nextStatus = await fetchSharedIndexStatus();
            if (!mountedRef.current)
            {
                return;
            }
            setStatus(nextStatus);
            setPinsState(nextStatus.pins ?? []);
            setStatusFailed(false);
        }
        catch
        {
            if (mountedRef.current)
            {
                setStatusFailed(true);
            }
        }
    };

    const handlePinSearch = async (term: string) =>
    {
        if (term.trim().length < 2)
        {
            setSearchResults([]);
            return;
        }

        try
        {
            setSearchResults(await searchContent(term));
        }
        catch
        {
            setSearchResults([]);
        }
    };

    useEffect(() =>
    {
        const timeout = window.setTimeout(() =>
        {
            void handlePinSearch(filterValue);
        }, 200);

        return () => window.clearTimeout(timeout);
    }, [filterValue]);

    useEffect(() =>
    {
        const handlePointerDown = (event: MouseEvent | TouchEvent) =>
        {
            if (!isPinSelectOpen || !pinSelectRef.current)
            {
                return;
            }

            if (!pinSelectRef.current.contains(event.target as Node))
            {
                setIsPinSelectOpen(false);
            }
        };

        document.addEventListener('mousedown', handlePointerDown);
        document.addEventListener('touchstart', handlePointerDown);

        return () =>
        {
            document.removeEventListener('mousedown', handlePointerDown);
            document.removeEventListener('touchstart', handlePointerDown);
        };
    }, [isPinSelectOpen]);

    const handleAddPin = async (value: string | null | undefined) =>
    {
        const objectId = value?.trim();
        if (!objectId || !/^[1-9]\d*$/.test(objectId) || pins.some(pin => pin.id === objectId)) return;

        try
        {
            const response = await setPins([...pins.map(pin => pin.id), objectId]);
            setPinsState(response.pins);
            setSearchResults([]);
            setFilterValue('');
            setIsPinSelectOpen(false);
        }
        catch
        {
            setStatusFailed(true);
        }
    };

    const handleRemovePin = async (objectId: string) =>
    {
        try
        {
            const response = await setPins(pins.filter(pin => pin.id !== objectId).map(pin => pin.id));
            setPinsState(response.pins);
        }
        catch
        {
            setStatusFailed(true);
        }
    };

    useEffect(() =>
    {
        mountedRef.current = true;
        let stopped = false;
        let timer: number | undefined;
        const poll = async () =>
        {
            await refreshStatus();
            if (!stopped)
            {
                timer = window.setTimeout(() => void poll(), STATUS_POLL_MS);
            }
        };
        void poll();

        return () =>
        {
            stopped = true;
            window.clearTimeout(timer);
            extractingRef.current = false;
            mountedRef.current = false;
        };
    }, []);

    const handleIndexSite = async () =>
    {
        // On a site that has been read, or while the status has not loaded and
        // that is unknown, a full re-read asks first and says what it does and
        // what it may cost.
        if (status === null || statusFailed || (status.read?.pages ?? 0) > 0)
        {
            const confirmed = await requestConfirmation({
                title: __('Read your whole site again?', 'translate'),
                message: __('Are you sure? Reading again goes through every page of your site again and sends it for translation into your translation languages. Text that has not changed costs nothing; new or changed text uses your translation allowance.', 'translate'),
                confirmLabel: __('Read my site again', 'translate'),
            });
            if (!confirmed) { return; }
        }

        // A read of waiting pages that started while the dialog was open
        // finishes first: one tab never runs two extraction loops. A Stop
        // pressed, or the tab closed, during that wait cancels this read too.
        const stopsBeforeWait = stopCountRef.current;
        while (waitingReadRunRef.current)
        {
            await waitingReadRunRef.current;
        }
        if (stopCountRef.current !== stopsBeforeWait || !mountedRef.current) { return; }

        // A full read covers whatever was waiting to be read.
        unknownWaitingReadRef.current = true;
        extractingRef.current = true;
        setIsRunning(true);
        setStatusFailed(false);
        setTotalPages(0);
        setTotalUnit('pages');
        setProgress({ processed: 0, failed: 0 });

        try
        {
            await runReadSiteAgain({
                shouldContinue: () => extractingRef.current,
                onStatus: setStatus,
                onPhase: setPhase,
                onProgress: setProgress,
                onTotal: (total, unit) => { setTotalPages(total); setTotalUnit(unit); },
                statusPolled: true,
            });
        }
        catch
        {
            setStatusFailed(true);
            setPhase('idle');
        }
        finally
        {
            extractingRef.current = false;
            setIsRunning(false);
            void refreshStatus();
        }
    };

    const handleReadWaitingPages = async () =>
    {
        waitingReadStartedAtRef.current = Date.now();
        extractingRef.current = true;
        setIsRunning(true);
        setStatusFailed(false);
        setPhase('fetching');
        setTotalPages(waitingReads);
        setTotalUnit('pages');
        setProgress({ processed: 0, failed: 0 });

        try
        {
            await runExtractionLoop(() => extractingRef.current, setProgress);
            setPhase('done');
        }
        catch
        {
            setStatusFailed(true);
            setPhase('idle');
        }
        finally
        {
            extractingRef.current = false;
            setIsRunning(false);
            void refreshStatus();
        }
    };

    // Pages queued to be read again, and language rows sent back to
    // extraction, are extracted as soon as this tab is open; a stopped or
    // unclaimable run is not retried in a loop. While the status cannot load,
    // what waits is unknown, so the tab claims whatever the queue hands out,
    // once.
    const waitingReads = (status?.read?.pending ?? 0)
        + Object.values(status?.languages ?? {}).reduce((sum, count) => sum + (count.pending_extract ?? 0), 0);
    useEffect(() =>
    {
        const unknownWaiting = statusFailed && !unknownWaitingReadRef.current;
        if (isRunning || extractingRef.current || waitingReadStoppedRef.current
            || (waitingReads < 1 && !unknownWaiting)
            || Date.now() - waitingReadStartedAtRef.current < WAITING_READ_RETRY_MS)
        {
            return;
        }

        unknownWaitingReadRef.current = unknownWaitingReadRef.current || unknownWaiting;
        waitingReadRunRef.current = handleReadWaitingPages()
            .finally(() => { waitingReadRunRef.current = null; });
    }, [waitingReads, statusFailed, isRunning]);

    const handleStopIndexing = () =>
    {
        extractingRef.current = false;
        waitingReadStoppedRef.current = true;
        stopCountRef.current++;
    };

    const handleSyncNow = async () =>
    {
        setIsSyncing(true);
        try
        {
            const response = await syncNow();
            setStatus(response.status);
        }
        catch
        {
            setStatusFailed(true);
        }
        finally
        {
            setIsSyncing(false);
        }
    };

    // Read the languages from the live store, not once at mount: after the
    // wizard (or a reconnect) adds languages, the persisted list arrives after
    // the first render and the tab must unlock without a reload.
    const persistedLanguages = useAdminSettingsStore(state => state.persistedSettings['languages.list']);
    const activeLocales = useMemo(
        () => (Array.isArray(persistedLanguages) ? persistedLanguages : [])
            .filter(language => language?.active)
            .map(language => language.locale),
        [persistedLanguages]
    );
    const targetLocales = useMemo(() => activeLocales.filter(locale => locale !== defaultLocale()), [activeLocales]);
    const languagesReady = activeLocales.length > 0;
    const languages = Object.entries(status?.languages ?? {});
    const languageList = useFullList({
        items: languages,
        searchText: ([language]) => languageName(language),
        sorts: [
            { value: 'left', label: __('Most pages left', 'translate'), compare: ([a, left], [b, right]) => pagesLeft(right) - pagesLeft(left) || languageName(a).localeCompare(languageName(b)) },
            { value: 'failed', label: __('Most failed', 'translate'), compare: ([a, left], [b, right]) => right.dead - left.dead || languageName(a).localeCompare(languageName(b)) },
            { value: 'name', label: __('Language A–Z', 'translate'), compare: ([a], [b]) => languageName(a).localeCompare(languageName(b)) },
        ],
        searchLabel: __('Find a language', 'translate'),
        noMatch: __('No matching languages', 'translate'),
    });
    const statusLocales = useMemo(() => Object.keys(status?.languages ?? {}), [status]);
    const availableSearchResults = searchResults.filter(
        result => !pins.some(pin => pin.id === result.id)
    );

    return (
        <div className="flex w-full min-w-0 flex-col gap-6">
            <section className="flex flex-col gap-2" aria-labelledby="twp-reading-translating">
                <h3 id="twp-reading-translating" className="font-semibold text-lg text-translatewp-neutral m-0">
                    {__('Reading and translating', 'translate')}
                </h3>
                <p className="text-sm text-translatewp-muted m-0">
                    {__('Reading collects the text of your site spine, the front page and menu pages, in this tab and costs nothing. Translation runs on the service for the languages you chose, visible pages first. Other pages translate the first time someone views them.', 'translate')}
                </p>
                {status?.read && (
                    <p className="text-sm text-translatewp-muted m-0" role="status">
                        {sprintf(
                            /* translators: 1: pages read, 2: segments found, 3: pages still to read. */
                            __('Read: %1$d pages, %2$d segments. Waiting to be read: %3$d.', 'translate'),
                            status.read.pages,
                            status.read.segments,
                            status.read.pending,
                        )}
                    </p>
                )}
            </section>

            <ScheduledTasksLateNotice
                late={status?.scheduledTasksLate ?? false}
                onSyncNow={() => void handleSyncNow()}
                isSyncing={isSyncing}
            />

            {languagesReady ? (
                <div className="flex items-center gap-3 flex-wrap">
                    <Button
                        variant="primary"
                        className="rounded-sm!"
                        onClick={isRunning ? handleStopIndexing : () => void handleIndexSite()}
                    >
                        {isRunning
                            ? __('Stop', 'translate')
                            : (status?.read?.pages ?? 0) > 0 ? __('Read my site again', 'translate') : __('Read my site', 'translate')}
                    </Button>
                    {isRunning && <Spinner />}
                </div>
            ) : (
                <p className="text-sm text-translatewp-muted m-0">
                    {__('Choose the languages first; translation starts as soon as they are saved.', 'translate')}
                </p>
            )}

            {languagesReady && phase !== 'idle' && progress && (
                <div className="flex flex-col gap-1" role="status">
                    {(phase === 'fetching' || phase === 'done') && status?.scan && (
                        <ScanProgressBar
                            scan={{ pagesTotal: status.scan.pages_total, pagesDone: status.scan.pages_done, currentPage: status.scan.current_page }}
                            finished={phase === 'done'}
                            failed={progress.failed}
                        />
                    )}
                    <p className="text-sm text-translatewp-muted m-0">
                        {indexProgressMessage(phase, progress, totalPages, targetLocales, totalUnit)}
                        {isRunning && ` · ${elapsedLabel(elapsedSeconds)}`}
                    </p>
                    {phase === 'done' && progress.failed > 0 && (
                        <p className="text-sm text-translatewp-error m-0">
                            {indexFailureMessage(progress.failed)}
                        </p>
                    )}
                </div>
            )}

            {statusFailed && (
                <p className="text-sm text-translatewp-error m-0" role="alert">
                    {__('Indexing status could not be loaded. Try again.', 'translate')}
                </p>
            )}

            <section className="flex flex-col gap-2" aria-labelledby="twp-priority-pages">
                <h3 id="twp-priority-pages" className="text-base font-semibold text-translatewp-neutral m-0">
                    {__('Priority pages', 'translate')}
                </h3>
                <p className="text-sm text-translatewp-muted m-0">
                    {__('Pinned pages are indexed before everything else.', 'translate')}
                </p>
                <div className="relative w-full" ref={pinSelectRef}>
                    <div className="box-border px-3 py-2.75 w-full min-w-0 flex items-center gap-2 border border-translatewp-border rounded-sm hover:border-translatewp-primary focus-within:outline-2! focus-within:outline-solid! focus-within:outline-offset-2! focus-within:outline-translatewp-primary!">
                        <input
                            type="text"
                            value={filterValue}
                            placeholder={__('Search content to prioritize…', 'translate')}
                            aria-label={__('Add a page or post', 'translate')}
                            className="min-w-0 flex-1 m-0! p-0! h-auto! min-h-0! bg-transparent text-translatewp-neutral! text-sm! leading-normal! border-none! shadow-none! focus:ring-0! focus:outline-none! focus:shadow-none!"
                            onChange={event => setFilterValue(event.target.value)}
                            onFocus={() => setIsPinSelectOpen(true)}
                        />
                        <Search size={20} className="text-translatewp-icons shrink-0" />
                    </div>

                    {isPinSelectOpen && availableSearchResults.length > 0 && (
                        <div className="absolute top-14 start-0 w-full bg-white border border-translatewp-border rounded-sm max-h-40 overflow-y-auto z-999999">
                            {availableSearchResults.map(result => (
                                <button
                                    type="button"
                                    key={result.id}
                                    className="px-3 py-2.75 w-full cursor-pointer bg-white border-0 hover:bg-translatewp-border text-start"
                                    onClick={() => void handleAddPin(String(result.id))}
                                >
                                    <span className="text-translatewp-neutral! text-sm!">
                                        {`${result.title} (${result.subtype})`}
                                    </span>
                                </button>
                            ))}
                        </div>
                    )}

                    {pins.length > 0 && (
                        <div className="mt-2.5 flex flex-wrap gap-2.5">
                            {pins.map(pin => (
                                <span
                                    key={pin.id}
                                    className="flex items-center gap-2 rounded-sm bg-translatewp-selection px-2.5 py-1"
                                >
                                    <button
                                        type="button"
                                        className="inline-flex items-center justify-center m-0! p-0! h-auto! min-h-0! min-w-0! bg-transparent! border-none! shadow-none! cursor-pointer text-translatewp-icons hover:text-translatewp-primary"
                                        onClick={() => void handleRemovePin(pin.id)}
                                        aria-label={sprintf(
                                            /* translators: %s: pinned content title. */
                                            __('Remove priority pin for %s', 'translate'),
                                            pin.title || `#${pin.id}`
                                        )}
                                    >
                                        <X size={16} />
                                    </button>
                                    <span className="text-translatewp-neutral! text-sm!">
                                        {pin.title || `#${pin.id}`}
                                    </span>
                                </span>
                            ))}
                        </div>
                    )}
                </div>
            </section>

            {status !== null && languages.length === 0 && !statusFailed && (
                <p className="text-sm text-translatewp-muted m-0">
                    {(status.read?.pages ?? 0) > 0
                        ? __('Nothing queued yet. Read my site again to start warming your languages.', 'translate')
                        : __('Nothing queued yet. Read my site to start warming your languages.', 'translate')}
                </p>
            )}

            {languageList.filters}
            {languages.length > 0 && (
                <Table
                    header={<TableHeaderRow>
                        <TableCell variant="header">{__('Language', 'translate')}</TableCell>
                        <TableCell variant="header">{__('Progress', 'translate')}</TableCell>
                        <TableCell variant="header">{__('Failed', 'translate')}</TableCell>
                        <TableCell variant="header">{__('State', 'translate')}</TableCell>
                    </TableHeaderRow>}
                >
                    {languageList.shown.map(([language, count]) =>
                    {
                        const finished = count.ready ?? 0;

                        return (
                            <TableRow key={language}>
                                <TableCell variant="row-header">
                                    <span className="flex items-center gap-2">
                                        {getCountryFlagFromLocale(language)}
                                        <span>{languageName(language)}</span>
                                    </span>
                                </TableCell>
                                <TableCell>
                                    {sprintf(
                                        /* translators: 1: page translations done, 2: page translations in total. */
                                        __('%1$d of %2$d translated', 'translate'),
                                        finished,
                                        count.readyTotal ?? count.total
                                    )}
                                </TableCell>
                                <TableCell>{count.dead}</TableCell>
                                <TableCell className={count.readyComplete ? 'text-translatewp-success' : undefined}>
                                    {count.readyComplete
                                        ? (
                                            <span className="inline-flex items-center gap-1.5" data-language-done>
                                                <CircleCheck size={16} aria-hidden="true" />
                                                {__('Done', 'translate')}
                                            </span>
                                        )
                                        : count.pending_extract > 0
                                            ? __('Waiting for extraction', 'translate')
                                            : __('Translating', 'translate')}
                                </TableCell>
                            </TableRow>
                        );
                    })}
                </Table>
            )}
            {languageList.pager}

            <SearchEngineOutcomes />

            <RetranslatePages
                targetLocales={targetLocales}
                statusLocales={status !== null ? statusLocales : undefined}
                onStatusRefresh={refreshStatus}
            />

            <ConfirmDialog {...confirmDialogProps} />
        </div>
    );
};
