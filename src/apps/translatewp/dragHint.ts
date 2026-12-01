import { useEffect, useState } from '@wordpress/element';

// A first-time line in edit mode. Once the owner closes it, or has done what it
// says once, it never comes back in this browser. Storage that cannot be read
// or written leaves it shown for this visit only.
const createHint = (storageKey: string) =>
{
    const listeners = new Set<() => void>();
    const read = (): boolean =>
    {
        try
        {
            return window.localStorage.getItem(storageKey) === '1';
        }
        catch
        {
            return false;
        }
    };
    let done = read();

    return {
        isDone: (): boolean => done,
        finish(): void
        {
            if (done) return;
            done = true;
            try
            {
                window.localStorage.setItem(storageKey, '1');
            }
            catch
            {
                // Kept for this visit only.
            }
            for (const listener of listeners) listener();
        },
        /** For tests: forget the dismissal. */
        reset(): void
        {
            done = false;
            try
            {
                window.localStorage.removeItem(storageKey);
            }
            catch
            {
                // Nothing to forget.
            }
        },
        useDone(): boolean
        {
            const [value, setValue] = useState(done);
            useEffect(() =>
            {
                const listener = () => setValue(done);
                listeners.add(listener);
                return () => { listeners.delete(listener); };
            }, []);
            return value;
        },
    };
};

export const dragHint = createHint('translatewp-drag-hint-done');
export const placementHint = createHint('translatewp-placement-hint-done');

export const useDragHintDone = (): boolean => dragHint.useDone();
export const usePlacementHintDone = (): boolean => placementHint.useDone();
