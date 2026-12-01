import { placementCollides } from '../placementCollision';

const rect = (left: number, top: number, width: number, height: number): DOMRect =>
	({ left, top, width, height, right: left + width, bottom: top + height, x: left, y: top, toJSON: () => ({}) }) as DOMRect;

const at = (element: Element, box: DOMRect) => { element.getBoundingClientRect = () => box; };

const header = (flag: DOMRect, button: DOMRect) =>
{
	document.body.innerHTML = '<header><div class="row"><a class="cta" href="/x">Get Started</a><span id="host"><button>EN</button></span></div></header>';
	const host = document.getElementById('host') as HTMLElement;
	at(host, flag);
	at(document.querySelector('.cta') as Element, button);
	return host;
};

beforeEach(() => Object.defineProperty(document.documentElement, 'clientWidth', { configurable: true, value: 390 }));

it('a placed switcher on top of a neighbouring button collides', () => {
	expect(placementCollides(header(rect(200, 10, 90, 36), rect(150, 10, 120, 36)))).toBe(true);
});

it('a placed switcher with room beside its neighbour does not collide', () => {
	expect(placementCollides(header(rect(280, 10, 90, 36), rect(150, 10, 120, 36)))).toBe(false);
});

it('a placed switcher running off the screen collides', () => {
	expect(placementCollides(header(rect(330, 10, 90, 36), rect(150, 10, 120, 36)))).toBe(true);
});

it('an empty host never collides', () => {
	expect(placementCollides(header(rect(0, 0, 0, 0), rect(0, 0, 120, 36)))).toBe(false);
});

describe('a placement that pushes a neighbour off the screen', () => {
	const scroll = (width: number) => Object.defineProperty(document.documentElement, 'scrollWidth', { configurable: true, value: width });

	it('collides when the page became wider than it was before the placement', () => {
		scroll(419);
		expect(placementCollides(header(rect(200, 10, 90, 36), rect(20, 10, 106, 36)), 0)).toBe(true);
	});

	it('does not collide when the page was already that wide', () => {
		scroll(419);
		expect(placementCollides(header(rect(200, 10, 90, 36), rect(20, 10, 106, 36)), 29)).toBe(false);
	});
});
