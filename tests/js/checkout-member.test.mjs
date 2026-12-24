import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { blockedBy, cardState, draftOf, keptPicks, linkOf, maxPoints, ordersForAnother, pickVoucher, pollDelay, reaches, savings, voucherDiscount, withoutPrefix } from '../../resources/js/checkout-member/logic.js';

const rp = (value) => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);
const stampA = { id: 'stamp-a', kind: 'stamp', label: 'Stempel A', value: 50000, min_spend: 100000 };
const stampB = { id: 'stamp-b', kind: 'stamp', label: 'Stempel B', value: 80000, min_spend: 300000 };
const tier = (number, minimum = 0) => ({ id: `tier-${number}`, kind: 'tier', label: `Tier ${number}`, value: 20000, min_spend: minimum });

test('the page counts what the server counts (tests/fixtures/member-savings.json)', () => {
    const cases = JSON.parse(readFileSync(new URL('../fixtures/member-savings.json', import.meta.url), 'utf8'));
    assert.ok(cases.length >= 10);
    for (const { name, goods, balance, vouchers, ...expected } of cases) {
        const discount = voucherDiscount(goods, vouchers);
        assert.deepEqual({ reaches: reaches(goods, vouchers), voucher_discount: discount, max_points: maxPoints(goods, balance, discount) }, expected, name);
    }
});

test('the card follows the answer and the code this tab opened WhatsApp with', () => {
    const waiting = { state: 'waiting', code: 'PAKAI-POIN-7K4M-2QXP' };
    assert.equal(cardState({ state: 'ready' }), 'ready');
    assert.equal(cardState(waiting), 'ready', 'a code nobody sent yet');
    assert.equal(cardState(waiting, { tapped: 'PAKAI-POIN-7K4M-2QXP' }), 'waiting');
    assert.equal(cardState(waiting, { tapped: 'PAKAI-POIN-3333-4444' }), 'expired', 'the sent code ran out; the new one is ready for "Kirim ulang"');
    assert.equal(cardState({ state: 'expired' }), 'ready');
    assert.equal(cardState({ state: 'expired' }, { tapped: 'PAKAI-POIN-3333-4444' }), 'expired');
    assert.equal(cardState({ state: 'hidden' }, { tapped: 'PAKAI-POIN-7K4M-2QXP' }), 'hidden');
    assert.equal(cardState({ state: 'hidden' }, { tapped: 'PAKAI-POIN-7K4M-2QXP', resent: true }), 'waiting');
    for (const state of ['off', 'member', 'not_member', 'unavailable']) assert.equal(cardState({ state }, { tapped: 'X' }), state);
});

test('a link is offered only while the server would keep its code', () => {
    const answer = { code: 'PAKAI-POIN-7K4M-2QXP', url: 'https://wa.me/62800', expires_in: 1800 };
    assert.deepEqual(linkOf(answer, 1000), { code: answer.code, url: answer.url, staleAt: 1000 + 1480 * 1000 });
    assert.ok(linkOf({ ...answer, expires_in: 301 }, 1000).staleAt < 1000, 'with 5 minutes left the next tap needs a new code');
    assert.equal(linkOf({ state: 'ready' }, 1000), null);
});

test('questions come every 2 seconds, then every 5', () => {
    assert.deepEqual([0, 1, 5, 6, 8, 11, 60].map(pollDelay), [2000, 2000, 2000, 2500, 3500, 5000, 5000]);
});

test('a second stamp voucher replaces the first; tier vouchers go together', () => {
    const vouchers = [stampA, stampB, tier(1), tier(2)];
    let picked = pickVoucher(vouchers, [], 'stamp-a', true);
    picked = pickVoucher(vouchers, picked, 'tier-1', true);
    assert.deepEqual(picked, ['stamp-a', 'tier-1']);
    picked = pickVoucher(vouchers, picked, 'stamp-b', true);
    assert.deepEqual(picked, ['tier-1', 'stamp-b']);
    assert.deepEqual(pickVoucher(vouchers, picked, 'tier-1', false), ['stamp-b']);
    assert.deepEqual(pickVoucher(vouchers, ['tier-1'], 'tier-1', true), ['tier-1']);
});

