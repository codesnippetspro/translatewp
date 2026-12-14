import { Button, Modal, SelectControl } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { formatMetric } from './InsightCharts';

export type LanguageProgressRow = { locale: string; name: string; ready: number; total: number };

const SHOWN = 4;
const PAGE_SIZE = 10;

type Sort = 'left' | 'name' | 'ready';

const leftOf = (row: LanguageProgressRow) => Math.max(0, row.total - row.ready);
const shareOf = (row: LanguageProgressRow) => (row.total > 0 ? row.ready / row.total : 0);
const byName = (a: LanguageProgressRow, b: LanguageProgressRow) => a.name.localeCompare(b.name);
const SORTS: Record<Sort, (a: LanguageProgressRow, b: LanguageProgressRow) => number> = {
	left: (a, b) => leftOf(b) - leftOf(a) || Number(a.total === 0) - Number(b.total === 0) || byName(a, b),
	name: byName,
	ready: (a, b) => shareOf(b) - shareOf(a) || byName(a, b),
};

const leftLabel = (row: LanguageProgressRow) => {
	if (row.total === 0) {
		return __('No pages yet', 'translate');
	}

	return leftOf(row) > 0
		? sprintf(
			// translators: %s: number of page translations not ready yet.
			__('%s left', 'translate'), formatMetric(leftOf(row))
		)
		: __('Ready', 'translate');
};

export const LanguageBar = ({ row }: { row: LanguageProgressRow }) => (
	<div
		className="h-2 w-full overflow-hidden rounded-full bg-[#e1e6e9]"
		role="progressbar"
		aria-label={sprintf(
			// translators: %s: language name.
			__('%s: pages ready', 'translate'), row.name
		)}
		aria-valuemin={0}
		aria-valuemax={row.total}
		aria-valuenow={row.ready}
		title={sprintf(
			// translators: 1: ready pages, 2: tracked pages.
			__('%1$s of %2$s pages ready', 'translate'), formatMetric(row.ready), formatMetric(row.total)
		)}
	>
		<div className="h-full rounded-full bg-translatewp-success" style={{ width: `${shareOf(row) * 100}%` }} />
	</div>
);

export const LanguageProgress = ({ rows }: { rows: LanguageProgressRow[] }) => {
	const [open, setOpen] = useState(false);
	const sorted = useMemo(() => [...rows].sort(SORTS.left), [rows]);
	const left = sorted.reduce((sum, row) => sum + leftOf(row), 0);
	const shown = sorted.slice(0, SHOWN);

	if (sorted.length === 0) {
		return null;
	}

	return (
		<div className="flex flex-col gap-3">
			<div>
				<h3 className="m-0! text-base! font-semibold">
					{left > 0
						? sprintf(
							// translators: %s: number of page translations not ready yet.
							_n('%s page translation left', '%s page translations left', left, 'translate'),
							formatMetric(left)
						)
						: sprintf(
							// translators: %s: number of active translation languages.
							_n('%s language ready', 'All %s languages ready', sorted.length, 'translate'),
							formatMetric(sorted.length)
						)}
				</h3>
				{sorted.length > SHOWN && (
					<p className="m-0! text-sm text-translatewp-muted">
						{left > 0
							? sprintf(
								// translators: 1: languages shown, 2: all active languages.
								__('Most pages left · %1$s of %2$s languages', 'translate'),
								formatMetric(SHOWN), formatMetric(sorted.length)
							)
							: sprintf(
								// translators: 1: languages shown, 2: all active languages.
								__('Showing %1$s of %2$s languages', 'translate'),
								formatMetric(SHOWN), formatMetric(sorted.length)
							)}
					</p>
				)}
			</div>
			<ul className="m-0! flex list-none flex-col gap-3 p-0">
				{shown.map(row => (
					<li key={row.locale} className="m-0! flex flex-col gap-1">
						<div className="flex items-baseline justify-between gap-3 text-sm">
							<span>{row.name}</span>
							<span className="whitespace-nowrap font-semibold">{leftLabel(row)}</span>
						</div>
						<LanguageBar row={row} />
					</li>
				))}
			</ul>
			<Button variant="link" className="self-start" onClick={() => setOpen(true)}>
				{sorted.length > SHOWN
					? sprintf(
						// translators: %s: number of active translation languages.
						__('View all %s languages →', 'translate'), formatMetric(sorted.length)
					)
					: __('View page counts →', 'translate')}
			</Button>
			{open && <LanguageProgressList rows={sorted} onClose={() => setOpen(false)} />}
		</div>
	);
};

