import { TextEncoder } from 'util';

if (typeof globalThis.TextEncoder === 'undefined')
{
    globalThis.TextEncoder = TextEncoder as typeof globalThis.TextEncoder;
}

import { TranslationEngine } from '@/shared/lib/translations/TranslationEngine';
import { CacheFirstTranslator } from '@/shared/lib/translations/CacheFirstTranslator';
import { DOMExtractor } from '@/shared/lib/translations/DOMExtractor';
import { HydrationStore, type HydrationBackend } from '@/shared/lib/translations/hydrationStore';
import { MissReportCoalescer } from '@/shared/lib/translations/MissReportCoalescer';
import { TranslationCacheClient } from '@/shared/lib/translations/TranslationCacheClient';
import { segmentRegistry } from '@/shared/lib/translations/segmentRegistry';
import golden from '../../../../../tests/fixtures/translation-fingerprint-golden.json';

type GoldenVector = { id: string; settings: Window['TranslateWP']['options']['ai_settings'] };
const settings = (golden.vectors as GoldenVector[]).find(vector => vector.id === 'basic-proxy-fixture')!.settings;
const API_BASE = 'https://api.example.test';

class MemoryBackend implements HydrationBackend
{
    rows = new Map<string, string>();
    async getMany(hashes: string[]): Promise<Map<string, string>> { return new Map(hashes.filter(hash => this.rows.has(hash)).map(hash => [hash, this.rows.get(hash)!])); }
    async putMany(entries: Map<string, string>): Promise<void> { for (const [hash, payload] of entries) this.rows.set(hash, payload); }
    async touch(): Promise<void> {}
    async evictLeastRecentlyUsed(): Promise<void> {}
    async estimateBytes(): Promise<number> { return 0; }
}

const original = window.TranslateWP;
const setPage = (personal: boolean, editor: Record<string, unknown> = {}): void =>
{
    Object.defineProperty(window, 'TranslateWP', {
        value: {
            context: { site_id: 'site-1', translation_base_url: 'https://example.com/wp-json/translatewp/v1/translation', remote_api_base: API_BASE, home_url: 'https://example.com', domain: 'example.com', cache_version: 1, personal, ...editor },
            options: { ai_settings: settings },
            ...(editor.site_texts ? { canManage: true } : {}),
        },
        configurable: true,
        writable: true,
    });
};

const run = async (personal: boolean, editor: Record<string, unknown> = {}, browserHolds = true): Promise<{ calls: string[]; texts: string[] }> =>
{
    setPage(personal, editor);
    document.body.innerHTML = '<main><p>Hello world</p><p>Order 4711 for Ana Berzina, Main Street 7</p></main>';
    const plan = await new TranslationCacheClient({ sourceLang: 'en', targetLang: 'es', siteId: 'site-1', apiBaseUrl: API_BASE, aiSettings: settings }).prepare(new DOMExtractor().extract(document.body));
    const known = plan.groupsForCache.find(group => group.markerPayload.includes('Hello world'))!;
    const backend = new MemoryBackend();
    if (browserHolds) backend.rows.set(known.hash, known.markerPayload.replace('Hello world', 'Hola mundo'));

    const calls: string[] = [];
    const fetchImpl = (async (url: string) =>
    {
        calls.push(String(url));
        return { ok: true, status: 200, json: async () => ({ items: {}, accepted: 0, acceptedHashes: [], retryHashes: [] }) } as Response;
    }) as unknown as typeof fetch;
    const globalFetch = globalThis.fetch;
    globalThis.fetch = fetchImpl;
    const translator = new CacheFirstTranslator({ sourceLang: 'en', targetLang: 'es', store: new HydrationStore(backend), fetchImpl, delay: async () => {}, random: () => 0, missCoalescer: new MissReportCoalescer({ fetchImpl, delay: async () => {}, random: () => 0 }) });
    translator._createCacheClient = () => new TranslationCacheClient({ sourceLang: 'en', targetLang: 'es', siteId: 'site-1', apiBaseUrl: API_BASE, aiSettings: settings, fetchImpl, sampleOrigin: () => false });
    await new TranslationEngine({ sourceLang: 'en', targetLang: 'es', translator }).run(document.body);
    translator.reportServedTiming({ language: 'es' } as never);
    globalThis.fetch = globalFetch;

    return { calls, texts: Array.from(document.querySelectorAll('p')).map(node => node.textContent ?? '') };
};

afterEach(() =>
{
    Object.defineProperty(window, 'TranslateWP', { value: original, configurable: true, writable: true });
    document.body.innerHTML = '';
    segmentRegistry.clear();
});

describe('a page that may hold a person\'s data', () =>
{
    it('applies only what the browser already holds and sends nothing: no lookup, no hash, no miss, no telemetry', async () =>
    {
        const { calls, texts } = await run(true);
        expect(texts).toEqual(['Hola mundo', 'Order 4711 for Ana Berzina, Main Street 7']);
        expect(calls).toEqual([]);
    });

    it('an ordinary page still asks the service for what the browser does not hold', async () =>
    {
        const { calls } = await run(false);
        expect(calls.some(url => url.includes('/v1/translation/cache/lookup'))).toBe(true);
    });

    it('on a page opened for the editor applies the site\'s stored texts in the browser, keeps them selectable, and sends nothing', async () =>
    {
        const { calls, texts } = await run(true, { requested_locale: 'es', site_texts: { 'Hello world': 'Hola mundo' } }, false);
        expect(texts).toEqual(['Hola mundo', 'Order 4711 for Ana Berzina, Main Street 7']);
        expect(segmentRegistry.all().map(segment => segment.sourceText)).toEqual(['Hello world']);
        expect(calls).toEqual([]);
    });

    it('uses the stored texts only for the language they were stored in', async () =>
    {
        const { texts } = await run(true, { requested_locale: 'de', site_texts: { 'Hello world': 'Hallo Welt' } }, false);
        expect(texts[0]).toBe('Hello world');
    });

    it('keeps what the browser already holds, such as a correction just saved, over the site\'s stored text', async () =>
    {
        const { texts, calls } = await run(true, { requested_locale: 'es', site_texts: { 'Hello world': 'Texto del sitio' } }, true);
        expect(texts[0]).toBe('Hola mundo');
        expect(calls).toEqual([]);
    });

    it('applies no stored texts on an ordinary visitor page that carries none', async () =>
    {
        const { texts } = await run(true, { requested_locale: 'es' }, false);
        expect(texts[0]).toBe('Hello world');
    });
});
