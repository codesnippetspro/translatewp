import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

import type { NetworkConnectOutcome } from '@/apps/network-admin/types';
import { CHECKBOX_GRID_LIMIT } from '@/shared/components/form/checkboxGrid';
import { formatNumber } from '@/shared/lib/formatNumber';

interface ConnectForm
{
    url: string;
    action: string;
    nonce: string;
}

const outcomeLine = (entry: NetworkConnectOutcome): string =>
{
    if (entry.ok) {
        return entry.reconnected
            /* translators: %s: subsite name */
            ? sprintf(__('%s: reconnected, translations kept', 'translate'), entry.name)
            /* translators: %s: subsite name */
            : sprintf(__('%s: connected', 'translate'), entry.name);
    }

    /* translators: 1: subsite name, 2: why it was not connected */
    return sprintf(__('%1$s: not connected. %2$s', 'translate'), entry.name, entry.reason);
};

export const ConnectOutcomeNotice = ({ outcome, form }: { outcome: NetworkConnectOutcome[]; form: ConnectForm }) =>
{
    if (outcome.length === 0) {
        return null;
    }

    const failed = outcome.filter(entry => !entry.ok);
    const connected = outcome.filter(entry => entry.ok);
    // Failures, each with its Try again, always come first and are never folded away.
    const collapse = outcome.length > CHECKBOX_GRID_LIMIT;
    const listed = collapse ? failed : [...failed, ...connected];

    return (
        <div data-connect-outcome className="flex flex-col gap-3 rounded-lg border border-translatewp-border bg-white p-4" role="status">
            <p className="m-0 text-sm font-semibold text-translatewp-neutral!">{__('Connection finished', 'translate')}</p>
            <ul className="m-0 flex list-none flex-col gap-2 p-0 text-sm text-translatewp-neutral!">
                {listed.map(entry => (
                    <li key={entry.host} className="flex flex-wrap items-center gap-3">
                        <span>{outcomeLine(entry)}</span>
                        {entry.retry && (
                            <form method="post" action={form.url}>
                                <input type="hidden" name="action" value={form.action} />
                                <input type="hidden" name="_wpnonce" value={form.nonce} />
                                <input type="hidden" name="only_hosts" value={entry.host} />
                                <Button variant="secondary" className="rounded-sm!" type="submit" size="compact">
                                    {/* translators: %s: subsite name */}
                                    {sprintf(__('Try again for %s', 'translate'), entry.name)}
                                </Button>
                            </form>
                        )}
                    </li>
                ))}
            </ul>
            {collapse && connected.length > 0 && (
                <details className="text-sm text-translatewp-neutral!" data-connected-summary>
                    <summary className="cursor-pointer">
                        {sprintf(
                            /* translators: %s: number of subsites connected. */
                            _n('%s subsite connected', '%s subsites connected', connected.length, 'translate'),
                            formatNumber(connected.length)
                        )}
                    </summary>
                    <ul className="m-0 mt-2 flex list-none flex-col gap-1 p-0">
                        {connected.map(entry => <li key={entry.host}>{outcomeLine(entry)}</li>)}
                    </ul>
                </details>
            )}
        </div>
    );
};
