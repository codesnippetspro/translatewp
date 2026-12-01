import { fetchIndexStatus, type IndexStatus } from '@/apps/admin/components/Translations/Indexing/extractionDriver';

let pending: Promise<IndexStatus> | null = null;

/**
 * The status request in flight for this browser tab. The Indexing tab is
 * unmounted when the user leaves it and mounted again on return, so the
 * request is kept here, not in the component: asking again while it runs
 * shares it instead of stacking another request on the server.
 */
export const fetchSharedIndexStatus = (): Promise<IndexStatus> =>
{
    pending ??= fetchIndexStatus().finally(() => { pending = null; });

    return pending;
};

export const forgetSharedIndexStatus = (): void =>
{
    pending = null;
};
