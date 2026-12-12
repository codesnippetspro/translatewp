import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { confirmLexiconRefresh, type LexiconRefreshStatus } from '@/shared/api/admin';
import { LEXICON_REFRESH_QUERY_KEY, lexiconRefreshOffer, lexiconRefreshProgress, lexiconRefreshQueryOptions } from '@/shared/lib/lexiconRefresh';
import { managerCan } from '@/shared/lib/access';

type Props = { status: LexiconRefreshStatus; className?: string };

export const LexiconRefreshPanel = ({ status, className = '' }: Props) =>
{
    const queryClient = useQueryClient();
    const [notice, setNotice] = useState<string | null>(null);
    const offer = lexiconRefreshOffer(status);
    const progress = lexiconRefreshProgress(status);

    const confirm = useMutation({
        mutationFn: (planId: string) => confirmLexiconRefresh(planId),
        onSuccess: (result) =>
        {
            queryClient.setQueryData(LEXICON_REFRESH_QUERY_KEY, result.status);
            setNotice(result.started ? null : __('The number changed since it was shown. Check the new number and confirm again.', 'translate'));
        },
        onError: () => setNotice(__('The refresh could not be started. Try again in a moment.', 'translate')),
    });

    if (!offer && !progress) return null;

    return (
        <div className={`flex flex-col gap-2 text-sm ${className}`} role="status">
            {progress && <p className="m-0 text-translatewp-muted">{progress}</p>}
            {offer && (
                <div className="flex flex-wrap items-center gap-3">
                    <p className="m-0">{offer.sentence}</p>
                    {offer.canConfirm && managerCan().retranslate && (
                        <Button
                            variant="secondary"
                            className="rounded-sm! w-fit"
                            disabled={confirm.isPending}
                            isBusy={confirm.isPending}
                            onClick={() => { setNotice(null); confirm.mutate(offer.planId); }}
                        >
                            {offer.wide ? __('Refresh all of them', 'translate') : __('Refresh these texts', 'translate')}
                        </Button>
                    )}
                    {offer.waitsForRun && (
                        <span className="text-translatewp-muted">{__('You can confirm this once the current refresh is done.', 'translate')}</span>
                    )}
                </div>
            )}
            {notice && <p className="m-0 text-translatewp-muted">{notice}</p>}
        </div>
    );
};

/** The refresh line on a page whose changes can propose one; nothing while the engine is off. */
export const RefreshPanel = ({ className = '' }: { className?: string }) =>
{
    const { data } = useQuery(lexiconRefreshQueryOptions());

    return data?.engine ? <LexiconRefreshPanel status={data} className={className} /> : null;
};
