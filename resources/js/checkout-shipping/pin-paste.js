// Card #209 (Owner 2026-12-06): the pin map's field takes a pasted Google Maps link, Sharelok or coordinates instead
// of searching places; the map jumps to the point so it is seen before "Pakai titik ini". Shared by the checkout,
// the order link and the admin forms.
import { pinPaste } from './logic.js';

/** `moveTo(point)` moves the dialog's map. Returns { clear } for when the dialog opens again. */
export function pasteField(dialog, config, moveTo) {
    const input = dialog.querySelector('[data-pin-paste-input]');
    const token = () => document.querySelector('meta[name="csrf-token"]')?.content ?? document.querySelector('input[name="_token"]')?.value ?? '';
    // A Sharelok short link carries no coordinates: the server opens it on Google's own hosts and answers the point.
    const readLink = async (text, signal) => {
        const response = await fetch(config.pinReadUrl, {
            method: 'POST', signal, credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token() },
            body: JSON.stringify({ text }),
        });
        if (!response.ok) throw new Error('read');
        const answer = await response.json();

        return answer.readable ? answer.point : null;
    };
    const paste = pinPaste({ input, status: dialog.querySelector('[data-pin-paste-status]') }, config, { moveTo, readLink });
    // A paste (or Enter) is a finished answer: the keyboard gets out of the map's way. Typing is left alone.
    const handle = async (now) => {
        if (await paste.handle({ now }) && now) input.blur();
    };
    input.addEventListener('input', (event) => handle(['insertFromPaste', 'insertFromDrop'].includes(event.inputType)));
    // Enter never sends the surrounding form; it reads what is in the field at once.
    input.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        handle(true);
    });

    return paste;
}
