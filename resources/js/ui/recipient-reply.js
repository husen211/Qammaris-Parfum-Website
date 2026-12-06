/*
 * Card #211 (Owner 2026-12-06): reads a customer's WhatsApp reply to "Minta data ke customer" back into the form.
 * Nothing here touches the page or the network: `readReply` turns pasted text into values, `planFill` decides what
 * may be filled without asking, `replySummary` says what happened. The labels come from the server with the message
 * (`App\Support\RecipientRequest::reader()`), so the message and its reader cannot drift apart.
 *
 * It reads labelled lines only ("Nama penerima: …", "No HP : …", a label with its answer on the next line), any
 * Google Maps link or coordinate pair anywhere, and one lone phone number. It never infers an address or a name from
 * free prose. The pasted text is untrusted: control characters are dropped and only the first `limit` characters read.
 */
import { isShortMapsLink, pointFromText } from '../checkout-shipping/logic.js';

export const REPLY_TEXTS = {
    unread: 'Balasan belum terbaca. Isi manual, atau minta customer mengisi format pesan.',
    manyPhones: 'Ada lebih dari satu nomor di balasan, jadi Nomor HP tidak diisi otomatis.',
    manyLocations: 'Ada lebih dari satu link lokasi di balasan, jadi Titik antar tidak diisi otomatis.',
    localOnly: 'Titik antar diisi, tetapi hanya dipakai untuk Pengiriman Dalam Kota.',
    truncated: 'Balasan terlalu panjang; hanya bagian awalnya yang dibaca.',
    conflict: 'Sudah ada isi yang berbeda. Pilih ganti atau biarkan.',
};

const LIMITS = { customer_name: 100, customer_phone: 25, address: 500, postcode: 5, location_url: 500 };

/** Control and invisible direction characters out, line ends alike, and no more than `limit` characters. */
export function cleanReply(text, limit = 2000) {
    const clean = String(text ?? '').replace(/\r\n?/g, '\n').replace(/[\u0000-\u0008\u000B-\u001F\u007F-\u009F​-‏‪-‮⁠-⁩﻿]/g, '').replace(/\t/g, ' ');

    return { text: clean.slice(0, limit), truncated: clean.length > limit };
}

