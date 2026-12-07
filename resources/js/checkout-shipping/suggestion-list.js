// ORD-30: the list under a search field (ARIA combobox + listbox). Rows are options (bold main text, secondary line);
// a message row is plain text. Arrow keys move the highlight, Enter picks it, Escape closes the list. Rows are picked
// with pointerdown prevented, so the field keeps its focus (and the phone keyboard) until a row is chosen.
// Owner 2026-12-07 (live bug on phones): the list no longer closes when the field loses focus. Closing the phone
// keyboard, or a tap that blurs the field before its click arrives, used to hide the list first, so the tap landed on
// the map under it and no place was picked. It now closes on a pick, Escape, or a press outside `area` (the search
// box), and then calls `onDismiss` (the caller ends its Places session).
export function suggestionList({ input, list, idPrefix, area = null, onDismiss = () => {} }) {
    let rows = [];
    let active = -1;
    const inside = (target) => list.contains(target) || input.contains(target) || Boolean(area?.contains(target));
    document.addEventListener('pointerdown', (event) => {
        if (list.hidden || inside(event.target)) return;
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
        onDismiss();
    }, true);
    const options = () => [...list.querySelectorAll('[role="option"]')];
    const highlight = (index) => {
        active = index;
        options().forEach((option, position) => option.setAttribute('aria-selected', String(position === index)));
        const option = options()[index];
        if (option) {
            input.setAttribute('aria-activedescendant', option.id);
            option.scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    };
    const open = (on) => {
        list.hidden = !on;
        input.setAttribute('aria-expanded', String(on));
        if (!on) highlight(-1);
    };
    const option = (row, index) => {
        const item = document.createElement('li');
        item.id = `${idPrefix}-${index}`;
        item.setAttribute('role', 'option');
        item.setAttribute('aria-selected', 'false');
        item.className = 'flex min-h-12 cursor-pointer items-center gap-3 border-b border-gray-100 px-3 py-2 text-left [touch-action:manipulation] last:border-b-0 aria-selected:bg-[#FAF8F3] active:bg-[#FAF8F3]';
        if (row.icon) item.append(row.icon.cloneNode(true));
        const text = document.createElement('span');
        text.className = 'min-w-0 flex-1';
        text.append(Object.assign(document.createElement('span'), { className: 'block text-sm font-semibold leading-5 text-brand-black', textContent: row.main }));
        if (row.secondary) text.append(Object.assign(document.createElement('span'), { className: 'block text-xs leading-5 text-gray-600', textContent: row.secondary }));
        item.append(text);
        item.addEventListener('pointerdown', (event) => event.preventDefault());
        item.addEventListener('click', () => row.pick());

        return item;
    };
    const message = (text) => {
        const item = document.createElement('li');
        item.setAttribute('role', 'presentation');
        item.className = 'px-3 py-3 text-sm leading-5 text-gray-600';
        item.textContent = text;

        return item;
    };

    return {
        /** `items`: [{ main, secondary?, icon?, pick() }]; `note`: a message row after them (loading, no results, error). */
        show: (items, note = '') => {
            rows = items;
            list.replaceChildren(...items.map(option), ...(note ? [message(note)] : []));
            open(items.length > 0 || Boolean(note));
            highlight(-1);
        },
        close: () => open(false),
        isOpen: () => !list.hidden,
        /** Handles the field's keys; true when the key was used (the caller then prevents its default). */
        key: (event) => {
            if (list.hidden) return false;
            const count = options().length;
            if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && count) {
                highlight(event.key === 'ArrowDown' ? (active + 1) % count : (active <= 0 ? count - 1 : active - 1));

                return true;
            }
            if (event.key === 'Enter' && active >= 0 && rows[active]) {
                rows[active].pick();

                return true;
            }
            if (event.key === 'Escape') {
                open(false);

                return true;
            }

            return false;
        },
    };
}
