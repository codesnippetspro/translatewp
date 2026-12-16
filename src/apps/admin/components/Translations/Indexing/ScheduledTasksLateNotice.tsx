import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

type ScheduledTasksLateNoticeProps = {
    late: boolean;
    onSyncNow: VoidFunction;
    isSyncing: boolean;
};

export const ScheduledTasksLateNotice = ({ late, onSyncNow, isSyncing }: ScheduledTasksLateNoticeProps) =>
{
    if (!late)
    {
        return null;
    }

    return (
        <div
            role="status"
            className="flex flex-col gap-2 border border-translatewp-warning/40 bg-translatewp-warning/10 rounded-lg p-3"
        >
            <div className="flex flex-col gap-1">
                <p className="text-sm font-semibold text-translatewp-neutral m-0">
                    {__('This site is not running its scheduled tasks on time.', 'translate')}
                </p>
                <p className="text-sm text-translatewp-muted m-0">
                    {__('Translations only move forward when someone visits a page, so they finish more slowly. Ask your web host to make WordPress run its scheduled tasks every few minutes (a server cron job), or use Sync now to push things along.', 'translate')}
                </p>
            </div>
            <div className="flex items-center gap-3">
                <Button variant="secondary" className="rounded-sm!" onClick={onSyncNow} isBusy={isSyncing} disabled={isSyncing}>
                    {__('Sync now', 'translate')}
                </Button>
            </div>
        </div>
    );
};
