import { ContextGrouping, MARKER_PREFIX, MARKER_SUFFIX } from '@/shared/lib/translations/ContextGrouping';

/** A group's translation built from the page's stored text pairs, item by item; null when none of its texts is stored. */
export const payloadFromSiteTexts = (markerPayload: string, texts: Record<string, string>): string | null =>
{
    const entries = ContextGrouping.parseTranslatedMarkerEntries(markerPayload);
    if (!entries.some(entry => Object.prototype.hasOwnProperty.call(texts, entry.value))) return null;

    return entries
        .map(entry => `${MARKER_PREFIX}${entry.id}${MARKER_SUFFIX}${Object.prototype.hasOwnProperty.call(texts, entry.value) ? texts[entry.value] : entry.value}`)
        .join('');
};
