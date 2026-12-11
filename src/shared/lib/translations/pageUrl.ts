import { sourcePathOf, type UrlLanguage } from '@/shared/lib/languages/languageUrl';

const LANG_QUERY_PARAM = 'lang';

// The site's languages and home address, when the page carries them.
const siteLanguages = (): { languages: UrlLanguage[]; homeUrl: string } | null =>
{
    const site = (globalThis as { TranslateWP?: { context?: { home_url?: string }; options?: { languages?: { list?: unknown } } } }).TranslateWP;
    const list = site?.options?.languages?.list;
    const homeUrl = site?.context?.home_url;
    if (!homeUrl || !list || typeof list !== 'object') return null;

    return { languages: Object.values(list as Record<string, UrlLanguage>), homeUrl };
};

// The source address of the page on screen when it has a translated address:
// the path after the language folder is then not the source path.
const ownSourcePath = (url: URL): string | null =>
{
    const site = (globalThis as { TranslateWP?: { context?: { source_url?: string } } }).TranslateWP;
    const sourceUrl = site?.context?.source_url;
    if (!sourceUrl || typeof window === 'undefined') return null;

    try
    {
        const here = new URL(window.location.href);
        const bare = (pathname: string): string => pathname.replace(/\/+$/, '');
        if (url.host !== here.host || bare(url.pathname) !== bare(here.pathname)) return null;

        return new URL(sourceUrl).pathname;
    }
    catch
    {
        return null;
    }
};

/**
 * Canonicalise a page URL the same way the server-side store keys pages:
 * force https, drop the trailing slash (bar the root), drop the language
 * folder and the old `lang` parameter, keep any other query, and drop the
 * fragment. Returns an empty string for an unparseable URL.
 */
export function canonicalizePageUrl(href: string): string
{
    try
    {
        const url = new URL(href);
        url.protocol = 'https:';
        url.hash = '';
        url.searchParams.delete(LANG_QUERY_PARAM);
        const site = siteLanguages();
        const own = ownSourcePath(url);
        if (own) url.pathname = own;
        else if (site) url.pathname = sourcePathOf(url.pathname, site.languages, site.homeUrl);
        if (url.pathname.length > 1) url.pathname = url.pathname.replace(/\/+$/, '');
        const query = url.searchParams.toString();
        url.search = query ? `?${query}` : '';
        return url.toString();
    }
    catch
    {
        return '';
    }
}
