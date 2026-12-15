import { queryOptions } from "@tanstack/react-query";
import { getWordPressPostTypes, getWordPressCategories, getWordPressLexiconCategories, getWordPressLexiconTerms } from "@/shared/api/wordpress";

export const getWordPressPostTypesQueryOptions = queryOptions({
    queryKey: ['getWordPressPostTypes'],
    queryFn: async () => {
        const postTypes = Object.values(await getWordPressPostTypes() as any[]);

        return postTypes.map(postType => ({
            label: postType.label,
            value: postType.name ?? postType.slug,
        })) as { label: string; value: string }[];
    }
});

// WordPress sends a category name with its HTML entities encoded (&amp;).
const plainText = (html: string): string => new DOMParser().parseFromString(html, 'text/html').documentElement.textContent ?? html;

export const getWordPressCategoriesQueryOptions = queryOptions({
    queryKey: ['getWordPressCategories'],
    queryFn: async () => {
        const categories = await getWordPressCategories();

        return categories.map((category: { id: number; name: string }) => ({
            label: plainText(category.name),
            value: String(category.id)
        })) as { label: string; value: string }[];
    }
});

export const getWordPressLexiconCategoriesQueryOptions = queryOptions({
    queryKey: ['getWordPressLexiconCategories'],
    queryFn: async () => {
        const categories = await getWordPressLexiconCategories() as any[];

        return categories.map(category => ({
            label: category.name,
            value: String(category.id)
        })) as { label: string; value: string }[];
    }
});

export const getWordPressLexiconTermsQueryOptions = (per_page: number = 10, page: number = 1) => queryOptions({
    queryKey: ['getWordPressLexiconTerms', per_page, page],
    queryFn: () => getWordPressLexiconTerms(per_page, page)
});