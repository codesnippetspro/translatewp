import { __, _n, sprintf } from '@wordpress/i18n';
import { type Dispatch, type SetStateAction, useRef, useState } from 'react';
import { GripVertical, Pencil, Trash2 } from 'lucide-react';
import { Button, SelectControl } from '@wordpress/components';

import { formatLocale, getCountryFlagFromLocale, getLanguageNameFromLocale } from '@/shared/lib/languages';
import { Table, TableCell, TableHeaderRow, TableRow } from '@/shared/components/form/table';
import { formatNumber } from '@/shared/lib/formatNumber';

const FILTER_FROM = 10;
type StatusFilter = 'all' | 'active' | 'inactive';

export interface Language
{
    locale: string;
    slug: string;
    active: boolean;
    default: boolean;
    switcher_label?: string;
}

interface LanguageTableProps {
    languages: Language[];
    setLanguages: Dispatch<SetStateAction<Language[]>>;
    onEditLanguage: (locale: string) => void;
    onDeleteLanguage: (locale: string) => void;
    onAddLanguage: () => void;
    // The languages as last saved: a row that differs stays visible whatever the filter.
    saved?: Language[];
}

export const LanguageTable = ({ languages, setLanguages, onEditLanguage, onDeleteLanguage, onAddLanguage, saved }: LanguageTableProps) =>
{
    const draggingIndexRef = useRef<number | null>(null);
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState<StatusFilter>('all');
    const needle = search.trim().toLocaleLowerCase();
    const filtering = needle !== '' || status !== 'all';
    const savedByLocale = new Map((saved ?? []).map(language => [language.locale, language]));
    const unsaved = (language: Language) =>
    {
        if (!saved) return false;
        const before = savedByLocale.get(language.locale);
        return !before || before.active !== language.active || before.slug !== language.slug || (before.switcher_label ?? '') !== (language.switcher_label ?? '');
    };
    const rows = languages
        .map((language, index) => ({ language, index, name: getLanguageNameFromLocale(language.locale) || language.locale, changed: unsaved(language) }))
        .filter(({ language, name, changed }) => changed || ((status === 'all' || (status === 'active') === language.active)
            && (needle === '' || [name, language.slug, language.locale].some(text => text.toLocaleLowerCase().includes(needle)))));
    const changedShown = rows.filter(row => row.changed).length;
    const active = languages.filter(language => language.active).length;

    const handleDragStart = (index: number) => () =>
    {
        draggingIndexRef.current = filtering ? null : index;
    };

    const handleDragOver = (event: React.DragEvent<HTMLTableRowElement>) =>
    {
        event.preventDefault();
    };

    const handleDrop = (dropIndex: number) => () =>
    {
        const dragIndex = draggingIndexRef.current;
        if (filtering || dragIndex === null || dragIndex === dropIndex)
        {
            draggingIndexRef.current = null;
            return;
        }

        setLanguages(previous =>
        {
            const updated = [...previous];
            const [moved] = updated.splice(dragIndex, 1);
            updated.splice(dropIndex, 0, moved);
            return updated;
        });

        draggingIndexRef.current = null;
    };

    const handleDragEnd = () =>
    {
        draggingIndexRef.current = null;
    };

    const table = (
        <Table>
            <TableHeaderRow>
                <TableCell variant="header" className="w-2/5">{__('Language', 'translate')}</TableCell>
                <TableCell variant="header" align="center">{__('Slug', 'translate')}</TableCell>
                <TableCell variant="header" align="center">{__('Locale', 'translate')}</TableCell>
                <TableCell variant="header" align="center">{__('Status', 'translate')}</TableCell>
                <TableCell variant="header" align="end">{__('Actions', 'translate')}</TableCell>
            </TableHeaderRow>

            {languages.length === 0 ? (
                <TableRow>
                    <TableCell colSpan={5} align="center" className="py-4 text-translatewp-muted">
                        <Button variant="primary" className="rounded-sm!" onClick={onAddLanguage}>{__('Add a language', 'translate')}</Button>
                    </TableCell>
                </TableRow>
            ) : rows.map(({ language, index, name: languageName, changed }) =>
            {
                return (
                    <TableRow
                        key={language.locale}
                        draggable={!filtering}
                        onDragStart={handleDragStart(index)}
                        onDragOver={handleDragOver}
                        onDrop={handleDrop(index)}
                        onDragEnd={handleDragEnd}
                    >
                        <TableCell as="div" className="flex items-center gap-2.5">
                            <GripVertical className={filtering ? 'w-5 h-5 text-translatewp-grip opacity-30' : 'w-5 h-5 text-translatewp-grip cursor-grab active:cursor-grabbing'} />
                            {getCountryFlagFromLocale( language.locale )}
                            <span className={language.active ? 'text-translatewp-neutral' : 'text-translatewp-muted line-through'}>{languageName}</span>
                            {changed && <span className="text-xs text-translatewp-warning" data-language-unsaved>{__('Not saved yet', 'translate')}</span>}
                        </TableCell>

                        <TableCell align="center">{language.slug}</TableCell>
                        <TableCell align="center">{formatLocale( language.locale )}</TableCell>
                        <TableCell align="center">
                            {language.active ? __('Active', 'translate') : __('Inactive', 'translate')}
                        </TableCell>
                        <TableCell as="div" align="end" className="flex justify-end gap-2">
                            <Button
                                variant='primary'
                                label={sprintf(
                                    /* translators: %s: language name. */
                                    __('Edit %s', 'translate'),
                                    languageName
                                )}
                                onClick={() => onEditLanguage(language.locale)}
                                className='p-2! min-w-0! rounded-sm!'
                            >
                                <Pencil className='w-4 h-4' />
                            </Button>
                            <Button
                                variant='secondary'
                                label={sprintf(
                                    /* translators: %s: language name. */
                                    __('Delete %s', 'translate'),
                                    languageName
                                )}
                                onClick={() => onDeleteLanguage(language.locale)}
                                className='p-2! min-w-0! rounded-sm!'
                            >
                                <Trash2 className='w-4 h-4' />
                            </Button>
                        </TableCell>
                    </TableRow>
                );
            })}

        </Table>
    );

    // The controls stay while a search or filter applies, so a list that shrank can always be shown whole again.
    if (languages.length <= FILTER_FROM && !filtering) {
        return table;
    }

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-end gap-3">
                <span className="text-sm font-semibold text-translatewp-neutral" data-language-summary>
                    {sprintf(
                        /* translators: 1: number of languages, 2: number of active languages. */
                        _n('%1$s language, %2$s active', '%1$s languages, %2$s active', languages.length, 'translate'),
                        formatNumber(languages.length), formatNumber(active)
                    )}
                </span>
                <input
                    type="search"
                    className="min-w-48 flex-1 rounded-sm border border-translatewp-border px-3 py-2"
                    placeholder={__('Find a language', 'translate')}
                    aria-label={__('Find a language', 'translate')}
                    value={search}
                    onChange={event => setSearch(event.target.value)}
                />
                <SelectControl
                    __nextHasNoMarginBottom
                    __next40pxDefaultSize
                    label={__('Show', 'translate')}
                    value={status}
                    options={[
                        { value: 'all', label: __('All languages', 'translate') },
                        { value: 'active', label: __('Active', 'translate') },
                        { value: 'inactive', label: __('Inactive', 'translate') },
                    ]}
                    onChange={value => setStatus(value as StatusFilter)}
                />
            </div>
            {filtering && (
                <p className="m-0! flex flex-wrap items-center gap-x-2 text-sm text-translatewp-muted" role="status">
                    {sprintf(
                        /* translators: 1: languages shown, 2: all languages. */
                        __('Showing %1$s of %2$s languages. Clear the search and show all languages to change their order.', 'translate'),
                        formatNumber(rows.length), formatNumber(languages.length)
                    )}
                    {changedShown > 0 && ` ${sprintf(
                        /* translators: %s: number of languages with changes not saved yet. */
                        _n('%s language not saved yet stays shown.', '%s languages not saved yet stay shown.', changedShown, 'translate'),
                        formatNumber(changedShown)
                    )}`}
                    {rows.length === 0 && ` ${__('No language matches.', 'translate')}`}
                    <Button variant="link" onClick={() => { setSearch(''); setStatus('all'); }} data-language-filter-clear>
                        {__('Clear search and filter', 'translate')}
                    </Button>
                </p>
            )}
            {table}
        </div>
    );
}
