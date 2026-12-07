/**
 * Group multi-select in Nextcloud's look: select2 from the Nextcloud core
 * bundle (as in other apps of this instance). Without it the plain list
 * stays usable.
 *
 * @return {boolean} whether select2 is used
 */
function vaEnhanceGroupSelect(select) {
    if (
        !select
        || typeof window.jQuery === 'undefined'
        || typeof window.jQuery.fn.select2 !== 'function'
    ) {
        return false;
    }

    try {
        window.jQuery(select).select2({
            width: 'off',
            placeholder: 'Gruppen auswählen …',
            allowClear: true
        });
        return true;
    } catch (error) {
        console.error('Gruppenauswahl:', error);
        return false;
    }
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

    // select2 reports changes as jQuery events only.
    if (vaEnhanceGroupSelect(allowedSelect)) {
        window.jQuery(allowedSelect).on('change', refresh);
    }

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
        const enhanced = vaEnhanceGroupSelect(groups);

        function refresh() {
            groups.disabled = !restricted.checked;

            if (enhanced) {
                window.jQuery(groups).select2('enable', restricted.checked);
            }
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
