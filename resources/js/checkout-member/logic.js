// MEMBER-03: the pure parts of "Pakai poin" on the checkout's step 2 (tests/js/checkout-member.test.mjs).
import { formatRupiah } from '../checkout-shipping/logic.js';
import { numberKey, phoneText } from '../checkout-steps/logic.js';

/**
 * What the card shows for the server's answer. `tapped` is the code this tab opened WhatsApp with: that code still waits for its
 * message, another one took the place of a code that ran out, and without one nothing was sent yet. `resent`: the number was
 * hidden and the customer has just sent the code from another one.
 */
export function cardState(answer, { tapped = null, resent = false } = {}) {
    switch (answer.state) {
        case 'waiting': return !tapped ? 'ready' : answer.code === tapped ? 'waiting' : 'expired';
        case 'expired': return tapped ? 'expired' : 'ready';
        case 'hidden': return resent ? 'waiting' : 'hidden';
        default: return answer.state;
    }
}

/** The server gives the same code while it is valid for more than 5 more minutes; a little sooner here, for a slow phone. */
const KEEP_CODE_SECONDS = 5 * 60 + 20;

/** The WhatsApp link of an answer and the moment (ms) from which the server would give another code; null without a link. */
export function linkOf({ code, url, expires_in: seconds }, now) {
    return code && url ? { code, url, staleAt: now + (seconds - KEEP_CODE_SECONDS) * 1000 } : null;
}

/** Milliseconds until the next question while the message is on its way: every 2 seconds first, growing to 5. */
export function pollDelay(asked) {
    return Math.min(5000, 2000 + Math.max(0, asked - 5) * 500);
}

/** The App takes at most this many vouchers of a kind on one order (App\Support\MemberSavings::MAX_VOUCHERS). */
export const MAX_VOUCHERS = { stamp: 1, tier: 3 };

const sum = (numbers) => numbers.reduce((total, number) => total + number, 0);
const chosen = (vouchers, picked) => vouchers.filter((voucher) => picked.includes(voucher.id));

/** Whether the goods reach the minimums of these vouchers together. */
export const reaches = (goods, vouchers) => vouchers.length === 0 || (goods > 0 && goods >= sum(vouchers.map((voucher) => voucher.min_spend)));

export const voucherDiscount = (goods, vouchers) => Math.min(Math.max(0, goods), sum(vouchers.map((voucher) => voucher.value)));

/** The most points this balance can put on the goods that the vouchers leave. */
export const maxPoints = (goods, balance, fromVouchers, rupiah = 250) => Math.max(0, Math.min(balance, Math.floor(Math.max(0, goods - fromVouchers) / rupiah)));

/** The picked vouchers after a tick or untick; a second stamp voucher takes the place of the first. */
export function pickVoucher(vouchers, picked, id, ticked) {
    const others = picked.filter((one) => one !== id);
    if (!ticked) return others;
    const stamps = chosen(vouchers, others).filter((voucher) => voucher.kind === 'stamp').map((voucher) => voucher.id);
    const replaces = vouchers.find((voucher) => voucher.id === id)?.kind === 'stamp';

    return [...others.filter((one) => !replaces || !stamps.includes(one)), id];
}

/** Why a voucher cannot join the picked ones, in the words of its row; '' when it can. */
export function blockedBy(goods, vouchers, picked, voucher) {
    if (picked.includes(voucher.id)) return '';
    const together = chosen(vouchers, pickVoucher(vouchers, picked, voucher.id, true));
    const most = MAX_VOUCHERS[voucher.kind] ?? 0;
    if (together.filter((one) => one.kind === voucher.kind).length > most) return `Maks. ${most} voucher`;
    if (!reaches(goods, [voucher])) return `Min. belanja ${formatRupiah(voucher.min_spend)}`;

    return reaches(goods, together) ? '' : `Kalau digabung, min. belanja ${formatRupiah(sum(together.map((one) => one.min_spend)))}`;
}

/** The picks of an earlier try that this wallet and these goods still allow. */
export const keptPicks = (goods, vouchers, wanted) => wanted.reduce((picked, id) => {
    const voucher = vouchers.find((one) => one.id === id);

    return voucher && !blockedBy(goods, vouchers, picked, voucher) ? pickVoucher(vouchers, picked, id, true) : picked;
}, []);

/** What the picks take off the goods: vouchers first, then as many points as still fit (`most`), used or not. */
export function savings(goods, { points, vouchers }, picked, usesPoints) {
    const fromVouchers = voucherDiscount(goods, chosen(vouchers, picked));
    const most = maxPoints(goods, points.balance, fromVouchers, points.rupiah);

    return { most, used: usesPoints ? most : 0, discount: fromVouchers + (usesPoints ? most * points.rupiah : 0) };
}

/** A proven number that is not the recipient's: the customer orders for someone else ("Kirim ke orang lain"). */
export const ordersForAnother = (proven, recipient) => numberKey(proven) !== numberKey(recipient);

/** The number for a field that already shows "+62" in front. */
export const withoutPrefix = (number) => phoneText(number).replace(/^\+62 /, '');

/** Everything typed in the form, for a page that is loaded again; `vouchers[]` becomes a list. */
export function draftOf(entries) {
    const draft = {};
    for (const [name, value] of entries) {
        if (['_token', 'checkout_quote', 'checkout_key'].includes(name) || typeof value !== 'string') continue;
        if (name.endsWith('[]')) (draft[name.slice(0, -2)] ??= []).push(value.slice(0, 500));
        else draft[name] = value.slice(0, 500);
    }

    return draft;
}
