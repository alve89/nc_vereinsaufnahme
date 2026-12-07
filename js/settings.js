/**
 * Group multi-select in the look of Nextcloud's NcSelect (chips, search,
 * drop-down), without external libraries: select2 is no longer part of the
 * Nextcloud core since version 33. The native <select> stays the source of
 * truth (hidden, still submitted and read by the other code); every change
 * is written to it and announced with a bubbling "change" event. Without
 * JavaScript the plain list stays usable.
 *
 * @param {HTMLSelectElement} select
 * @param {string} placeholder
 * @return {boolean} whether the combo box is used
 */
var vaComboCount = vaComboCount || 0;

function vaEnhanceGroupSelect(select, placeholder = 'Gruppen auswählen …') {
    if (!select || !select.multiple || select.dataset.vaCombo) {
        return false;
    }

    const id = 'va-combo-' + (++vaComboCount);
    select.dataset.vaCombo = id;

    const wrapper = document.createElement('div');
    wrapper.className = 'va-combo';

    const control = document.createElement('div');
    control.className = 'va-combo__control';

    const chips = document.createElement('ul');
    chips.className = 'va-combo__chips';

    const search = document.createElement('input');
    search.type = 'text';
    search.className = 'va-combo__search';
    search.autocomplete = 'off';
    search.setAttribute('role', 'combobox');
    search.setAttribute('aria-autocomplete', 'list');
    search.setAttribute('aria-expanded', 'false');
    search.setAttribute('aria-controls', id + '-list');
    search.setAttribute(
        'aria-label',
        select.getAttribute('aria-label')
            || document.querySelector('label[for="' + select.id + '"]')?.textContent.trim()
            || placeholder
    );

    const clear = document.createElement('button');
    clear.type = 'button';
    clear.className = 'va-combo__clear';
    clear.setAttribute('aria-label', 'Auswahl leeren');
    clear.textContent = '×';

    const indicator = document.createElement('span');
    indicator.className = 'va-combo__indicator';
    indicator.setAttribute('aria-hidden', 'true');

    const menu = document.createElement('ul');
    menu.className = 'va-combo__menu';
    menu.id = id + '-list';
    menu.setAttribute('role', 'listbox');
    menu.setAttribute('aria-multiselectable', 'true');
    menu.hidden = true;

    control.append(chips, search, clear, indicator);
    wrapper.append(control, menu);
    select.after(wrapper);
    select.classList.add('va-combo__native');
    select.setAttribute('aria-hidden', 'true');
    select.tabIndex = -1;

    let active = -1;

    // The label points at the hidden list; send it to the combo box.
    if (select.id) {
        document.querySelectorAll('label[for="' + select.id + '"]').forEach((item) => {
            item.addEventListener('click', (event) => {
                event.preventDefault();
                search.focus();
                open();
            });
        });
    }

    const options = () => Array.from(select.options).filter((o) => o.value !== '');
    const label = (option) => option.textContent.trim();

    function visible() {
        const term = search.value.trim().toLowerCase();
        return options().filter((o) => term === '' || label(o).toLowerCase().includes(term));
    }

    function setSelected(option, selected) {
        if (select.disabled || option.disabled || option.selected === selected) {
            return;
        }
        option.selected = selected;
        select.dispatchEvent(new Event('change', { bubbles: true }));
        render();
    }

    function renderChips() {
        chips.replaceChildren();

        options().filter((o) => o.selected).forEach((option) => {
            const chip = document.createElement('li');
            chip.className = 'va-combo__chip';

            const text = document.createElement('span');
            text.textContent = label(option);
            chip.append(text);

            if (!select.disabled) {
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'va-combo__chip-remove';
                remove.setAttribute('aria-label', label(option) + ' entfernen');
                remove.textContent = '×';
                remove.addEventListener('click', (event) => {
                    event.stopPropagation();
                    setSelected(option, false);
                    search.focus();
                });
                chip.append(remove);
            }

            chips.append(chip);
        });
    }

    function renderMenu() {
        menu.replaceChildren();
        const list = visible();

        if (active >= list.length) {
            active = list.length - 1;
        }

        list.forEach((option, index) => {
            const item = document.createElement('li');
            item.id = id + '-option-' + index;
            item.className = 'va-combo__option';
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', option.selected ? 'true' : 'false');
            item.textContent = label(option);

            if (option.disabled) {
                item.setAttribute('aria-disabled', 'true');
            }
            if (index === active) {
                item.classList.add('va-combo__option--active');
            }

            // mousedown keeps the focus in the search field.
            item.addEventListener('mousedown', (event) => {
                event.preventDefault();
                active = index;
                setSelected(option, !option.selected);
            });

            menu.append(item);
        });

        if (list.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'va-combo__empty';
            empty.textContent = 'Keine Gruppe gefunden';
            menu.append(empty);
        }

        if (active >= 0) {
            search.setAttribute('aria-activedescendant', id + '-option-' + active);
            menu.children[active]?.scrollIntoView({ block: 'nearest' });
        } else {
            search.removeAttribute('aria-activedescendant');
        }
    }

    function render() {
        const selected = options().filter((o) => o.selected);

        wrapper.classList.toggle('va-combo--disabled', select.disabled);
        search.disabled = select.disabled;
        search.placeholder = selected.length === 0 ? placeholder : '';
        clear.hidden = select.disabled || selected.length === 0;

        if (select.disabled) {
            close();
        }

        renderChips();
        if (!menu.hidden) {
            renderMenu();
        }
    }

    function open() {
        if (select.disabled || !menu.hidden) {
            return;
        }
        menu.hidden = false;
        wrapper.classList.add('va-combo--open');
        search.setAttribute('aria-expanded', 'true');
        renderMenu();
    }

    function close() {
        if (menu.hidden) {
            return;
        }
        menu.hidden = true;
        active = -1;
        search.value = '';
        wrapper.classList.remove('va-combo--open');
        search.setAttribute('aria-expanded', 'false');
        search.removeAttribute('aria-activedescendant');
    }

    control.addEventListener('mousedown', (event) => {
        if (select.disabled || event.target.closest('button')) {
            return;
        }
        event.preventDefault();
        search.focus();
        menu.hidden ? open() : close();
    });

    search.addEventListener('input', () => {
        active = 0;
        open();
        renderMenu();
    });

    search.addEventListener('keydown', (event) => {
        const list = visible();

        switch (event.key) {
            case 'ArrowDown':
                event.preventDefault();
                open();
                active = Math.min(active + 1, list.length - 1);
                renderMenu();
                break;
            case 'ArrowUp':
                event.preventDefault();
                open();
                active = Math.max(active - 1, 0);
                renderMenu();
                break;
            case 'Enter':
                if (!menu.hidden && list[active]) {
                    event.preventDefault();
                    setSelected(list[active], !list[active].selected);
                }
                break;
            case 'Escape':
                if (!menu.hidden) {
                    event.preventDefault();
                    close();
                }
                break;
            case 'Backspace':
                if (search.value === '') {
                    const last = options().filter((o) => o.selected).pop();
                    if (last) {
                        setSelected(last, false);
                    }
                }
                break;
        }
    });

    search.addEventListener('blur', close);

    clear.addEventListener('click', () => {
        let changed = false;
        options().forEach((option) => {
            if (option.selected && !option.disabled) {
                option.selected = false;
                changed = true;
            }
        });
        if (changed) {
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
        render();
        search.focus();
    });

    // Other code switches the list on and off (select.disabled).
    new MutationObserver(render).observe(select, {
        attributes: true,
        attributeFilter: ['disabled'],
        subtree: true,
    });

    render();
    return true;
}

document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('va-admin-settings');

    if (!root) return;

    const allowedSelect = root.querySelector('#va-allowed-groups');
    const defaultGroup = root.querySelector('#va-default-group');
    const saveButton = root.querySelector('#va-save-settings');
    const message = root.querySelector('#va-settings-message');
    const rows = root.querySelectorAll('.va-mapping');

    function allowedGroups() {
        return Array.from(allowedSelect.selectedOptions)
            .map(option => option.value);
    }

    // Only allowed groups can be chosen as target groups.
    function restrictTargets() {
        const allowed = allowedGroups();
        const selects = [
            defaultGroup,
            ...root.querySelectorAll('.va-group-select'),
        ];

        selects.forEach(select => {
            Array.from(select.options).forEach(option => {
                if (option.value !== '') {
                    option.disabled = !allowed.includes(option.value);
                }
            });
        });
    }

    function refresh() {
        restrictTargets();

        const defaultName =
            defaultGroup.selectedOptions[0]?.textContent.trim()
            || '';

        rows.forEach(row => {
            const checkbox = row.querySelector('.va-use-default');
            const select = row.querySelector('.va-group-select');

            row.querySelector('.va-default-name').textContent =
                defaultName;

            select.disabled = checkbox.checked;

            if (checkbox.checked) {
                select.value = defaultGroup.value;
            }
        });
    }

    defaultGroup.addEventListener('change', refresh);
    allowedSelect.addEventListener('change', refresh);

    vaEnhanceGroupSelect(allowedSelect);

    rows.forEach(row => {
        row.querySelector('.va-use-default')
            .addEventListener('change', refresh);
    });

    saveButton.addEventListener('click', async () => {
        const mappings = {};
        const allowed = allowedGroups();

        if (allowed.length === 0) {
            message.textContent =
                'Bitte mindestens eine erlaubte Gruppe auswählen.';
            message.dataset.state = 'error';
            return;
        }

        if (!allowed.includes(defaultGroup.value)) {
            message.textContent =
                'Die Standardgruppe muss eine erlaubte Gruppe sein.';
            message.dataset.state = 'error';
            return;
        }

        for (const row of rows) {
            const checkbox = row.querySelector('.va-use-default');
            const select = row.querySelector('.va-group-select');

            if (!checkbox.checked) {
                if (!select.value || !allowed.includes(select.value)) {
                    message.textContent =
                        'Bitte für alle Beitragsgruppen eine erlaubte Gruppe auswählen.';
                    message.dataset.state = 'error';
                    return;
                }

                mappings[row.dataset.contributionId] =
                    select.value;
            }
        }

        saveButton.disabled = true;
        message.textContent = 'Wird gespeichert ...';
        message.dataset.state = '';

        try {
            const response = await fetch(root.dataset.saveUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'requesttoken': OC.requestToken
                },
                body: JSON.stringify({
                    allowedGroups: allowed,
                    defaultGroup: defaultGroup.value,
                    mappings
                })
            });

            const data = await response.json();

            if (!response.ok) {
                throw new Error(
                    data.message || 'Speichern fehlgeschlagen.'
                );
            }

            message.textContent = data.message;
            message.dataset.state = 'success';

        } catch (error) {
            message.textContent = error.message;
            message.dataset.state = 'error';
        } finally {
            saveButton.disabled = false;
        }
    });

    refresh();
});

