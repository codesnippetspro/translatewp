import { expect, request, test } from '@playwright/test';

import { seed, wp } from '../support/site';

const lastLine = (output: string): string => output.trim().split('\n').pop() ?? '';

const hasRandomContent = (): boolean =>
{
    const [major, minor] = lastLine(wp('core', 'version')).split('.').map(Number);
    return major > 7 || (major === 7 && minor >= 2);
};

const redirectOf = async (path: string): Promise<{ status: number; location: string }> =>
{
    const context = await request.newContext({ baseURL: process.env.TRANSLATEWP_E2E_URL ?? 'http://localhost:8889' });
    const response = await context.get(path, { maxRedirects: 0 });
    const result = { status: response.status(), location: response.headers().location ?? '' };
    await context.dispose();
    return result;
};

test.describe('a random-content redirect on a translated page', () =>
{
    test.skip(() => !hasRandomContent(), 'WordPress before 7.2 has no random-content redirect');

    let postId = '';

    test.beforeAll(() =>
    {
        seed();
        wp('eval', 'foreach ( get_posts( [ "post_type" => "post", "post_status" => "any", "numberposts" => -1, "fields" => "ids" ] ) as $id ) { wp_delete_post( $id, true ); }');
        postId = lastLine(wp('post', 'create', '--post_type=post', '--post_status=publish', '--post_title=Random target', '--post_name=random-target', '--porcelain'));
        wp('rewrite', 'flush', '--hard');
    });

    test('keeps the visitor in the language of the address they asked from', async () =>
    {
        for (const path of ['/de/random/', '/de/?random'])
        {
            const { status, location } = await redirectOf(path);
            expect(status, path).toBe(302);
            expect(new URL(location).pathname, path).toBe('/de/random-target/');
        }
    });

    test('leaves an address without a language folder as WordPress makes it', async () =>
    {
        const { status, location } = await redirectOf('/random/');
        expect(status).toBe(302);
        expect(new URL(location).pathname).toBe('/random-target/');
    });

    test('sends a post left out of translation to its own address', async () =>
    {
        wp('post', 'meta', 'update', postId, '_translatewp_exclude', '1');
        try
        {
            const { status, location } = await redirectOf('/de/random/');
            expect(status).toBe(302);
            expect(new URL(location).pathname).toBe('/random-target/');
        }
        finally
        {
            wp('post', 'meta', 'delete', postId, '_translatewp_exclude');
        }
    });

    test('never adds a language that is switched off', async () =>
    {
        wp('eval', '$list = \\TranslateWP\\Components\\Options::get( "languages.list", [] ); $list["fr"] = [ "locale" => "fr", "slug" => "fr", "active" => false, "default" => false ]; \\TranslateWP\\Components\\Options::update( "languages.list", $list );');
        const { location } = await redirectOf('/fr/random/');
        expect(location).not.toContain('/fr/');
    });
});
