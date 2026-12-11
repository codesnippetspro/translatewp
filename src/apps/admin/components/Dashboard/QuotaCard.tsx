import { useQuery } from '@tanstack/react-query';
import { Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import { Card } from '@/shared/components/adminSurface';
import { getQuotaQueryOptions, type Quota } from '@/shared/api/quota';

export type QuotaLevel = 'critical' | 'low' | 'fair' | 'ample';

export const quotaLevel = (percentAvailable: number): QuotaLevel =>
{
    if (percentAvailable < 5) return 'critical';
    if (percentAvailable < 25) return 'low';
    if (percentAvailable < 65) return 'fair';
    return 'ample';
};

const BAR_COLOR: Record<QuotaLevel, string> = {
    critical: 'bg-translatewp-error',
    low: 'bg-translatewp-warning',
    fair: 'bg-translatewp-primary',
    ample: 'bg-translatewp-success',
};

// The window end as a calendar day in UTC, the day the account portal shows.
export const windowEndLabel = (windowEndsAt: string | null): string | null =>
{
    const date = windowEndsAt ? new Date(windowEndsAt) : null;
    if (!date || Number.isNaN(date.getTime())) return null;

    return new Intl.DateTimeFormat('en-US', { dateStyle: 'medium', timeZone: 'UTC' }).format(date);
};

const allowanceNote = (quota: Quota): string | null =>
{
    if (!quota.enforced) return __('Not limited yet.', 'translate');
    const end = windowEndLabel(quota.windowEndsAt);

    /* translators: %s: the date the allowance window ends, for example Oct 31, 2026. */
    return end ? sprintf(__('Resets on %s.', 'translate'), end) : null;
};

export const QuotaCard = () =>
{
    const { data, isError } = useQuery(getQuotaQueryOptions());

    return (
        <Card title={__('AI allowance', 'translate')}>
            {data && (
                <div className="flex flex-col gap-3">
                    <span className="flex items-center gap-2 text-3xl font-semibold text-translatewp-neutral">
                        {sprintf(
                            /* translators: %d: percentage of the account's translation allowance still available. */
                            __('%d%% available', 'translate'),
                            data.percentAvailable
                        )}
                        <span className="rounded-full bg-translatewp-primary/10 px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wider text-translatewp-primary">
                            {__('Beta', 'translate')}
                        </span>
                    </span>
                    <div
                        className="h-2 w-full overflow-hidden rounded-full bg-translatewp-selection"
                        role="progressbar"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={data.percentAvailable}
                        aria-label={sprintf(
                            /* translators: %d: percentage of translation usage still available. */
                            __('AI allowance: %d%% available', 'translate'),
                            data.percentAvailable
                        )}
                        data-quota-level={quotaLevel(data.percentAvailable)}
                    >
                        <div
                            className={`h-full rounded-full ${BAR_COLOR[quotaLevel(data.percentAvailable)]}`}
                            style={{ width: `${Math.max(0, Math.min(100, data.percentAvailable))}%` }}
                        />
                    </div>
                    <span className="text-sm text-translatewp-muted">
                        {__('Shared by every site on this account.', 'translate')}
                    </span>
                    <span className="text-sm text-translatewp-muted" data-quota-note>
                        {allowanceNote(data)}
                    </span>
                </div>
            )}
            {!data && isError && (
                <p className="m-0 text-sm text-translatewp-muted">{__('AI allowance could not be loaded.', 'translate')}</p>
            )}
            {!data && !isError && <Spinner />}
        </Card>
    );
};