/** "No. HP/WA", "*Nomor HP / WA*" and "no hp wa" are one label. */
export function labelKey(text) {
    return String(text ?? '').toLowerCase().replace(/[*_~`"']/g, '').replace(/[./\\()-]/g, ' ').replace(/\s+/g, ' ').trim();
}

function labelMap(fields) {
    const map = new Map();
    Object.entries(fields ?? {}).forEach(([field, { label, short, aliases = [] }]) => {
        [label, short, ...aliases].forEach((name) => map.set(labelKey(name), field));
    });

    return map;
}

/** A leading WhatsApp stamp ("[10.15, 6/12/2026] Siti: "), quote mark, bullet or number is not part of the line. */
function bare(line) {
    return line.replace(/^\s*\[[^\]\n]{4,40}\]\s*[^:\n]{1,40}:\s*/, '').replace(/^\s*(?:>\s*)+/, '').replace(/^\s*(?:[-*•·–—]\s+|\d{1,2}[.)]\s+)/, '').trim();
}

const unwrap = (value) => String(value ?? '').replace(/^[\s*_~`]+|[\s*_~`]+$/g, '').replace(/\s+/g, ' ');
const meaningful = (value) => value !== '' && !/^[-–—_.]+$/.test(value);

const PHONE = /(^|[^\d.,+])((?:\+?62|0)[\s.-]?8(?:[\s.-]?\d){7,11})(?!\d)/g;

/** Indonesian mobile numbers as they are written: 0812…, 62812…, +62 812-…; spaces, dots and dashes allowed. */
export function phonesIn(text) {
    return [...String(text ?? '').matchAll(PHONE)].map((match) => match[2].trim());
}

/** Google Maps links (full or Sharelok) and coordinate pairs, in the order they appear, each once. */
export function locationsIn(text) {
    const found = [];
    const add = (value, index) => {
        if (!found.some((entry) => entry.value === value)) found.push({ value, index });
    };
    const value = String(text ?? '');
    for (const match of value.matchAll(/https:\/\/[^\s<>"']+/g)) {
        const link = match[0].replace(/[),.;!?*_]+$/, '');
        if (isShortMapsLink(link) || pointFromText(link)) add(link, match.index);
    }
    // Coordinates inside a link belong to that link, so links are blanked out before pairs are looked for.
    const plain = value.replace(/https?:\/\/[^\s<>"']+/g, (link) => ' '.repeat(link.length));
    for (const match of plain.matchAll(/(^|[^\d.,-])(-?\d{1,2}\.\d{3,10})\s*,\s*(-?\d{1,3}\.\d{3,10})(?![\d.])/g)) {
        const pair = `${match[2]}, ${match[3]}`;
        if (pointFromText(pair)) add(pair, match.index + match[1].length);
    }

    return found.sort((a, b) => a.index - b.index).map((entry) => entry.value);
}

/**
 * What a pasted reply says. `values` holds what was read per form field (location_url included), `notes` the keys of
 * REPLY_TEXTS worth telling staff, `truncated` whether the text was cut at `limit`.
 */
export function readReply(text, reader = {}) {
    const { text: clean, truncated } = cleanReply(text, reader.limit ?? 2000);
    const labels = labelMap(reader.fields);
    const ignored = new Set((reader.ignore ?? []).map(labelKey));
    const values = {};
    const notes = [];

    // Locations first, wherever they stand; what is left is read line by line.
    const locations = locationsIn(clean);
    let rest = clean;
    locations.forEach((value) => {
        const [first, second] = value.split(', ');
        rest = second === undefined ? rest.split(value).join(' ') : rest.replace(new RegExp(first.replace(/[.-]/g, '\\$&') + '\\s*,\\s*' + second.replace(/[.-]/g, '\\$&'), 'g'), ' ');
    });

    const lines = rest.split('\n').map(bare);
    const labelled = lines.map((line) => {
        const match = line.match(/^([^:=]{1,40}?)\s*[:=]\s*(.*)$/);
        const field = match ? labels.get(labelKey(match[1])) : undefined;

        return field ? { field, value: unwrap(match[2]) } : null;
    });
    const free = (index) => index < lines.length && lines[index] !== '' && !labelled[index] && !ignored.has(labelKey(lines[index]));
    const used = new Set();
    const put = (field, value) => {
        const cut = value.slice(0, LIMITS[field] ?? 500).trim();
        if (meaningful(cut) && values[field] === undefined) values[field] = cut;
    };

    labelled.forEach((entry, index) => {
        if (!entry) return;
        used.add(index);
        let { value } = entry;
        let next = index + 1;
        // The answer on the line below its label.
        if (!meaningful(value) && entry.field !== 'location_url' && free(next) && !(entry.field !== 'customer_phone' && /^[\d\s+().-]+$/.test(lines[next]))) {
            value = unwrap(lines[next]);
            used.add(next);
            next++;
        }
        if (!meaningful(value)) return;
        if (entry.field === 'address') {
            // An address often runs over two or three lines; it ends at an empty line, the next label or a lone number.
            for (let extra = 0; extra < 3 && free(next) && !/^[\d\s+().-]+$/.test(lines[next]); extra++, next++) {
                value += (/[,;]$/.test(value) ? ' ' : ', ') + unwrap(lines[next]);
                used.add(next);
            }
            put('address', value);
        } else if (entry.field === 'customer_phone') {
            put('customer_phone', phonesIn(value)[0] ?? value);
        } else if (entry.field === 'postcode') {
            put('postcode', value.match(/(?:^|\D)(\d{5})(?!\d)/)?.[1] ?? '');
        } else if (entry.field !== 'location_url') {
            put(entry.field, value);
        }
    });

    // One lone number on a line of its own may be the phone number; two could be anyone's.
    if (values.customer_phone === undefined) {
        const all = phonesIn(rest);
        const loose = lines.flatMap((line, index) => (used.has(index) ? [] : phonesIn(line)));
        if (all.length === 1 && loose.length === 1) put('customer_phone', loose[0]);
        else if (all.length > 1) notes.push('manyPhones');
    }

    if (locations.length === 1) values.location_url = locations[0];
    else if (locations.length > 1) {
        // Several links: only the one written on the "Sharelok:" line is taken.
        const marked = clean.split('\n').map(bare).flatMap((line) => {
            const match = line.match(/^([^:=]{1,40}?)\s*[:=]\s*(.*)$/);

            return match && labels.get(labelKey(match[1])) === 'location_url' ? locationsIn(match[2]) : [];
        });
        if (marked.length === 1) values.location_url = marked[0];
        else notes.push('manyLocations');
    }
    if (truncated) notes.push('truncated');

    return { values, notes, truncated };
}

/** The same point or the same text is not a difference worth asking about. */
function sameValue(field, current, next) {
    const a = String(current ?? '').trim();
    const b = String(next ?? '').trim();
    if (a === b) return true;
    if (field === 'location_url') {
        const [p, q] = [pointFromText(a), pointFromText(b)];

        return Boolean(p && q && Math.abs(p[0] - q[0]) < 1e-6 && Math.abs(p[1] - q[1]) < 1e-6);
    }
    if (field === 'customer_phone') {
        const digits = (value) => value.replace(/\D+/g, '').replace(/^0/, '62');

        return digits(a) !== '' && digits(a) === digits(b);
    }

    return a.toLowerCase().replace(/\s+/g, ' ') === b.toLowerCase().replace(/\s+/g, ' ');
}

/**
 * What to do with the values read: `fill` goes into empty fields at once, `conflicts` are fields that already hold
 * something else (replaced only after staff say so), `same` already hold that value. `current` is the form's values;
 * a field the form does not have (current[field] === undefined) is left out.
 */
export function planFill(values, current) {
    const plan = { fill: [], conflicts: [], same: [] };
    Object.entries(values ?? {}).forEach(([field, value]) => {
        if (current[field] === undefined) return;
        const now = String(current[field] ?? '').trim();
        if (now === '') plan.fill.push({ field, value });
        else if (sameValue(field, now, value)) plan.same.push({ field, value });
        else plan.conflicts.push({ field, value, old: now });
    });

    return plan;
}

const names = (fields, reader) => fields.map((field) => reader.fields?.[field]?.short ?? field).join(', ');

/**
 * "Terisi: nama, nomor HP, alamat. Belum ada: Sharelok." `filled` and `kept` are field names, `missing` the asked
 * fields still empty in the form, `notes` keys of REPLY_TEXTS.
 */
export function replySummary({ filled = [], kept = [], missing = [], notes = [] }, reader = {}) {
    const parts = [];
    if (filled.length === 0 && kept.length === 0) parts.push(REPLY_TEXTS.unread);
    if (filled.length) parts.push(`Terisi: ${names(filled, reader)}.`);
    if (kept.length) parts.push(`Tidak diganti: ${names(kept, reader)}.`);
    if (missing.length && (filled.length || kept.length)) parts.push(`Belum ada: ${names(missing, reader)}.`);
    notes.forEach((note) => parts.push(REPLY_TEXTS[note] ?? ''));

    return parts.filter(Boolean).join(' ');
}

/** The asked fields (for the chosen "cara menerima") that are still empty, in the form's order. */
export function missingFields(current, reader, fulfillment) {
    const asks = reader.asks?.[fulfillment ?? ''] ?? reader.asks?.[''] ?? [];

    return asks.filter((field) => current[field] !== undefined && String(current[field] ?? '').trim() === '');
}