test('a voucher the goods do not reach says from what amount, its own or together with the ones picked', () => {
    const vouchers = [stampA, stampB, tier(1, 250000)];
    assert.equal(blockedBy(250000, vouchers, [], stampA), '');
    assert.equal(blockedBy(250000, vouchers, [], stampB), `Min. belanja ${rp(300000)}`);
    assert.equal(blockedBy(300000, vouchers, ['stamp-a'], stampB), '', 'the first stamp voucher makes room');
    assert.equal(blockedBy(249999, vouchers, ['stamp-a'], vouchers[2]), `Min. belanja ${rp(250000)}`, 'its own first: unticking the other would not help');
    assert.equal(blockedBy(400000, vouchers, ['stamp-b'], vouchers[2]), `Kalau digabung, min. belanja ${rp(550000)}`);
    assert.equal(blockedBy(550000, vouchers, ['stamp-b'], vouchers[2]), '');
    assert.equal(blockedBy(100000, vouchers, ['stamp-b'], stampB), '', 'a picked one can always be unticked');
});

test('a fourth tier voucher waits for its place', () => {
    const vouchers = [1, 2, 3, 4].map((number) => tier(number));
    assert.equal(blockedBy(900000, vouchers, ['tier-1', 'tier-2'], vouchers[3]), '');
    assert.equal(blockedBy(900000, vouchers, ['tier-1', 'tier-2', 'tier-3'], vouchers[3]), 'Maks. 3 voucher');
});

test('picks of an earlier try stay when the wallet and the goods still allow them', () => {
    const vouchers = [stampA, stampB, tier(1, 250000)];
    assert.deepEqual(keptPicks(600000, vouchers, ['stamp-b', 'tier-1', 'gone']), ['stamp-b', 'tier-1']);
    assert.deepEqual(keptPicks(400000, vouchers, ['stamp-b', 'tier-1']), ['stamp-b']);
    assert.deepEqual(keptPicks(400000, vouchers, ['stamp-a', 'stamp-b']), ['stamp-b'], 'one stamp voucher');
    assert.deepEqual(keptPicks(400000, [], ['stamp-a']), []);
});

test('vouchers go first, points fill what is left', () => {
    const wallet = { points: { balance: 2000, rupiah: 250 }, vouchers: [stampA, stampB] };
    assert.deepEqual(savings(300000, wallet, [], true), { most: 1200, used: 1200, discount: 300000 });
    assert.deepEqual(savings(300000, wallet, ['stamp-b'], true), { most: 880, used: 880, discount: 300000 });
    assert.deepEqual(savings(300000, wallet, ['stamp-b'], false), { most: 880, used: 0, discount: 80000 });
    assert.deepEqual(savings(50000, { ...wallet, vouchers: [{ ...stampA, min_spend: 0 }] }, ['stamp-a'], true), { most: 0, used: 0, discount: 50000 });
});

test('the proven number is the recipient\'s own, however it was typed, or another one', () => {
    for (const same of ['812 3450 0004', '0812-3450-0004', '+6281234500004', '6281234500004']) assert.equal(ordersForAnother('6281234500004', same), false);
    assert.equal(ordersForAnother('6281234500004', '812 0000 0202'), true);
    assert.equal(ordersForAnother('6281234500004', ''), true);
    assert.equal(withoutPrefix('+6281234500004'), '812 3450 0004', 'the field shows +62 in front');
    assert.equal(withoutPrefix('+14155550100'), '+14155550100');
});

test('the draft holds what was typed, without the keys of this page', () => {
    assert.deepEqual(draftOf([['_token', 'a'], ['checkout_quote', 'b'], ['checkout_key', 'c'], ['customer_name', 'Siti'], ['customer_note', 'x'.repeat(600)], ['vouchers[]', '1'], ['vouchers[]', '2']]),
        { customer_name: 'Siti', customer_note: 'x'.repeat(500), vouchers: ['1', '2'] });
    assert.deepEqual(draftOf([]), {});
});
