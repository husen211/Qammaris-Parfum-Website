/*
 * Qammaris Admin PWA page module (ORD-02b). Loaded only by admin pages and the admin login page.
 * Never use Clear-Site-Data here: it is origin-wide and would wipe the public site's cart session
 * and catalog state. Logout removes only caches named qammaris-admin-*.
 */
import { initAdminPush } from './admin-push.js';
import './ui/product-photo-paste.js';
import './ui/product-publish-check.js';
import './ui/product-text-paste.js';
import './ui/compare-price-options.js';
import './ui/product-size-options.js';
import './ui/order-create-steps.js';
import './ui/order-recipient-request.js';
import './ui/order-fulfillment-choice.js';
import './ui/order-area-field.js';
import './ui/order-change-quote.js';
import './ui/order-stock-note.js';

export const ADMIN_CACHE_PREFIX = 'qammaris-admin-';

export async function clearAdminCaches(cacheStorage = globalThis.caches) {
    if (!cacheStorage) {
        return [];
    }
    const ours = (await cacheStorage.keys()).filter((key) => key.startsWith(ADMIN_CACHE_PREFIX));
    await Promise.all(ours.map((key) => cacheStorage.delete(key)));

    return ours;
}

/** Registers the admin worker, or removes it when the kill switch is off. Other scopes are never touched. */
export async function syncServiceWorker({ enabled, url, scope }, container = globalThis.navigator?.serviceWorker, cacheStorage = globalThis.caches) {
    if (!container) {
        return 'unsupported';
    }
    if (enabled) {
        await container.register(url, { scope });

        return 'registered';
    }
    const registrations = await container.getRegistrations();
    await Promise.all(registrations
        .filter((registration) => new URL(registration.scope).pathname.startsWith(scope))
        .map((registration) => registration.unregister()));
    await clearAdminCaches(cacheStorage);

    return 'unregistered';
}

// What a busy label replaced, per button: its own child nodes (markup included), so Kembali can put them back.
const replacedLabels = new WeakMap();
// The button that shows the busy label, per form; it can sit outside the form (form="…").
const busyButtons = new WeakMap();

/**
 * Mutations need the network. Offline submits are stopped before anything is sent, and a second
 * submit while the first is pending is ignored. Returns why a submit was blocked, or null.
 */
export function guardSubmit(form, { online, defaultPrevented, submitter = null, schedule = (fn) => setTimeout(fn, 0) }) {
    // getAttribute: a field named "method" would shadow form.method.
    const method = (form.getAttribute?.('method') ?? form.method ?? 'get').toString().toLowerCase();
    if (defaultPrevented || method !== 'post' || form.dataset.submitGuard === 'off') {
        return null;
    }
    if (!online) {
        return 'offline';
    }
    if (form.dataset.submitting === 'true') {
        return 'pending';
    }
    form.dataset.submitting = 'true';
    form.setAttribute('aria-busy', 'true');
    // Disable after the browser has built the form data, so the clicked button's value is still sent.
    schedule(() => {
        if (form.dataset.submitting !== 'true') {
            return;
        }
        const buttons = [...form.querySelectorAll('button[type="submit"], button:not([type])')];
        buttons.forEach((button) => {
            if (!button.disabled) {
                button.disabled = true;
                button.dataset.submitGuardDisabled = 'true';
            }
        });
        // Loading state: the pressed button (or the only one) says what is happening.
        const busy = submitter ?? (buttons.length === 1 ? buttons[0] : null);
        if (busy?.dataset?.busyLabel) {
            if (!replacedLabels.has(busy)) {
                replacedLabels.set(busy, busy.childNodes ? [...busy.childNodes] : busy.textContent);
            }
            busyButtons.set(form, busy);
            busy.textContent = busy.dataset.busyLabel;
        }
    });

    return null;
}

/**
 * The page stayed after a submit (the loading screen's Kembali stopped it): undo exactly what guardSubmit changed,
 * so the same form can be sent again without reloading the page. Buttons disabled for other reasons stay disabled.
 */
export function releaseSubmit(form) {
    if (form.dataset.submitting !== 'true') {
        return false;
    }
    delete form.dataset.submitting;
    form.removeAttribute('aria-busy');
    const buttons = new Set(form.querySelectorAll('button[type="submit"], button:not([type])'));
    if (busyButtons.has(form)) {
        buttons.add(busyButtons.get(form));
        busyButtons.delete(form);
    }
    buttons.forEach((button) => {
        if (button.dataset.submitGuardDisabled === 'true') {
            button.disabled = false;
            delete button.dataset.submitGuardDisabled;
        }
        if (replacedLabels.has(button)) {
            const label = replacedLabels.get(button);
            if (Array.isArray(label)) {
                button.replaceChildren(...label);
            } else {
                button.textContent = label;
            }
            replacedLabels.delete(button);
        }
    });
    form.dispatchEvent?.(new CustomEvent('qammaris:submit-released'));

    return true;
}

function initConnectionNotice(doc, win) {
    const notice = doc.querySelector('[data-admin-offline]');
    if (!notice) {
        return () => {};
    }
    const update = () => {
        notice.hidden = win.navigator.onLine;
    };
    win.addEventListener('online', update);
    win.addEventListener('offline', update);
    update();

    return () => {
        notice.hidden = false;
        notice.focus?.();
    };
}

export function boot(doc = document, win = window) {
    const root = doc.documentElement;
    const showOffline = initConnectionNotice(doc, win);

    doc.addEventListener('submit', (event) => {
        const blocked = guardSubmit(event.target, { online: win.navigator.onLine, defaultPrevented: event.defaultPrevented, submitter: event.submitter ?? null });
        if (blocked) {
            event.preventDefault();
            if (blocked === 'offline') {
                showOffline();
            }
        }
    });

    // Kembali on the loading screen stops the submit; the product editor must work again without a page refresh.
    // Only forms that opt in: an order form (book a courier, record a refund) stays locked, since its stopped
    // send may already have reached the server.
    win.addEventListener('qammaris:navigation-cancel', () => {
        doc.querySelectorAll('form[data-submitting="true"][data-release-on-cancel]').forEach(releaseSubmit);
    });

    // Shared store phones: a page restored from the back/forward cache after logout must be re-checked by the server.
    win.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            win.location.reload();
        }
    });

    if (root.dataset.adminClearCaches === 'true') {
        clearAdminCaches().catch(() => {});
    }
    syncServiceWorker({
        enabled: root.dataset.adminPwa === 'on',
        url: root.dataset.adminSw,
        scope: root.dataset.adminScope,
    }).then((result) => {
        // ORD-09: the push switch needs the registered admin worker (also on a first visit).
        if (result === 'registered') {
            initAdminPush(doc, win);
        }
    }).catch(() => {});
}

if (typeof document !== 'undefined' && document.documentElement.dataset.adminPwa) {
    boot();
}