const LanguageProgressList = ({ rows, onClose }: { rows: LanguageProgressRow[]; onClose: () => void }) => {
	const [sort, setSort] = useState<Sort>('left');
	const [search, setSearch] = useState('');
	const [page, setPage] = useState(0);
	const needle = search.trim().toLocaleLowerCase();
	const matching = useMemo(
		() => rows.filter(row => row.name.toLocaleLowerCase().includes(needle)).sort(SORTS[sort]),
		[rows, needle, sort]
	);
	const start = page * PAGE_SIZE;

	return (
		<Modal title={__('All languages', 'translate')} onRequestClose={onClose}
			className="w-[650px]! max-w-[95vw]! rounded-xl!">
			<div className="flex flex-col gap-3">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={__('Sort by', 'translate')}
					value={sort}
					options={[
						{ value: 'left', label: __('Most pages left', 'translate') },
						{ value: 'name', label: __('Language A–Z', 'translate') },
						{ value: 'ready', label: __('Highest readiness', 'translate') },
					]}
					onChange={value => { setSort(value as Sort); setPage(0); }}
				/>
				<input
					type="search"
					className="w-full rounded-sm border border-translatewp-border px-3 py-2"
					placeholder={__('Find a language', 'translate')}
					aria-label={__('Find a language', 'translate')}
					value={search}
					onChange={event => { setSearch(event.target.value); setPage(0); }}
				/>
				<table className="w-full border-collapse text-start text-sm">
					<thead>
						<tr className="border-b border-translatewp-border text-xs text-translatewp-muted">
							<th scope="col" className="w-[53%] px-1 py-2 text-start">{__('Language', 'translate')}</th>
							<th scope="col" className="px-1 py-2 text-end">{__('Ready', 'translate')}</th>
							<th scope="col" className="px-1 py-2 text-end">{__('Left', 'translate')}</th>
						</tr>
					</thead>
					<tbody>
						{matching.slice(start, start + PAGE_SIZE).map(row => (
							<tr key={row.locale} className="border-b border-translatewp-border">
								<td className="px-1 py-2">
									<div className="mb-1">{row.name}</div>
									<LanguageBar row={row} />
								</td>
								<td className="whitespace-nowrap px-1 py-2 text-end">
									{sprintf(
										// translators: 1: ready pages, 2: tracked pages.
										__('%1$s / %2$s', 'translate'), formatMetric(row.ready), formatMetric(row.total)
									)}
								</td>
								<td className="whitespace-nowrap px-1 py-2 text-end">
									{leftOf(row) > 0 ? formatMetric(leftOf(row)) : leftLabel(row)}
								</td>
							</tr>
						))}
					</tbody>
				</table>
				<div className="flex flex-wrap items-center justify-between gap-3">
					<Button variant="secondary" disabled={page === 0} onClick={() => setPage(page - 1)}>
						{__('Previous', 'translate')}
					</Button>
					<span aria-live="polite" className="text-sm">
						{matching.length > 0
							? sprintf(
								// translators: 1: first shown, 2: last shown, 3: matching languages.
								__('%1$s–%2$s of %3$s', 'translate'),
								formatMetric(start + 1), formatMetric(Math.min(start + PAGE_SIZE, matching.length)),
								formatMetric(matching.length)
							)
							: __('No matching languages', 'translate')}
					</span>
					<Button variant="secondary" disabled={start + PAGE_SIZE >= matching.length} onClick={() => setPage(page + 1)}>
						{__('Next', 'translate')}
					</Button>
				</div>
			</div>
		</Modal>
	);
};
