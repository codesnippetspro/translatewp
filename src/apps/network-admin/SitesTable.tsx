import { SelectControl } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { ArrowRight, CircleCheck } from 'lucide-react';

import type { NetworkSubsite } from '@/apps/network-admin/types';
import { useFullList } from '@/shared/components/fullList';
import { Table, TableCell, TableHeaderRow, TableRow } from '@/shared/components/form/table';
import { nameList } from '@/shared/lib/nameList';

const SITES_PER_PAGE = 25;
type SiteFilter = 'all' | 'unconnected' | 'setup';

const byName = (a: NetworkSubsite, b: NetworkSubsite) => a.name.localeCompare(b.name);

export const SitesTable = ({ subsites }: { subsites: NetworkSubsite[] }) =>
{
    const [filter, setFilter] = useState<SiteFilter>('all');
    const keep = useCallback((site: NetworkSubsite) => filter === 'all' || (filter === 'unconnected' ? !site.connected : !site.setupEnded), [filter]);
    const { shown, filters, pager } = useFullList({
        items: subsites,
        keep,
        searchText: site => `${site.name} ${site.url}`,
        sorts: [
            { value: 'name', label: __('Name A–Z', 'translate'), compare: byName },
            { value: 'id', label: __('ID', 'translate'), compare: (a, b) => a.id - b.id },
            { value: 'unconnected', label: __('Not connected first', 'translate'), compare: (a, b) => Number(a.connected) - Number(b.connected) || byName(a, b) },
            { value: 'setup', label: __('Setup open first', 'translate'), compare: (a, b) => Number(a.setupEnded) - Number(b.setupEnded) || byName(a, b) },
        ],
        searchLabel: __('Find a site', 'translate'),
        noMatch: __('No matching sites', 'translate'),
        pageSize: SITES_PER_PAGE,
    });

    return (
        <div className="flex flex-col gap-3">
            {subsites.length > SITES_PER_PAGE && (
                <div className="flex flex-wrap items-end gap-3" data-sites-filters>
                    {filters}
                    <SelectControl
                        __nextHasNoMarginBottom
                        __next40pxDefaultSize
                        label={__('Show', 'translate')}
                        value={filter}
                        options={[
                            { value: 'all', label: __('All sites', 'translate') },
                            { value: 'unconnected', label: __('Not connected', 'translate') },
                            { value: 'setup', label: __('Setup open', 'translate') },
                        ]}
                        onChange={value => setFilter(value as SiteFilter)}
                    />
                </div>
            )}
            <div className="overflow-x-auto rounded-lg bg-white">
                <Table className="min-w-240">
                    <TableHeaderRow>
                        <TableCell variant="header" className="w-[27%]">{__('Site', 'translate')}</TableCell>
                        <TableCell variant="header" className="w-[8%]">{__('ID', 'translate')}</TableCell>
                        <TableCell variant="header">{__('Connection', 'translate')}</TableCell>
                        <TableCell variant="header">{__('Setup', 'translate')}</TableCell>
                        <TableCell variant="header">{__('Languages', 'translate')}</TableCell>
                        <TableCell variant="header" align="end">{__('Manage', 'translate')}</TableCell>
                    </TableHeaderRow>
                    {shown.map(site => (
                        <TableRow key={site.id}>
                            <TableCell className="min-w-0">
                                <strong className="block truncate text-translatewp-neutral">{site.name}</strong>
                                <a href={site.url} className="block truncate text-translatewp-primary">{site.url}</a>
                                {site.siteId && <code className="text-xs">{site.siteId}</code>}
                            </TableCell>
                            <TableCell>{site.id}</TableCell>
                            <TableCell>{site.connected ? __('Connected', 'translate') : __('Not connected', 'translate')}</TableCell>
                            <TableCell>
                                {site.setupEnded ? (
                                    <span className="inline-flex items-center gap-1.5 text-translatewp-success" data-setup-state="done">
                                        <CircleCheck size={16} aria-hidden="true" />
                                        {__('Done', 'translate')}
                                    </span>
                                ) : (
                                    <a href={site.dashboardUrl} className="inline-flex items-center gap-1.5 text-translatewp-primary" data-setup-state="complete">
                                        {__('Complete', 'translate')}
                                        <ArrowRight className="rtl:rotate-180" size={16} aria-hidden="true" />
                                    </a>
                                )}
                            </TableCell>
                            <TableCell>{site.languages.length ? nameList(site.languages) : __('None yet', 'translate')}</TableCell>
                            <TableCell as="div" align="end" className="flex flex-wrap justify-end gap-x-3 gap-y-1">
                                <a href={site.dashboardUrl}>{__('Dashboard', 'translate')}</a>
                                <a href={site.seoUrl}>{__('SEO Tools', 'translate')}</a>
                                <a href={site.lexiconUrl}>{__('Lexicon', 'translate')}</a>
                            </TableCell>
                        </TableRow>
                    ))}
                </Table>
            </div>
            {pager}
        </div>
    );
};
