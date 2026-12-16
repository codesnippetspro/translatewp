import {
    normalizeJobEventKind,
} from '@/shared/lib/jobEvents';

describe('normalizeJobEventKind', () =>
{
    it('accepts known kinds and maps hostile values to unknown', () =>
    {
        expect(normalizeJobEventKind('quota_block')).toBe('quota_block');
        expect(normalizeJobEventKind('rate_limit_block')).toBe('rate_limit_block');
        expect(normalizeJobEventKind('<script>alert(1)</script>')).toBe('unknown');
        expect(normalizeJobEventKind('')).toBe('unknown');
    });
});

