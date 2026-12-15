import { payloadFromSiteTexts } from '@/shared/lib/translations/siteTexts';

describe('a group\'s translation from the page\'s stored texts', () =>
{
    const texts = { Contact: 'Kontakt', 'Call us today.': 'Rufen Sie uns heute an.' };

    it('translates the stored items and keeps the others as written, under the same item ids', () =>
    {
        expect(payloadFromSiteTexts('⟪item_0001⟫Contact⟪item_0002⟫Hello Ana⟪item_0003⟫Call us today.', texts))
            .toBe('⟪item_0001⟫Kontakt⟪item_0002⟫Hello Ana⟪item_0003⟫Rufen Sie uns heute an.');
    });

    it('is null when none of the group\'s texts is stored, so the group is left alone', () =>
    {
        expect(payloadFromSiteTexts('⟪item_0001⟫Hello Ana', texts)).toBeNull();
    });

    it('does not take a text named like an object property for a stored one', () =>
    {
        expect(payloadFromSiteTexts('⟪item_0001⟫constructor⟪item_0002⟫toString', texts)).toBeNull();
        expect(payloadFromSiteTexts('⟪item_0001⟫constructor⟪item_0002⟫Contact', texts)).toBe('⟪item_0001⟫constructor⟪item_0002⟫Kontakt');
    });
});
