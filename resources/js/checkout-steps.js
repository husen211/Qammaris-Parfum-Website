// ORD-32 (Owner 2026-12-07): the checkout in two steps on one page, 1 Pengiriman and 2 Pembayaran. Step 1 only
// checks and moves on (nothing is sent); the order is made when "Bayar" is pressed on step 2 with a way to pay.
// The page's own submit handler decides which step it is and announces "checkout-step-next" or "payment-missing".
// It does so only once this module has marked the form ready (data-steps-ready): without it the form posts as it is
// and the server answers (a missing way to pay reopens on step 2).
import { recap, STEP_SETTLE_MS, stepForHistory } from './checkout-steps/logic.js';

const form = document.querySelector('[data-order-checkout][data-checkout-step]');
if (form) {
    const panels = { 1: form.querySelector('[data-step-panel="1"]'), 2: form.querySelector('[data-step-panel="2"]') };
    const marks = document.querySelectorAll('[data-step-mark]');
    const error = form.querySelector('[data-payment-error]');
    const hint = form.querySelector('[data-next-hint]');
    const value = (selector) => form.querySelector(selector)?.value ?? '';
    let changedAt = 0;
    let reporting = false;

    const fillRecap = () => {
        const choice = form.querySelector('[data-shipping-choice]:checked:not(:disabled)');
        const lines = recap({
            name: value('#customer_name'), phone: value('#customer_phone'), address: value('#customer_address'),
            buyer: form.querySelector('[data-other-buyer]')?.checked ? value('#buyer_phone') : '',
            area: value('[data-area-label]'), kind: choice?.dataset.kind ?? '',
            courier: choice?.closest('[data-option]')?.querySelector('[data-option-label]')?.textContent ?? '',
            charged: choice?.dataset.charged ? Number(choice.dataset.charged) : null,
        });
        for (const [key, text] of Object.entries(lines)) {
            const row = form.querySelector(`[data-recap="${key}"]`);
            if (!row) continue;
            row.textContent = text ?? '';
            row.closest('[data-recap-row]').hidden = !text;
        }
    };

    const show = (step, { focus = true } = {}) => {
        changedAt = performance.now();
        form.dataset.checkoutStep = String(step);
        panels[1].hidden = step !== 1;
        panels[2].hidden = step !== 2;
        marks.forEach((mark) => {
            const current = mark.dataset.stepMark === String(step);
            mark.dataset.active = String(current);
            if (current) mark.setAttribute('aria-current', 'step');
            else mark.removeAttribute('aria-current');
        });
        if (hint) hint.hidden = step !== 1;
        if (step === 2) fillRecap();
        // The page's script sets the button's words for the step ("Pilih pembayaran", "Bayar").
        form.dispatchEvent(new CustomEvent('checkout-step'));
        if (!focus) return;
        // Back to the top of the steps, with "1 Pengiriman · 2 Pembayaran" in view.
        const top = document.querySelector('[data-step-indicator]') ?? form;
        window.scrollTo({ top: Math.max(0, top.getBoundingClientRect().top + window.scrollY - 16), behavior: 'instant' });
        // Focus follows the step for keyboard and screen reader users (step 1 starts at its first heading).
        const heading = panels[step].querySelector('[data-step-heading]') ?? panels[step].querySelector('h2, h3');
        if (heading && !heading.hasAttribute('tabindex')) heading.setAttribute('tabindex', '-1');
        heading?.focus({ preventScroll: true });
    };

    // ORD-32 review: anything wrong on step 1 opens step 1 first; whoever found it then focuses its field. The step
    // 2 history entry becomes step 1, so Forward never skips the check.
    const toStepOne = () => {
        if (form.dataset.checkoutStep !== '2') return;
        history.replaceState({ checkoutStep: 1 }, '');
        show(1, { focus: false });
    };
    // Step 1 is complete: its fields are valid, and neither the page (a courier) nor the shipping script (the pin)
    // objects. Read only: no browser bubble, nothing focused.
    const stepOneReady = () => [...panels[1].querySelectorAll('input, select, textarea')].every((field) => !field.willValidate || field.validity.valid)
        && form.dispatchEvent(new CustomEvent('checkout-step-check', { cancelable: true }));

    form.addEventListener('checkout-step-back', toStepOne);
    // A required step 1 field fails the browser's own check while step 2 is shown: the browser cannot point at a
    // hidden field, so step 1 opens and the check runs again there.
    form.addEventListener('invalid', (event) => {
        if (form.dataset.checkoutStep !== '2' || !panels[1].contains(event.target)) return;
        toStepOne();
        if (reporting) return;
        reporting = true;
        requestAnimationFrame(() => {
            reporting = false;
            form.reportValidity();
        });
    }, true);
    // What step 2 says can change while it is open: a proven number becomes the buyer, a courier is priced again.
    ['change', 'shipping-options'].forEach((name) => form.addEventListener(name, () => { if (form.dataset.checkoutStep === '2') fillRecap(); }));
    // A double tap on "Pilih pembayaran" must not also press "Bayar" (it appears under the same finger), and a tap just
    // after the total or the button's words changed was meant for what stood there.
    form.addEventListener('checkout-total', () => { if (form.dataset.checkoutStep === '2') changedAt = performance.now(); });
    form.addEventListener('submit', (event) => {
        if (performance.now() - changedAt >= STEP_SETTLE_MS) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);
    form.addEventListener('checkout-step-next', () => {
        history.pushState({ checkoutStep: 2 }, '');
        show(2);
    });
    form.addEventListener('payment-missing', () => {
        error.textContent = 'Pilih metode pembayaran.';
        error.hidden = false;
        const first = form.querySelector('[data-payment-choice]');
        first?.closest('fieldset')?.scrollIntoView({ block: 'center', behavior: 'instant' });
        first?.focus({ preventScroll: true });
    });
    form.querySelectorAll('[data-payment-choice]').forEach((input) => input.addEventListener('change', () => { error.hidden = true; }));
    form.querySelector('[data-step-back]')?.addEventListener('click', () => {
        if (history.state?.checkoutStep === 2) history.back();
        else show(1);
    });
    // Browser Back from step 2 returns to step 1; Forward reaches step 2 only when step 1 is still complete. Entries
    // that are not the steps' own (the skip link's #main-content, for one) are left alone.
    window.addEventListener('popstate', (event) => {
        const step = stepForHistory(event.state, stepOneReady);
        if (step === null) return;
        if (step !== event.state.checkoutStep) history.replaceState({ checkoutStep: step }, '');
        show(step);
    });

    // A refused "Bayar", or a page the phone dropped while WhatsApp was open, opens on step 2 again when step 1 is still
    // complete. Back leads to step 1; an entry that already is step 2 has it behind it.
    const again = form.dataset.checkoutStep === '2';
    const step = again && stepOneReady() ? 2 : 1;
    if (step === 1 || history.state?.checkoutStep !== 2) history.replaceState({ checkoutStep: 1 }, '');
    if (step !== history.state.checkoutStep) history.pushState({ checkoutStep: step }, '');
    if (again) show(step, { focus: false });
    changedAt = 0;
    form.dataset.stepsReady = 'true';
}