// Saves a JSON body and shows the result next to the button.
async function vaPostSettings(url, body, button, message) {
    button.disabled = true;
    message.textContent = 'Wird gespeichert ...';
    message.dataset.state = '';

    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'requesttoken': OC.requestToken
            },
            body: JSON.stringify(body)
        });

        const data = await response.json();

        if (!response.ok) {
            throw new Error(data.message || 'Speichern fehlgeschlagen.');
        }

        message.textContent = data.message;
        message.dataset.state = 'success';
        return true;

    } catch (error) {
        message.textContent = error.message;
        message.dataset.state = 'error';
        return false;
    } finally {
        button.disabled = false;
    }
}

// Access to this app and to vereinsbuchhaltung (Nextcloud's
// "limit to groups" setting).
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.va-access').forEach((root) => {
        const restricted = root.querySelector('.va-access-restricted');
        const groups = root.querySelector('.va-access-groups');
        const saveButton = root.querySelector('.va-save-access');
        const message = root.querySelector('.va-access-message');

        // App not enabled: nothing to change.
        if (!restricted || !groups || !saveButton || !message) return;

        const required = (root.dataset.required || '')
            .split(',')
            .filter(Boolean);
        vaEnhanceGroupSelect(groups);

        // The combo box follows the native list.
        function refresh() {
            groups.disabled = !restricted.checked;
        }

        restricted.addEventListener('change', refresh);

        saveButton.addEventListener('click', () => {
            const selected = Array.from(groups.selectedOptions)
                .map((option) => option.value);

            if (
                restricted.checked
                && !required.every((group) => selected.includes(group))
            ) {
                message.textContent =
                    'Die Gruppen ' + required.join(' und ')
                    + ' müssen Zugang behalten.';
                message.dataset.state = 'error';
                return;
            }

            vaPostSettings(root.dataset.saveUrl, {
                app: root.dataset.app,
                restricted: restricted.checked,
                groups: restricted.checked ? selected : []
            }, saveButton, message);
        });

        refresh();
    });
});

