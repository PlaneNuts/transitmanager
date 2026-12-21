/**
 * transitmanager plugin for GLPI
 *
 * CSP-safe confirmation for buttons and links: <button data-transitmanager-confirm="Message">.
 * Inline onclick handlers are blocked by GLPI's Content Security Policy (11.0.15+), and the
 * core data-glpi-confirm attribute only exists from 11.0.15, so the plugin ships its own.
 * Served from public/js/ as /plugins/transitmanager/js/transitmanager.js.
 */
document.addEventListener('click', (event) => {
    const element = event.target.closest('[data-transitmanager-confirm]');
    if (element === null) {
        return;
    }
    if (!window.confirm(element.getAttribute('data-transitmanager-confirm'))) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, true);

/**
 * Ship form: barcode scanning (SPEC.md §8.3).
 *
 * A scanner types the code and presses Enter. Each code is looked up by ajax/lookup.php (POST,
 * CSRF token from GLPI's meta tag in the X-Glpi-Csrf-Token header); found items are added to
 * the items table, several matches are offered as choices, anything else is shown inline under
 * the scan field, which keeps the focus. Lookups are queued so fast scans keep their order.
 * Nothing here is trusted by the server: the Ship POST rechecks every item.
 */
document.addEventListener('DOMContentLoaded', () => {
    const card = document.getElementById('transitmanager-scan');
    if (card === null) {
        return;
    }

    const input       = document.getElementById('transitmanager-scan-input');
    const message     = document.getElementById('transitmanager-scan-message');
    const choicesBox  = document.getElementById('transitmanager-scan-choices');
    const tbody       = document.getElementById('transitmanager-ship-items');
    const emptyRow    = document.getElementById('transitmanager-ship-empty');
    const destination = document.getElementById('transitmanager-destination');
    const submit      = document.getElementById('transitmanager-ship-submit');
    const url         = card.dataset.lookupUrl;
    const strings     = JSON.parse(card.dataset.strings);
    const tokenMeta   = document.querySelector('meta[property="glpi:csrf_token"]');
    let queue         = Promise.resolve();

    const format = (text, value) => text.replace('%s', value);

    const rows = () => Array.from(tbody.querySelectorAll('tr[data-transitmanager-row]'));

    // Source entities of the rows that will actually be shipped (unticked connected items don't).
    const sources = () => {
        const ids = new Set();
        rows().forEach((row) => {
            const checkbox = row.querySelector('input[type="checkbox"]');
            if (checkbox === null || checkbox.checked) {
                ids.add(row.dataset.entity);
            }
        });
        return Array.from(ids);
    };

    const showMessage = (text, kind) => {
        message.textContent = text;
        message.className = 'mt-2 small ' + (kind === 'error' ? 'text-danger fw-bold' : 'text-success');
        input.classList.toggle('is-invalid', kind === 'error');
    };

    const refreshState = () => {
        const count = rows().length;
        emptyRow.hidden = count > 0;
        submit.disabled = count === 0;
    };

    const setDestinations = (list) => {
        const current = destination.value;
        destination.querySelectorAll('option:not([value="-1"])').forEach((option) => option.remove());
        list.forEach((entry) => {
            const option = document.createElement('option');
            option.value = String(entry.id);
            option.textContent = entry.name;
            destination.appendChild(option);
        });
        destination.value = list.some((entry) => String(entry.id) === current) ? current : '-1';
    };

    const request = (params) => {
        const body = new URLSearchParams();
        Object.entries(params).forEach(([key, value]) => {
            if (Array.isArray(value)) {
                value.forEach((item) => body.append(key + '[]', item));
            } else {
                body.append(key, value);
            }
        });
        rows().forEach((row) => body.append('seen[]', row.dataset.transitmanagerRow));
        sources().forEach((id) => body.append('sources[]', id));

        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'X-Glpi-Csrf-Token': tokenMeta !== null ? tokenMeta.getAttribute('content') : '',
            },
            body: body,
        }).then((response) => {
            if (!response.ok) {
                throw new Error(String(response.status));
            }
            return response.json();
        });
    };

    const cell = (text) => {
        const td = document.createElement('td');
        td.textContent = text ?? '';
        return td;
    };

    const icon = (classes, title) => {
        const i = document.createElement('i');
        i.className = 'ti ' + classes;
        if (title) {
            i.title = title;
        }
        return i;
    };

    const addRow = (line) => {
        const key   = line.itemtype + ':' + line.items_id;
        const tr    = document.createElement('tr');
        const rowId = 'row_' + line.itemtype.replace(/\\/g, '_') + '_' + line.items_id;
        tr.dataset.transitmanagerRow = key;
        tr.dataset.entity = String(line.entities_id);
        if (line.host_key) {
            tr.dataset.host = line.host_key;
        }

        const include = document.createElement('td');
        const field = document.createElement('input');
        field.name = 'items[' + line.itemtype + '][]';
        field.value = String(line.items_id);
        if (line.host_key && !line.forced) {
            field.type = 'checkbox';
            field.className = 'form-check-input';
            field.checked = true;
            field.id = rowId;
            include.appendChild(field);
        } else {
            field.type = 'hidden';
            include.appendChild(field);
            include.appendChild(line.forced
                ? icon('ti-lock text-muted', strings.locked)
                : icon('ti-check text-success', strings.included));
        }
        tr.appendChild(include);

        tr.appendChild(cell(line.type_label));

        const name = document.createElement('td');
        const label = document.createElement('label');
        label.textContent = line.name;
        if (line.host_key && !line.forced) {
            label.htmlFor = rowId;
        }
        name.appendChild(label);
        if (line.host) {
            const badge = document.createElement('span');
            badge.className = 'badge bg-secondary-lt ms-1';
            badge.appendChild(icon('ti-plug-connected'));
            badge.appendChild(document.createTextNode(' ' + format(strings.connected_to, line.host)));
            name.appendChild(badge);
        }
        tr.appendChild(name);

        tr.appendChild(cell(line.serial));
        tr.appendChild(cell(line.otherserial));
        tr.appendChild(cell(line.model));
        tr.appendChild(cell(line.status));
        tr.appendChild(cell(line.source_entity));

        const actions = document.createElement('td');
        actions.className = 'text-end';
        if (!line.host_key) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-ghost-danger';
            button.dataset.transitmanagerRemove = key;
            button.title = strings.remove;
            button.setAttribute('aria-label', strings.remove);
            button.appendChild(icon('ti-x'));
            actions.appendChild(button);
        }
        tr.appendChild(actions);

        tbody.insertBefore(tr, emptyRow);
    };

    const handle = (answer) => {
        choicesBox.replaceChildren();
        if (answer.status === 'added') {
            answer.rows.forEach(addRow);
            setDestinations(answer.destinations);
            refreshState();
            showMessage(format(strings.added, answer.rows.map((row) => row.name).join(', ')), 'ok');
        } else if (answer.status === 'choose') {
            showMessage(format(strings.choose, answer.code), 'ok');
            const list = document.createElement('div');
            list.className = 'list-group';
            answer.matches.forEach((match) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'list-group-item list-group-item-action';
                button.textContent = [match.type_label, match.name, match.serial, match.otherserial, match.source_entity]
                    .filter((part) => part)
                    .join(' · ');
                if (match.reason) {
                    button.disabled = true;
                    const reason = document.createElement('div');
                    reason.className = 'small text-danger';
                    reason.textContent = match.reason;
                    button.appendChild(reason);
                } else {
                    button.dataset.transitmanagerPick = match.itemtype + ':' + match.items_id;
                }
                list.appendChild(button);
            });
            choicesBox.appendChild(list);
        } else if (answer.status === 'destinations') {
            setDestinations(answer.destinations);
        } else {
            showMessage(answer.message ?? strings.error, 'error');
        }
    };

    const enqueue = (params) => {
        queue = queue
            .then(() => request(params))
            .then(handle)
            .catch(() => showMessage(strings.error, 'error'))
            .finally(() => input.focus());
    };

    input.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') {
            return;
        }
        // Never submit the ship form from the scan field.
        event.preventDefault();
        const code = input.value.trim();
        input.value = '';
        if (code !== '') {
            enqueue({action: 'scan', code: code});
        }
    });

    card.addEventListener('click', (event) => {
        const pick = event.target.closest('[data-transitmanager-pick]');
        if (pick === null) {
            return;
        }
        const separator = pick.dataset.transitmanagerPick.lastIndexOf(':');
        enqueue({
            action: 'pick',
            itemtype: pick.dataset.transitmanagerPick.slice(0, separator),
            items_id: pick.dataset.transitmanagerPick.slice(separator + 1),
        });
    });

    tbody.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-transitmanager-remove]');
        if (remove === null) {
            return;
        }
        const key = remove.dataset.transitmanagerRemove;
        rows().forEach((row) => {
            if (row.dataset.transitmanagerRow === key || row.dataset.host === key) {
                row.remove();
            }
        });
        refreshState();
        enqueue({action: 'destinations'});
    });

    // Unticking a connected item can change the source entities.
    tbody.addEventListener('change', (event) => {
        if (event.target.matches('input[type="checkbox"]')) {
            enqueue({action: 'destinations'});
        }
    });

    refreshState();
});
