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
