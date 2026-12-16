import { __, _n, sprintf } from '@wordpress/i18n';

import { formatNumber } from '@/shared/lib/formatNumber';

export const NAMES_SHOWN = 3;

/** Names for a sentence: all of them up to three, past that the first three and how many more. */
export const nameList = (names: string[]): string =>
{
    /* translators: placed between the names of a list, as in "German, French". */
    const separator = __(', ', 'translate');
    if (names.length <= NAMES_SHOWN) {
        return names.join(separator);
    }
    const more = names.length - NAMES_SHOWN;

    return sprintf(
        /* translators: 1: the first names, 2: how many more names there are. */
        _n('%1$s and %2$s more', '%1$s and %2$s more', more, 'translate'),
        names.slice(0, NAMES_SHOWN).join(separator),
        formatNumber(more)
    );
};
