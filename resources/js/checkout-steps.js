// ORD-32 (Owner 2026-12-07): the checkout in two steps on one page, 1 Pengiriman and 2 Pembayaran. Step 1 only
// checks and moves on (nothing is sent); the order is made when "Bayar" is pressed on step 2 with a way to pay.
// The page's own submit handler decides which step it is and announces "checkout-step-next" or "payment-missing".
import { recap } from './checkout-steps/logic.js';

const form = document.querySelector('[data-order-checkout][data-checkout-step]');
if (form) {
    const panels = { 1: form.querySelector('[data-step-panel="1"]'), 2: form.querySelector('[data-step-panel="2"]') };
    const marks = document.querySelectorAll('[data-step-mark]');
    const error = form.querySelector('[data-payment-error]');
    const hint = form.querySelector('[data-next-hint]');
    const value = (selector) => form.querySelector(selector)?.value ?? '';

    const fillRecap = () => {
        const choice = form.querySelector('[data-shipping-choice]:checked:not(:disabled)');
        const lines = recap({
            name: value('#customer_name'), phone: value('#customer_phone'), address: value('#customer_address'),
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
    // Browser Back from step 2 returns to step 1 (and Forward to step 2 again).
    window.addEventListener('popstate', (event) => show(event.state?.checkoutStep === 2 ? 2 : 1));

    // A refused "Bayar" (only the way to pay was wrong) reopens on step 2; Back still leads to step 1.
    if (form.dataset.checkoutStep === '2') {
        history.replaceState({ checkoutStep: 1 }, '');
        history.pushState({ checkoutStep: 2 }, '');
        show(2, { focus: false });
    } else {
        history.replaceState({ checkoutStep: 1 }, '');
    }
}
