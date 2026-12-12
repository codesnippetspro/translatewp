import { extractRowItems } from '@/apps/admin/components/Translations/Indexing/extractionDriver';

(window as any).extractFixture = async (html: string) =>
{
    const config: any = {
        languages: [
            { locale: 'lv', slug: 'lv', active: true, default: true },
            { locale: 'it', slug: 'it', active: true, default: false },
        ],
        extractionOptions: { includeAlt: false, includeAttributes: true, excludedAreas: [] },
        aiSettings: { preserve_branded_terms: true, context: 'A dance studio', writing_style: 'neutral', tone: 'friendly', formality: 5, creativity: 5, lexicon_terms: [] },
        siteId: '00000000-0000-4000-8000-000000000001',
        remoteApiBase: 'https://api.invalid',
        seoMetadata: false,
    };
    const row = { id: '1', url: 'https://example.com/page/', language: 'it', objectType: 'page', objectId: '1' };
    return await extractRowItems(row, undefined, async () => html, config);
};
