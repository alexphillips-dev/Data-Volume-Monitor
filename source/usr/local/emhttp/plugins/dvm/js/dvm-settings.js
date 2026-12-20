/* Copyright 2026 alexphillips-dev. Licensed under GPL-2.0. */
(function (root) {
    'use strict';
    // Keep the native forms intact. The shared Apply rows stay outside the
    // panels, so hiding a section never removes fields from a submission.
    function mount(control, onChange) {
        const list = control.querySelector('[role="tablist"]');
        if (list.childElementCount) return;
        const panels = Array.from(control.querySelectorAll('[data-dvm-tab]'));
        const forms = Array.from(control.querySelectorAll('form'));
        const extras = control.querySelectorAll('[data-dvm-for]');
        const key = 'dvm.settings.activeTab';
        const tabs = panels.map((panel, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.id = panel.id.replace('dvm-panel-', 'dvm-tab-');
            button.setAttribute('role', 'tab');
            button.setAttribute('aria-controls', panel.id);
            button.textContent = panel.dataset.dvmTab;
            panel.setAttribute('role', 'tabpanel');
            panel.setAttribute('aria-labelledby', button.id);
            panel.tabIndex = 0;
            button.addEventListener('click', () => select(index));
            button.addEventListener('keydown', event => {
                const last = panels.length - 1;
                const target = {ArrowLeft:index ? index - 1 : last, ArrowRight:index === last ? 0 : index + 1,
                    Home:0, End:last}[event.key];
                if (typeof target !== 'number' || event.altKey || event.ctrlKey || event.metaKey) return;
                event.preventDefault();
                select(target);
                tabs[target].focus();
            });
            list.append(button);
            return button;
        });

        function select(index) {
            const active = panels[index];
            forms.forEach(form => { form.hidden = !form.contains(active) && !active.contains(form); });
            extras.forEach(element => { element.hidden = element.dataset.dvmFor !== active.id; });
            panels.forEach((panel, i) => {
                panel.hidden = i !== index;
                tabs[i].setAttribute('aria-selected', String(i === index));
                tabs[i].tabIndex = i === index ? 0 : -1;
            });
            try { root.sessionStorage.setItem(key, active.id); } catch (_) { /* Storage is optional. */ }
            onChange(active);
        }

        // Reveal invalid fields before the browser tries to focus them.
        control.addEventListener('invalid', event => {
            const index = panels.indexOf(event.target.closest('[data-dvm-tab]'));
            if (index >= 0 && panels[index].hidden) select(index);
        }, true);
        let saved;
        try { saved = root.sessionStorage.getItem(key); } catch (_) { /* Start on Service. */ }
        list.hidden = false;
        select(Math.max(0, panels.findIndex(panel => panel.id === saved)));
    }
    root.DVMSettings = {mount};
})(window);