// Operating switches.
document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('va-operation');

    if (!root) return;

    const saveButton = root.querySelector('#va-save-operation');
    const message = root.querySelector('#va-operation-message');
    const value = (id) => root.querySelector(id).checked;

    saveButton.addEventListener('click', async () => {
        const saved = await vaPostSettings(root.dataset.saveUrl, {
            automatic: value('#va-op-automatic'),
            testMode: value('#va-op-test-mode'),
            boardNotifications: value('#va-op-board-notifications'),
            boardEmail: value('#va-op-board-email'),
            requiredVotes: root.querySelector('#va-op-required-votes').value.trim()
        }, saveButton, message);

        // Refresh status hints.
        if (saved) {
            window.setTimeout(() => window.location.reload(), 1000);
        }
    });
});

// Retention period for unconfirmed applications.
document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('va-retention');

    if (!root) return;

    const input = root.querySelector('#va-retention-days');
    const saveButton = root.querySelector('#va-save-retention');
    const message = root.querySelector('#va-retention-message');

    saveButton.addEventListener('click', async () => {
        const saved = await vaPostSettings(root.dataset.saveUrl, {
            days: input.value.trim()
        }, saveButton, message);

        // Refresh the number of affected applications.
        if (saved) {
            window.setTimeout(() => window.location.reload(), 1000);
        }
    });
});

// Deleting test data (only in test mode, after explicit confirmation).
document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('va-test-data');

    if (!root) return;

    const confirmBox = root.querySelector('#va-test-data-confirm');
    const deleteButton = root.querySelector('#va-delete-test-data');
    const message = root.querySelector('#va-test-data-message');

    confirmBox.addEventListener('change', () => {
        deleteButton.disabled = confirmBox.disabled || !confirmBox.checked;
    });

    deleteButton.addEventListener('click', async () => {
        if (!confirmBox.checked) return;

        const done = await vaPostSettings(root.dataset.deleteUrl, {
            confirm: '1'
        }, deleteButton, message);

        confirmBox.checked = false;
        deleteButton.disabled = true;

        // Refresh the preview; keep the result readable for a moment.
        if (done) {
            window.setTimeout(() => window.location.reload(), 4000);
        }
    });
});
