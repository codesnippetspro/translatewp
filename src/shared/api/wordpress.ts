import apiFetch from '@wordpress/api-fetch';
import type { FloatingSwitcherPosition, SideTabPosition, SwitcherDevice } from '@/shared/lib/switcherPosition';

export interface LexiconCategory
{
    id: number;
    name: string;
    slug: string;
}

export interface LexiconTerm
{
    id: number;
    term: string;
    description: string;
    languages: string[];
    categories: LexiconCategory[];
}

export interface LexiconTermsPagination
{
    page: number;
    per_page: number;
    total: number;
    total_pages: number;
    has_next: boolean;
    has_prev: boolean;
}

export interface LexiconTermsResponse
{
    items: LexiconTerm[];
    pagination: LexiconTermsPagination;
}

export const getWordPressPostTypes = async () =>
{
    return await apiFetch({
        path: '/translatewp/v1/admin/get-post-types',
        method: 'GET'
    });
};

const CATEGORIES_PER_PAGE = 100;
export const MAX_CATEGORY_PAGES = 50;

/** The site's categories, A to Z, at most MAX_CATEGORY_PAGES pages of them; complete is false when more were left. */
export const getWordPressCategories = async () =>
{
    const categories: { id: number; name: string }[] = [];
    for (let page = 1; page <= MAX_CATEGORY_PAGES; page++)
    {
        const batch = await apiFetch<{ id: number; name: string }[]>({
            path: `/wp/v2/categories?per_page=${CATEGORIES_PER_PAGE}&page=${page}&hide_empty=false&orderby=name&_fields=id,name`,
            method: 'GET'
        });
        categories.push(...batch);
        if (batch.length < CATEGORIES_PER_PAGE)
        {
            return { categories, complete: true };
        }
    }

    return { categories, complete: false };
};

export const getWordPressLexiconCategories = async () =>
{
    return await apiFetch({
        path: '/translatewp/v1/admin/get-lexicon-categories',
        method: 'GET'
    });
};

export const createWordPressLexiconTerm = async (term: string, description: string, languages: string[], categories: string[], newCategories: string[]) =>
{
    return await apiFetch({
        path: '/translatewp/v1/admin/create-lexicon-term',
        method: 'POST',
        data: {
            term,
            description,
            languages,
            categories,
            new_categories: newCategories
        }
    });
};

export const updateWordPressLexiconTerm = async (id: number, term: string, description: string, languages: string[], categories: string[], newCategories: string[]) =>
{
    return await apiFetch({
        path: '/translatewp/v1/admin/update-lexicon-term',
        method: 'POST',
        data: {
            id,
            term,
            description,
            languages,
            categories,
            new_categories: newCategories
        }
    });
};

export const deleteWordPressLexiconTerm = async (id: number) =>
{
    return await apiFetch<{ id: number; success: boolean }>({
        path: '/translatewp/v1/admin/delete-lexicon-term',
        method: 'POST',
        data: { id }
    });
};

export const getWordPressLexiconTerms = async (per_page: number = 10, page: number = 1) =>
{
    return await apiFetch<LexiconTermsResponse>({
        path: `/translatewp/v1/admin/get-lexicon-terms?per_page=${per_page}&page=${page}`,
        method: 'GET'
    });
};

/** The server stores the place of the type the site renders and refuses a kind that does not match it. */
export type SaveSwitcherPositionInput = { device?: SwitcherDevice; revision?: number } & (
	| { kind?: 'floating'; position: FloatingSwitcherPosition }
	| { kind: 'side_tab'; position: SideTabPosition }
);
export type SaveSwitcherPositionResult = {
	success: true;
	position: FloatingSwitcherPosition | SideTabPosition;
	revision: number;
};

export const saveSwitcherPosition = (input: SaveSwitcherPositionInput) =>
	apiFetch<SaveSwitcherPositionResult>({
		path: '/translatewp/v1/admin/switcher-position',
		method: 'POST',
		headers: { 'X-WP-Nonce': window.TranslateWP.context.nonce },
		data: input,
	});

/** Tells the site that its security policy blocks the translation service; the server keeps one record an hour. */
export const reportServiceBlocked = (origin: string, path: string) =>
	apiFetch<{ recorded: boolean }>({
		path: '/translatewp/v1/admin/service-blocked',
		method: 'POST',
		headers: { 'X-WP-Nonce': window.TranslateWP.context.nonce },
		data: { origin, path },
	});
