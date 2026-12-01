const CONTENT_SELECTOR = 'a, button, input, select, textarea, img, svg, [role="button"]';
const LEVELS = 3;

const overlaps = (a: DOMRect, b: DOMRect): boolean =>
    Math.min(a.right, b.right) - Math.max(a.left, b.left) > 1
    && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 1;

const hasContent = (element: Element): boolean =>
    element.matches(CONTENT_SELECTOR) || element.querySelector(CONTENT_SELECTOR) !== null || (element.textContent ?? '').trim() !== '';

/** How far the page runs past the screen's width, with nothing placed yet. */
export const pageOverflow = (): number =>
    Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth);

/** Whether a placed switcher sits on top of a visible neighbour, runs off the screen, or pushes the page wider than it was. */
export const placementCollides = (host: HTMLElement, overflowBefore = 0): boolean =>
{
    if (pageOverflow() > overflowBefore + 1) return true;
    const box = host.getBoundingClientRect();
    if (box.width === 0 || box.height === 0) return false;
    if (box.right > document.documentElement.clientWidth + 1 || box.left < -1) return true;

    let node: Element = host;
    for (let level = 0; level < LEVELS && node.parentElement && node.parentElement !== document.body; level++)
    {
        for (const sibling of Array.from(node.parentElement.children))
        {
            if (sibling === node || sibling.matches('script, style, link') || !hasContent(sibling)) continue;
            const rect = sibling.getBoundingClientRect();
            if (rect.width === 0 || rect.height === 0 || getComputedStyle(sibling).visibility === 'hidden') continue;
            if (overlaps(box, rect)) return true;
        }
        node = node.parentElement;
    }

    return false;
};
