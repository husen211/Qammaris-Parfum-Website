// PAPERBAG-01 (Owner 2026-12-24): the paperbag is free for a member whose tier has it. Once the phone number is complete
// the server answers with the benefit ("Benefit Gold") or none; it decides again when the order is made. This script only
// changes the price shown, and without an answer the usual price stays.
import { completePhone } from './checkout-shipping/logic.js';

const form = document.querySelector('[data-order-checkout]');
const summary = form?.querySelector('[data-paperbag-summary][data-benefit-url]');
if (summary) setup(form, summary);

function setup(form, summary) {
    const phone = form.querySelector('#customer_phone');
    const price = form.querySelector('[data-paperbag-price]');
    const label = form.querySelector('[data-paperbag-benefit]');
    const usualPrice = price.textContent;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    let asked = '';
    let run = 0;

    const show = (benefit) => {
        summary.dataset.benefit = benefit;
        price.textContent = benefit ? 'Gratis' : usualPrice;
        label.textContent = benefit;
        label.hidden = !benefit;
        // The page's own script works out the summary and the total again.
        form.dispatchEvent(new Event('paperbag-price'));
    };

    const ask = async () => {
        const typed = completePhone(phone.value);
        if (typed === asked) return;
        asked = typed;
        const current = ++run;
        if (summary.dataset.benefit) show('');
        if (!typed) return;
        try {
            const response = await fetch(summary.dataset.benefitUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ phone: typed }),
            });
            if (!response.ok) throw new Error(`paperbag ${response.status}`);
            const { benefit } = await response.json();
            if (current === run && benefit) show(benefit);
        } catch {
            // No answer: the same number may be asked again.
            if (current === run) asked = '';
        }
    };

    phone.addEventListener('change', ask);
    // A number that is already there: after a refused submit, or put back by the browser.
    window.addEventListener('pageshow', ask);
    ask();
}
