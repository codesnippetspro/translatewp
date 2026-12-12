const TRIM_PATTERN = /^\p{Z}+|\p{Z}+$/gu;

export function trimTranslationWhitespace(value: string): string
{
    return value.replace(TRIM_PATTERN, '');
}

export function hasTranslatableWhitespaceText(value: string): boolean
{
    return trimTranslationWhitespace(value).length > 0;
}

// The edges are PHP's \s under /u: JavaScript's \s without U+FEFF.
const SOURCE_EDGES = /^([^\S\uFEFF]*)[\s\S]*?([^\S\uFEFF]*)$/;
const TRANSLATION_EDGES = /^[^\S\uFEFF]+|[^\S\uFEFF]+$/g;

export function withSourceEdges(source: string, translation: string): string
{
    const [, leading = '', trailing = ''] = SOURCE_EDGES.exec(source) ?? [];
    return `${leading}${translation.replace(TRANSLATION_EDGES, '')}${trailing}`;
}
