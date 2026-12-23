import './bootstrap';

const submittingForms = new Map();

document.addEventListener('submit', (event) => {
    const form = event.target;

    if (event.defaultPrevented || !(form instanceof HTMLFormElement) || form.dataset.disableSubmit === 'false') {
        return;
    }
    if (submittingForms.has(form)) {
        event.preventDefault();
        return;
    }

    const submitter = event.submitter;
    submittingForms.set(form, submitter);
    form.setAttribute('aria-busy', 'true');

    if (!(submitter instanceof HTMLButtonElement)) {
        return;
    }

    // A disabled submitter is omitted when the browser serializes the form.
    submitter.dataset.originalLabel = submitter.innerHTML;
    submitter.setAttribute('aria-disabled', 'true');
    submitter.setAttribute('aria-busy', 'true');

    if (submitter.dataset.loadingLabel) {
        submitter.textContent = submitter.dataset.loadingLabel;

        return;
    }

    if (! submitter.querySelector('svg')) {
        submitter.textContent = 'Procesando...';
    }
});

window.addEventListener('pageshow', () => {
    for (const [form, button] of submittingForms) {
        form.removeAttribute('aria-busy');
        if (button instanceof HTMLButtonElement) {
            button.removeAttribute('aria-disabled');
            button.removeAttribute('aria-busy');
            button.innerHTML = button.dataset.originalLabel;
            delete button.dataset.originalLabel;
        }
    }
    submittingForms.clear();
});

document.addEventListener('DOMContentLoaded', () => {
    const tabs = [...document.querySelectorAll('[data-settings-tab]')];
    const panels = [...document.querySelectorAll('[data-settings-panel]')];

    if (! tabs.length || ! panels.length) {
        return;
    }

    const hashToTab = {
        '#agenda-preferences': 'agenda',
        '#whatsapp-channel': 'whatsapp',
        '#assisted-activation': 'whatsapp',
        '#branches': 'branches',
        '#team': 'team',
    };

    const activate = (tabName, scroll = false) => {
        const selected = tabs.some((tab) => tab.dataset.settingsTab === tabName) ? tabName : 'profile';

        tabs.forEach((tab) => {
            tab.setAttribute('aria-selected', tab.dataset.settingsTab === selected ? 'true' : 'false');
        });

        panels.forEach((panel) => {
            panel.hidden = panel.dataset.settingsPanel !== selected;
        });

        if (scroll) {
            document.querySelector(`[data-settings-panel="${selected}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    };

    tabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            activate(tab.dataset.settingsTab, true);
            history.replaceState(null, '', `#${tab.dataset.settingsTab}`);
        });
    });

    document.addEventListener('click', (event) => {
        const anchor = event.target.closest('a[href^="#"]');

        if (! anchor) {
            return;
        }

        const tabName = hashToTab[anchor.getAttribute('href')];

        if (tabName) {
            activate(tabName, true);
        }
    });

    activate(hashToTab[window.location.hash] || window.location.hash.replace('#', '') || 'profile');
});
