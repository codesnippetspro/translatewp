import type { IndexStatus } from '@/apps/admin/components/Translations/Indexing/extractionDriver';

export const siteProgress = (status: IndexStatus | null | undefined, locale: string) =>
{
    const fill = status?.fill;
    const ready = fill?.ready[locale];
    if (fill && ready !== undefined) {
        return { ready: Math.min(ready, fill.pages), total: fill.pages };
    }
    const row = status?.languages[locale];
    return { ready: row?.ready ?? 0, total: row?.readyTotal ?? row?.total ?? 0 };
};
