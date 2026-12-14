(() => {
    'use strict';
    const root = document.querySelector('.isc-admin');
    if (!root || !window.iscExisting) return;
    const states = new WeakMap();
    const originals = receipt => receipt.sources || [receipt.source];
    const sourceNames = receipt => originals(receipt).map(item => `#${item.id} ${item.name}`).join(', ');
    const state = form => {
        if (!states.has(form)) states.set(form, { generation: 0, target: null, receipt: null, frame: null, controller: null });
        return states.get(form);
    };
    const find = (form, selector) => form.querySelector(selector);
    const status = (form, message) => { find(form, '.isc-existing-status').textContent = message; };
    const pickerStatus = (form, message) => { find(form, '.isc-picker-status').textContent = message; };
    const invalidate = (form, resetDelete = false) => {
        const s = state(form); s.generation++; s.controller?.abort(); s.receipt = null;
        if (resetDelete) find(form, '[name=delete_original]').checked = false;
        find(form, '.isc-existing-review').hidden = true;
        find(form, '.isc-confirm-existing').hidden = true;
        find(form, '.isc-retry-cleanup').hidden = true;
        find(form, '.isc-review-existing').hidden = false;
        find(form, '.isc-review-existing').disabled = !s.target;
        status(form, '');
        pickerStatus(form, '');
    };
    const request = async (form, op, fields = {}, mutation = false) => {
        const s = state(form), generation = s.generation;
        if (!mutation) { s.controller?.abort(); s.controller = new AbortController(); }
        const controller = s.controller;
        const response = await fetch(iscExisting.url, { method: 'POST', credentials: 'same-origin',
            body: new URLSearchParams({ action: 'isc_existing_media', nonce: iscExisting.nonce, source: form.dataset.source, op, ...fields }),
            ...(!mutation ? { signal: controller.signal } : {}) });
        const json = await response.json();
        if (generation !== s.generation || (!mutation && form.hidden)) return null;
        if (!json.success) throw new Error(json.data?.message || 'The request could not be completed.');
        return json.data;
    };
    const reset = editor => {
        const upload = find(editor, '.isc-replace-form'); upload.reset();
        find(upload, '[name=isc_filename]').dataset.custom = '';
        find(upload, '[name=isc_file]').dispatchEvent(new Event('change', { bubbles: true }));
        const form = find(editor, '.isc-existing-form'); invalidate(form, true);
        const s = state(form); s.target = null;
        if (s.frame) s.frame.state().get('selection').reset();
        form.reset();
        find(form, '.isc-existing-preview').hidden = true; find(form, '.isc-existing-preview').removeAttribute('src');
        find(form, '.isc-existing-name').textContent = 'No image selected'; find(form, '[name=delete_original]').disabled = true;
        find(form, '.isc-review-existing').disabled = true; selectTab(find(editor, '[data-source-tab]:not(:disabled)'));
    };
    function selectTab(tab) {
        const editor = tab.closest('.isc-replacement-editor');
        if (editor.dataset.busy === 'true' || tab.disabled) return;
        const existing = find(editor, '.isc-existing-form'); invalidate(existing, true);
        editor.querySelectorAll('[role=tab]').forEach(button => {
            const active = tab === button; button.setAttribute('aria-selected', String(active)); button.tabIndex = active ? 0 : -1;
            const panel = document.getElementById(button.getAttribute('aria-controls')); panel.hidden = !active;
        });
        // Independent forms also disable inactive upload controls so browser validation cannot leak.
        const upload = find(editor, '.isc-replace-form');
        upload.querySelectorAll('input,button').forEach(control => { control.disabled = upload.hidden || control.dataset.renameUnavailable === '1'; });
        if (!upload.hidden) find(upload, '[name=isc_mode]:checked').dispatchEvent(new Event('change', { bubbles: true }));
    }
    const chooseMedia = form => {
        if (!window.wp?.media) { pickerStatus(form, 'The WordPress Media Library could not be loaded. Reload this page and try again.'); return; }
        invalidate(form, true);
        const s = state(form);
        if (!s.frame) {
            s.frame = wp.media({
                title: 'Choose an existing image', button: { text: 'Use this image' },
                library: { type: ['image/jpeg', 'image/png', 'image/webp'], post__not_in: [Number(form.dataset.source)] },
                multiple: false, uploader: false
            });
            s.frame.state('library').set({ content: 'browse', contentUserSetting: false, syncSelection: false });
            s.frame.$el.addClass('isc-media-picker');
            // This source tab selects existing attachments; uploads retain their own form.
            s.frame.on('router:render:browse', router => router.unset('upload'));
            s.frame.on('open', () => {
                s.frame.state().get('selection').reset(s.target ? [wp.media.attachment(s.target.id)] : []);
            });
            s.frame.on('select', () => {
                if (form.hidden || form.closest('.isc-replacement-editor').dataset.busy === 'true') return;
                const item = s.frame.state().get('selection').first()?.toJSON();
                if (!item || item.id === Number(form.dataset.source) || !['image/jpeg', 'image/png', 'image/webp'].includes(item.mime)) {
                    pickerStatus(form, 'Choose a different JPEG, PNG or WebP image.'); return;
                }
                invalidate(form, true); s.target = { id: item.id };
                const preview = find(form, '.isc-existing-preview'); preview.src = item.url; preview.hidden = false;
                find(form, '.isc-existing-name').textContent = `${item.filename} · #${item.id} · ${item.width} × ${item.height} px`;
                find(form, '[name=delete_original]').disabled = false; find(form, '.isc-review-existing').disabled = false;
                pickerStatus(form, 'Image selected. Review the replacement to check its files and references.');
            });
        }
        s.frame.open();
    };
    const review = async form => {
        invalidate(form); const s = state(form); if (!s.target) return;
        find(form, '.isc-review-existing').disabled = true; status(form, 'Checking references and original files...');
        try {
            const data = await request(form, 'preview', { target: String(s.target.id), delete: find(form, '[name=delete_original]').checked ? '1' : '0' });
            if (!data) return; s.receipt = data;
            const box = find(form, '.isc-existing-review'); box.replaceChildren(); box.hidden = false;
            const line = text => { const p = document.createElement('p'); p.textContent = text; box.append(p); };
            line(`Replace ${originals(data).length} original attachment(s) with #${data.target.id} ${data.target.name}:`);
            originals(data).forEach(item => line(`#${item.id} ${item.name}`));
            if (originals(data).length > 1) line('These attachments share registered files and will be replaced and deleted together.');
            line(`${data.result.references} reference fields will change. ${data.delete ? `${data.files} registered original files will be permanently removed.` : 'Original media and files will be kept.'}`);
            if (data.fallbacks.length) line(`Use target full image for ${data.fallbacks.length} unmatched variants: ${data.fallbacks.join(', ')}`);
            data.warnings.forEach(line);
            find(form, '.isc-review-existing').hidden = true;
            const confirm = find(form, '.isc-confirm-existing'); confirm.textContent = data.delete ? `Replace references and delete ${originals(data).length} original attachment(s)` : 'Replace references'; confirm.hidden = false;
            status(form, 'Review is ready. The selected existing image will stay unchanged.');
        } catch (error) { if (error.name !== 'AbortError') status(form, error.message); }
        finally { find(form, '.isc-review-existing').disabled = !s.target; }
    };
    const execute = async (form, retry = false) => {
        const s = state(form); if (!s.receipt) return;
        const editor = form.closest('.isc-replacement-editor'); if (editor.dataset.busy === 'true') return;
        const r = s.receipt;
        if (!window.confirm(retry ? `Retry cleanup of ${sourceNames(r)} and their verified files? References will not be replaced again.` : `Replace ${r.result.references} reference fields from ${sourceNames(r)} with #${r.target.id} ${r.target.name}? ${r.delete ? `Permanently delete all ${originals(r).length} listed original attachment(s) and ${r.files} registered files. There is no undo button.` : 'Keep the original media and files.'}`)) return;
        editor.dataset.busy = 'true';
        const controls = [...editor.querySelectorAll('input,button')].map(control => [control, control.disabled]);
        controls.forEach(([control]) => { control.disabled = true; });
        status(form, retry ? 'Checking and cleaning up original files...' : 'Replacing references... Keep this page open.');
        let data = null;
        try {
            data = await request(form, retry ? 'retry' : 'execute', { uuid: r.uuid }, true);
            if (!data) return; s.receipt = data;
            const cleanup = data.result.cleanup;
            status(form, `${cleanup === 'incomplete' ? 'References replaced; original media cleanup incomplete.' : cleanup === 'deleted' ? 'References replaced. Original media and registered files deleted.' : cleanup === 'retained' ? 'References replaced. Original media and files retained.' : 'Replacement receipt saved. Check the operation before continuing.'} ${data.warnings.join(' ')}${data.result.remaining_ids?.length ? ` Remaining attachments: ${data.result.remaining_ids.map(id => '#' + id).join(', ')}` : ''}${data.result.remaining.length ? ` Remaining files: ${data.result.remaining.join(', ')}` : ''}`);
            find(form, '.isc-confirm-existing').hidden = true; find(form, '.isc-review-existing').hidden = true;
            find(form, '.isc-retry-cleanup').hidden = !['incomplete', 'pending'].includes(cleanup);
            find(form, '.isc-reload-existing').hidden = false;
        } catch (error) { status(form, `${error.message} If the connection was lost, retry this request to read the saved operation result.`); }
        finally {
            editor.dataset.busy = 'false'; controls.forEach(([control, disabled]) => { control.disabled = disabled; });
            if (data) {
                // After mutation only explicit receipt retry or refresh is available.
                editor.querySelectorAll('[role=tab],input,.isc-choose-media,.isc-existing-cancel').forEach(control => { control.disabled = true; });
                find(form, '.isc-retry-cleanup').disabled = false;
            }
        }
    };
    root.querySelectorAll('.isc-replacement-editor').forEach(editor => { if (find(editor, '[data-source-tab=upload]').disabled) selectTab(find(editor, '[data-source-tab=existing]')); });
    root.addEventListener('isc-editor-reset', event => reset(find(event.target, '.isc-replacement-editor')));
    root.addEventListener('change', event => { if (event.target.name === 'delete_original') invalidate(event.target.form); });
    root.addEventListener('submit', event => { if (event.target.matches('.isc-existing-form')) { event.preventDefault(); if (!event.target.hidden) review(event.target); } });
    root.addEventListener('keydown', event => {
        if (event.target.matches('[data-source-tab]') && ['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) {
            event.preventDefault(); const tabs = [...event.target.parentElement.querySelectorAll('button')];
            const next = event.key === 'Home' ? tabs[0] : event.key === 'End' ? tabs[1] : tabs.find(tab => tab !== event.target);
            if (!next.disabled) { selectTab(next); next.focus(); }
        }
    });
    root.addEventListener('click', async event => {
        const cleanup = event.target.closest('.isc-saved-cleanup');
        if (cleanup && !cleanup.disabled && window.confirm(`Retry cleanup of ${cleanup.dataset.originals || '#' + cleanup.dataset.source} and their verified files? References will not be replaced again.`)) {
            cleanup.disabled = true; const feedback = cleanup.nextElementSibling; feedback.textContent = 'Checking original cleanup...';
            try {
                const response = await fetch(iscExisting.url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'isc_existing_media', nonce: iscExisting.nonce, source: cleanup.dataset.source, uuid: cleanup.dataset.receipt, op: 'retry' }) });
                const json = await response.json(); if (!json.success) throw new Error(json.data?.message || 'Cleanup could not be completed.');
                feedback.textContent = json.data.result.cleanup === 'deleted' ? 'Original media deleted. Refresh results.' : 'Cleanup incomplete. ' + json.data.warnings.join(' ');
                if (json.data.result.cleanup === 'deleted') cleanup.hidden = true;
            } catch (error) { feedback.textContent = error.message; }
            finally { cleanup.disabled = false; }
        }
        const tab = event.target.closest('[data-source-tab]'); if (tab && !tab.disabled) selectTab(tab);
        const update = event.target.closest('.isc-update');
        if (update) { const panel = document.getElementById(update.getAttribute('aria-controls')); if (panel.hidden) invalidate(find(panel, '.isc-existing-form'), true); }
        const form = event.target.closest('.isc-existing-form'); if (!form || form.hidden || form.closest('.isc-replacement-editor').dataset.busy === 'true') return;
        const choose = event.target.closest('.isc-choose-media'); if (choose && !choose.disabled) chooseMedia(form);
        if (event.target.closest('.isc-confirm-existing')) execute(form);
        if (event.target.closest('.isc-retry-cleanup')) execute(form, true);
        if (event.target.closest('.isc-existing-cancel')) {
            const editor = form.closest('.isc-replacement-editor'), panel = editor.closest('.isc-editor-row');
            reset(editor); panel.hidden = true;
            const toggle = panel.closest('.isc-result').querySelector('.isc-update'); toggle.setAttribute('aria-expanded', 'false'); toggle.focus();
        }
    });
})();
