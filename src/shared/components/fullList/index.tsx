import { Button, Modal, SelectControl } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import type { ReactNode } from 'react';
import { formatNumber } from '@/shared/lib/formatNumber';

export type FullListSort<T> = { value: string; label: string; compare: (a: T, b: T) => number };
export type FullListColumn<T> = { label: string; cell: (item: T) => ReactNode; end?: boolean; wide?: boolean };

type FullListProps<T> = {
	items: T[];
	rowKey: (item: T) => string;
	searchText: (item: T) => string;
	sorts: FullListSort<T>[];
	columns: FullListColumn<T>[];
	searchLabel: string;
	noMatch: string;
	pageSize?: number;
};

export const PREVIEW_COUNT = 4;
const PAGE_SIZE = 10;

type FullListState<T> = Pick<FullListProps<T>, 'items' | 'searchText' | 'sorts' | 'searchLabel' | 'noMatch' | 'pageSize'> & { keep?: (item: T) => boolean };

/** The search, sort and paging of a list: every item while it fits one page, controls and a pager once it is longer. */
export const useFullList = <T,>({ items, searchText, sorts, searchLabel, noMatch, pageSize = PAGE_SIZE, keep }: FullListState<T>) => {
	const [sort, setSort] = useState(sorts[0]?.value ?? '');
	const [search, setSearch] = useState('');
	const [page, setPage] = useState(0);
	const controls = items.length > pageSize;
	const needle = search.trim().toLocaleLowerCase();
	const compare = sorts.find(option => option.value === sort)?.compare;
	const matching = useMemo(() => {
		const found = items.filter(item => (!keep || keep(item)) && searchText(item).toLocaleLowerCase().includes(needle));
		return compare ? found.sort(compare) : found;
	}, [items, needle, compare, searchText, keep]);
	const current = Math.min(page, Math.max(0, Math.ceil(matching.length / pageSize) - 1));
	const start = current * pageSize;

	return {
		shown: controls ? matching.slice(start, start + pageSize) : matching,
		filters: controls && (
			<>
				{sorts.length > 1 && (
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={__('Sort by', 'translate')}
						value={sort}
						options={sorts.map(option => ({ value: option.value, label: option.label }))}
						onChange={value => { setSort(value); setPage(0); }}
					/>
				)}
				<input
					type="search"
					className="min-w-48 flex-1 rounded-sm border border-translatewp-border px-3 py-2"
					placeholder={searchLabel}
					aria-label={searchLabel}
					value={search}
					onChange={event => { setSearch(event.target.value); setPage(0); }}
				/>
			</>
		),
		pager: controls && (
			<div className="flex flex-wrap items-center justify-between gap-3">
				<Button variant="secondary" disabled={current === 0} onClick={() => setPage(current - 1)}>
					{__('Previous', 'translate')}
				</Button>
				<span aria-live="polite" className="text-sm">
					{matching.length > 0
						? sprintf(
							// translators: 1: first shown, 2: last shown, 3: matching items.
							__('%1$s–%2$s of %3$s', 'translate'),
							formatNumber(start + 1), formatNumber(Math.min(start + pageSize, matching.length)),
							formatNumber(matching.length)
						)
						: noMatch}
				</span>
				<Button variant="secondary" disabled={start + pageSize >= matching.length} onClick={() => setPage(current + 1)}>
					{__('Next', 'translate')}
				</Button>
			</div>
		),
	};
};

/** A table of every item: searchable, sortable and paged once it is longer than one page. */
export const FullList = <T,>({ rowKey, columns, ...state }: FullListProps<T>) => {
	const { shown, filters, pager } = useFullList(state);

	return (
		<div className="flex flex-col gap-3">
			{filters}
			<table className="w-full border-collapse text-start text-sm">
				<thead>
					<tr className="border-b border-translatewp-border text-xs text-translatewp-muted">
						{columns.map(column => (
							<th key={column.label} scope="col"
								className={`px-1 py-2 ${column.end ? 'text-end' : 'text-start'} ${column.wide ? 'w-[53%]' : ''}`}>
								{column.label}
							</th>
						))}
					</tr>
				</thead>
				<tbody>
					{shown.map(item => (
						<tr key={rowKey(item)} className="border-b border-translatewp-border">
							{columns.map(column => (
								<td key={column.label} className={`px-1 py-2 ${column.end ? 'whitespace-nowrap text-end' : ''}`}>
									{column.cell(item)}
								</td>
							))}
						</tr>
					))}
				</tbody>
			</table>
			{pager}
		</div>
	);
};

export const FullListModal = <T,>({ title, onClose, ...list }: FullListProps<T> & { title: string; onClose: () => void }) => (
	<Modal title={title} onRequestClose={onClose} className="w-[650px]! max-w-[95vw]! rounded-xl!">
		<FullList {...list} />
	</Modal>
);

/** A "View all" link that opens every item of a list in a dialog. */
export const ViewAll = <T,>({ label, title, ...list }: FullListProps<T> & { label: string; title: string }) => {
	const [open, setOpen] = useState(false);

	return (
		<>
			<Button variant="link" className="self-start" onClick={() => setOpen(true)}>{label}</Button>
			{open && <FullListModal title={title} onClose={() => setOpen(false)} {...list} />}
		</>
	);
};

/** Shows the first few items of a longer list and opens every item in a dialog. */
export const Preview = <T,>({ items, count, renderItem, rowKey, viewAll, title, caption, list, gap = 'gap-3' }: {
	items: T[];
	count: number;
	renderItem: (item: T) => ReactNode;
	rowKey: (item: T) => string;
	viewAll: (total: number) => string;
	title: string;
	caption?: (shown: number, total: number) => string;
	list: Omit<FullListProps<T>, 'items' | 'rowKey'>;
	gap?: string;
}) => (
	<>
		{items.length > count && caption && (
			<p className="m-0! text-sm text-translatewp-muted">{caption(count, items.length)}</p>
		)}
		<ul className={`m-0! flex list-none flex-col p-0 ${gap}`}>
			{items.slice(0, count).map(item => (
				<li key={rowKey(item)} className="m-0!">{renderItem(item)}</li>
			))}
		</ul>
		{items.length > count && (
			<ViewAll label={viewAll(items.length)} title={title} items={items} rowKey={rowKey} {...list} />
		)}
	</>
);
