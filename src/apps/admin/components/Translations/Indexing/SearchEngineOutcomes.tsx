import { getLanguageNameFromLocale } from '@/shared/lib/languages';
import { useQuery } from '@tanstack/react-query';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';

export interface SearchEngineFallback {
    address: string;
    language: string;
    missing: number | null;
    texts: string[];
    at: number;
    served?: boolean;
    rule?: string;
}

export interface SearchEngineOutcomesData {
    translated: number;
    tolerated?: number;
    original: number;
    recent: SearchEngineFallback[];
}

const fetchSearchEngineOutcomes = async (): Promise<SearchEngineOutcomesData> =>
    await apiFetch({ path: '/translatewp/v1/indexing/search-engines', method: 'GET' }) as SearchEngineOutcomesData;

const ruleSentence = (rule: string | undefined): string =>
{
    switch (rule)
    {
        case 'heading':
            return __('The main heading is not translated yet.', 'translate');
        case 'nodes':
            return __('More than 8 texts are not translated yet.', 'translate');
        case 'share':
            return __('More than 5% of the text is not translated yet.', 'translate');
        default:
            return '';
    }
};

export const fallbackReason = ({ missing, texts, served, rule }: Pick<SearchEngineFallback, 'missing' | 'texts'> & Partial<Pick<SearchEngineFallback, 'served' | 'rule'>>): string =>
{
    if (missing === null)
    {
        return __('Nothing on this page is translated yet.', 'translate');
    }

    const shown = texts.map(text => `"${text}"`).join(', ');
    const reason = served === true
        ? sprintf(
            /* translators: %d: number of texts left in the original language on a page that was served translated. */
            _n('Served translated; %d text is still in the original language', 'Served translated; %d texts are still in the original language', missing, 'translate'),
            missing,
        )
        : sprintf(
            /* translators: %d: number of texts on the page without a translation. */
            _n('%d text on this page is not translated yet', '%d texts on this page are not translated yet', missing, 'translate'),
            missing,
        );
    const why = served === true ? '' : ruleSentence(rule);
    const head = why ? `${reason}. ${why}` : reason;

    return shown ? `${head}: ${shown}` : head;
};

export const SearchEngineOutcomes = () =>
{
    const { data } = useQuery({
        queryKey: ['searchEngineOutcomes'],
        queryFn: fetchSearchEngineOutcomes,
        staleTime: 0,
        gcTime: 0,
        networkMode: 'always',
    });

    if (!data || typeof data.translated !== 'number' || typeof data.original !== 'number' || !Array.isArray(data.recent) || data.translated + (data.tolerated ?? 0) + data.original === 0)
    {
        return null;
    }

    return (
        <section className="flex flex-col gap-2" aria-labelledby="twp-search-engines">
            <h3 id="twp-search-engines" className="font-semibold text-lg text-translatewp-neutral m-0">
                {__('What search engines got', 'translate')}
            </h3>
            <p className="text-sm text-translatewp-muted m-0" role="status">
                {sprintf(
                    /* translators: 1: pages served translated, 2: pages served translated with a few texts still in the original language, 3: pages served in the original language, in the last 7 days. */
                    __('Last 7 days, checked about once a minute: %1$d pages translated, %2$d translated with a few texts still missing, %3$d in the original language.', 'translate'),
                    data.translated,
                    data.tolerated ?? 0,
                    data.original,
                )}
            </p>
            {data.recent.length > 0 && (
                <details>
                    <summary className="text-sm cursor-pointer">
                        {__('Pages that went out in the original language or with texts still missing', 'translate')}
                    </summary>
                    <ul className="m-0 mt-2 flex flex-col gap-2 pl-4 text-sm">
                        {data.recent.map(entry => (
                            <li key={`${entry.language}|${entry.address}`}>
                                <span className="break-all">{entry.address}</span>
                                {' '}({getLanguageNameFromLocale(entry.language)}): {fallbackReason(entry)}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </section>
    );
};
