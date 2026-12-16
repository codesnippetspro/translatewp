import { Button } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { type FullListColumn, FullListModal, PREVIEW_COUNT } from '@/shared/components/fullList';

import { formatNumber } from '@/shared/lib/formatNumber';

export type LanguageProgressRow = { locale: string; name: string; ready: number; total: number };


type Sort = 'left' | 'name' | 'ready';

const leftOf = (row: LanguageProgressRow) => Math.max(0, row.total - row.ready);
const shareOf = (row: LanguageProgressRow) => (row.total > 0 ? row.ready / row.total : 0);
const byName = (a: LanguageProgressRow, b: LanguageProgressRow) => a.name.localeCompare(b.name);
const SORTS: Record<Sort, (a: LanguageProgressRow, b: LanguageProgressRow) => number> = {
	left: (a, b) => leftOf(b) - leftOf(a) || Number(a.total === 0) - Number(b.total === 0) || byName(a, b),
	name: byName,
	ready: (a, b) => shareOf(b) - shareOf(a) || byName(a, b),
};

export const byMostLeft = SORTS.left;

const leftLabel = (row: LanguageProgressRow) => {
	if (row.total === 0) {
		return __('No pages yet', 'translate');
	}

	return leftOf(row) > 0
		? sprintf(
			// translators: %s: number of page translations not ready yet.
			__('%s left', 'translate'), formatNumber(leftOf(row))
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
			__('%1$s of %2$s pages ready', 'translate'), formatNumber(row.ready), formatNumber(row.total)
		)}
	>
		<div className="h-full rounded-full bg-translatewp-success" style={{ width: `${shareOf(row) * 100}%` }} />
	</div>
);

export const LanguageProgress = ({ rows }: { rows: LanguageProgressRow[] }) => {
	const [open, setOpen] = useState(false);
	const sorted = useMemo(() => [...rows].sort(SORTS.left), [rows]);
	const left = sorted.reduce((sum, row) => sum + leftOf(row), 0);
	const shown = sorted.slice(0, PREVIEW_COUNT);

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
							formatNumber(left)
						)
						: sprintf(
							// translators: %s: number of active translation languages.
							_n('%s language ready', 'All %s languages ready', sorted.length, 'translate'),
							formatNumber(sorted.length)
						)}
				</h3>
				{sorted.length > PREVIEW_COUNT && (
					<p className="m-0! text-sm text-translatewp-muted">
						{left > 0
							? sprintf(
								// translators: 1: languages shown, 2: all active languages.
								__('Most pages left · %1$s of %2$s languages', 'translate'),
								formatNumber(PREVIEW_COUNT), formatNumber(sorted.length)
							)
							: sprintf(
								// translators: 1: languages shown, 2: all active languages.
								__('Showing %1$s of %2$s languages', 'translate'),
								formatNumber(PREVIEW_COUNT), formatNumber(sorted.length)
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
				{sorted.length > PREVIEW_COUNT
					? sprintf(
						// translators: %s: number of active translation languages.
						__('View all %s languages →', 'translate'), formatNumber(sorted.length)
					)
					: __('View page counts →', 'translate')}
			</Button>
			{open && <LanguageProgressList rows={sorted} onClose={() => setOpen(false)} />}
		</div>
	);
};

const LIST_SORTS = [
	{ value: 'left', label: __('Most pages left', 'translate'), compare: SORTS.left },
	{ value: 'name', label: __('Language A–Z', 'translate'), compare: SORTS.name },
	{ value: 'ready', label: __('Highest readiness', 'translate'), compare: SORTS.ready },
];

const LIST_COLUMNS: FullListColumn<LanguageProgressRow>[] = [
	{ label: __('Language', 'translate'), wide: true, cell: row => <><div className="mb-1">{row.name}</div><LanguageBar row={row} /></> },
	{
		label: __('Ready', 'translate'), end: true, cell: row => sprintf(
			// translators: 1: ready pages, 2: tracked pages.
			__('%1$s / %2$s', 'translate'), formatNumber(row.ready), formatNumber(row.total)
		),
	},
	{ label: __('Left', 'translate'), end: true, cell: row => (leftOf(row) > 0 ? formatNumber(leftOf(row)) : leftLabel(row)) },
];

const LanguageProgressList = ({ rows, onClose }: { rows: LanguageProgressRow[]; onClose: () => void }) => (
	<FullListModal
		title={__('All languages', 'translate')}
		onClose={onClose}
		items={rows}
		rowKey={row => row.locale}
		searchText={row => row.name}
		sorts={LIST_SORTS}
		columns={LIST_COLUMNS}
		searchLabel={__('Find a language', 'translate')}
		noMatch={__('No matching languages', 'translate')}
	/>
);
