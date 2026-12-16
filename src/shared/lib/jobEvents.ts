export type JobEventKind =
    | 'quota_block'
    | 'rate_limit_block'
    | 'provider_error'
    | 'timeout'
    | 'cancelled'
    | 'state_persistence_error';

export type JobEvent = {
    id: string;
    siteId: string;
    accountId: string;
    kind: JobEventKind | 'unknown';
    occurredAt: string;
    // Sent by the service since the reason codes landed; absent from older proxies.
    reasonCode?: string | null;
    message?: string | null;
    pageUrl?: string | null;
    targetLang?: string | null;
    resolved?: boolean;
};

export type JobEventsResponse = {
    events: JobEvent[];
};

export type FeedbackResponse = {
    id: string;
    success: boolean;
};

const KNOWN_KINDS: JobEventKind[] = [
    'quota_block',
    'rate_limit_block',
    'provider_error',
    'timeout',
    'cancelled',
    'state_persistence_error',
];

export const normalizeJobEventKind = (kind: string): JobEventKind | 'unknown' =>
{
    return KNOWN_KINDS.includes(kind as JobEventKind) ? kind as JobEventKind : 'unknown';
};
