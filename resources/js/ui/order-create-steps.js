// Card #211 (Owner 2026-12-06): "Buat pesanan" in two steps: product and customer, then recipient data. It stays one
// form and one POST; this only decides which half is on screen. The server marks the step that holds the first error
// (data-step-initial). Without this module no step is hidden and the form works as one page.

export const NO_PRODUCT = 'Pilih minimal satu produk dulu, baru lanjut ke data penerima.';

/** What step 1 holds, as one line at the top of step 2. */
export function stepSummary({ lines, quantity, customer = '' }) {
    const products = `${lines} produk${quantity > lines ? ` (${quantity} barang)` : ''}`;
    const who = customer.trim();
    const chosen = /^pelanggan/i.test(who) ? who : `Pelanggan: ${who}`;

    return `${products} · ${who === '' ? 'Pelanggan: belum dipilih' : chosen}`;
}

/** The moves between the two steps. `view` is the page: what is chosen, and how it shows, focuses and tells. */
export function stepFlow(view) {
    return {
        next() {
            if (view.busy()) return false;
            if (view.lines() === 0) {
                view.tell(NO_PRODUCT);
                view.focusSearch();

                return false;
            }
            // A quantity the browser would refuse at the end is fixed here, while its field is still on screen.
            const invalid = view.invalidIn(1);
            if (invalid) {
                invalid.reportValidity();

                return false;
            }
            view.tell('');
            view.show(2);

            return true;
        },
        back() {
            if (view.busy()) return false;
            view.show(1);

            return true;
        },
        // The only submit button is on step 2, so Enter in a step-1 field would send the whole form unseen.
        keydown(event) {
            if (event.key === 'Enter' && !event.isComposing && event.target?.tagName === 'INPUT') event.preventDefault();
        },
        submit(event) {
            if (view.step() === 1) {
                event.preventDefault();

                return;
            }
            if (view.lines() === 0) {
                event.preventDefault();
                view.show(1, { quiet: true });
                view.tell(NO_PRODUCT);
                view.focusSearch();
            }
        },
        // The browser's own check stopped at a field of the step that is off screen: open it so the message can show.
        invalid(control) {
            const step = view.stepOf(control);
            if (step !== null && step !== view.step()) view.show(step, { quiet: true });
        },
    };
}

export function bindOrderSteps(form, win = window) {
    const panels = new Map([1, 2].map((step) => [step, form.querySelector(`[data-step-panel="${step}"]`)]));
    const selected = form.querySelector('[data-selected]');
    const search = form.querySelector('#product-search');
    const searchStatus = form.querySelector('#product-search-status');
    const nextStatus = form.querySelector('[data-step-next-status]');
    const summary = form.querySelector('[data-step-summary]');
    const next = form.querySelector('[data-step-next]');
    const back = form.querySelector('[data-step-back]');
    if (![...panels.values(), selected, search, nextStatus, summary, next, back].every(Boolean)) return null;

    const lines = () => selected.children.length;
    const view = {
        step: () => Number(form.dataset.step),
        busy: () => form.dataset.submitting === 'true',
        lines,
        stepOf: (control) => [...panels].find(([, panel]) => panel.contains(control))?.[0] ?? null,
        invalidIn: (step) => [...panels.get(step).querySelectorAll('input, select, textarea')].find((control) => control.willValidate && !control.validity.valid) ?? null,
        tell: (text) => {
            nextStatus.textContent = text;
        },
        focusSearch: () => {
            // Where the cursor lands says it too: on a phone the keyboard can cover the line next to the button.
            if (searchStatus) searchStatus.textContent = 'Pilih minimal satu produk.';
            search.focus();
        },
        show(step, { quiet = false } = {}) {
            form.dataset.step = String(step);
            if (step === 2) {
                const quantity = [...selected.querySelectorAll('input[type="number"]')].reduce((sum, input) => sum + (Number(input.value) || 0), 0);
                const customer = form.querySelector('[data-customer-id]')?.value ? form.querySelector('[data-customer-label]')?.textContent ?? '' : '';
                summary.textContent = stepSummary({ lines: lines(), quantity, customer });
                summary.hidden = false;
            }
            if (quiet) return;
            // No slide: the other half simply takes its place, and the step heading takes focus so it is read out.
            const heading = panels.get(step).querySelector('[data-step-heading]');
            heading?.scrollIntoView({ block: 'start' });
            heading?.focus({ preventScroll: true });
        },
    };
    const flow = stepFlow(view);
    next.addEventListener('click', flow.next);
    back.addEventListener('click', flow.back);
    panels.get(1).addEventListener('keydown', flow.keydown);
    form.addEventListener('submit', flow.submit);
    // "invalid" does not bubble.
    form.addEventListener('invalid', (event) => flow.invalid(event.target), true);
    if (win.MutationObserver) {
        new win.MutationObserver(() => {
            if (lines() > 0) view.tell('');
        }).observe(selected, { childList: true });
    }
    view.show(form.dataset.stepInitial === '2' ? 2 : 1, { quiet: true });

    return flow;
}

if (typeof document !== 'undefined') {
    const form = document.querySelector('[data-order-create]');
    if (form) bindOrderSteps(form);
}
