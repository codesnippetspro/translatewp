import type { IndexStatus } from '@/apps/admin/components/Translations/Indexing/extractionDriver';

export const siteProgress = (status: IndexStatus | null | undefined, locales = Object.keys(status?.languages ?? {})) =>
{
    const fill = status?.fill;
    if (fill) {
        return Object.entries(fill.ready).map(([locale, ready]) => ({ locale, ready, total: fill.pages }));
    }
    return locales.map(locale => {
        const row = status?.languages[locale];
        return { locale, ready: row?.ready ?? 0, total: row?.readyTotal ?? row?.total ?? 0 };
    });
};
