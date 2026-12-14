(() => {
    'use strict';
    const root = document.querySelector('.isc-admin');
    if (!root || !window.iscTracking) return;
    const tabs = root.querySelector('.isc-tabs');
    const activeTab = tabs?.querySelector('.is-active');
    if (activeTab) {
        // Reveal the selected project horizontally without moving the page vertically.
        const offset = activeTab.getBoundingClientRect().left - tabs.getBoundingClientRect().left;
        tabs.scrollLeft += offset - Math.max(0, (tabs.clientWidth - activeTab.offsetWidth) / 2);
    }
    const tracker = root.querySelector('.isc-tracker');
    const task = tracker?.dataset.task;
    const scans = new Map();
    // Presentation is derived from the existing runner/job state, never persisted separately.
    const showScanState = (panel, state) => {
        const [title, hint] = iscTracking.scanStates[state];
        panel.dataset.scanState = state;
        const status = panel.querySelector('.isc-scan-status');
        if (status.textContent !== title) status.textContent = title;
        const help = panel.querySelector('.isc-scan-hint');
        if (help.textContent !== hint) help.textContent = hint;
        help.hidden = !hint;
    };
    let searching = false;
    const api = async (op, extra = {}) => {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(iscTracking.url, {method: 'POST', credentials: 'same-origin', signal: controller.signal, body: new URLSearchParams({action: 'isc_tracking', _wpnonce: iscTracking.nonce, task, op, ...extra})});
            let data;
            try { data = await response.json(); } catch (_) { throw new Error('The server response could not be read. Reload or resume to retry.'); }
            if (!response.ok || !data.success) throw new Error(data.data?.message || 'Tracking failed. Resume to retry.');
            return data.data;
        } catch (error) {
            if (error.name === 'AbortError') throw new Error('The request timed out. No more batches will be sent. Resume to retry the saved step.');
            throw error;
        } finally { clearTimeout(timeout); }
    };
    const reload = () => {
        const url = new URL(location.href); url.searchParams.delete('isc_run'); url.searchParams.delete('isc_notice');
        location.assign(url.href);
    };
    const queuePanel = tracker?.querySelector('.isc-queue');
    let queueState = queuePanel ? JSON.parse(queuePanel.dataset.state) : {queue: {}};
    let queueBusy = false, queueRunning = false, queueActive = false, leaving = false;
    let queueSession = '', queueWork = null, queuePending = '', queueMessage = '';
    const showQueue = () => {
        if (!queuePanel) return;
        const q = queueState.queue;
        const resumable = q.engine === Number(iscTracking.usageEngine) && ['running', 'paused'].includes(q.status);
        const live = queueRunning && !leaving;
        const state = live ? 'running' : queueActive ? (queuePending === 'cancel' ? 'stopping' : 'pausing')
            : queueBusy ? 'updating' : queueMessage && !resumable ? 'error' : !q.id ? 'idle' : q.engine !== Number(iscTracking.usageEngine) || q.status === 'cancelled' ? 'stopped'
            : q.status === 'complete' ? (q.failed || q.warnings ? 'issues' : 'complete') : 'paused';
        showScanState(queuePanel, state);
        const start = tracker.querySelector('.isc-queue-start');
        start.disabled = queueBusy || queueActive || resumable;
        start.textContent = live ? 'Scan usage · Scanning' : q.id ? 'Rescan usage' : 'Scan usage';
        start.classList.toggle('isc-scan-start', live || !q.id);
        start.classList.toggle('isc-scan-rescan', !live && !!q.id);
        queuePanel.querySelector('.isc-queue-pause').hidden = !live;
        queuePanel.querySelector('.isc-queue-resume').hidden = !resumable || queueActive;
        queuePanel.querySelector('.isc-queue-cancel').hidden = !resumable && !queueActive;
        queuePanel.querySelectorAll('button').forEach(button => { button.disabled = queueBusy; });
        const meter = queuePanel.querySelector('.isc-queue-meter');
        meter.hidden = !live; meter.max = Math.max(1, q.work_total || 0); meter.value = q.scanned || 0;
        const label = live ? 'Scanning' : queueActive ? (queuePending === 'cancel' ? 'Stopping after the current batch' : 'Pausing after the current batch') : q.status === 'cancelled' ? 'Stopped' : q.status === 'complete' ? (q.failed || q.warnings ? 'Finished with issues' : 'Completed') : 'Paused';
        let text = !q.id ? 'Select Scan usage to scan every saved image in this project.' : q.engine !== Number(iscTracking.usageEngine)
            ? 'Earlier scan used a different scope. Select Rescan usage to include unpublished content. Saved results are retained.'
            : `${label}: ${q.scanned} / ${q.work_total} document checks · ${q.processed} / ${q.total} images completed · ${q.found} image/page references · ${q.failed} need retry · ${q.warnings} warnings.`;
        if (q.engine === Number(iscTracking.usageEngine) && !live && resumable && !queueActive) text += ' Select Resume scan to continue.';
        if (queueMessage) text += ' ' + queueMessage;
        queuePanel.querySelector('.isc-queue-progress').textContent = text;
    };
    const leaveQueue = () => {
        queueRunning = false; queuePending = queuePending || 'pause';
        const q = queueState.queue;
        if (queueSession && q.status === 'running') {
            // Best effort only. No worker exists: even if this request is lost, no next batch runs.
            navigator.sendBeacon(iscTracking.url, new URLSearchParams({action: 'isc_tracking', _wpnonce: iscTracking.nonce, task, op: `queue_${queuePending}`, job: q.id, runner: queueSession}));
        }
        showQueue();
    };
    const runQueue = async () => {
        if (queueActive || leaving) return;
        queueActive = true; queueRunning = true; queuePending = ''; showQueue();
        try {
            while (queueRunning && !leaving && queueState.queue.status === 'running') {
                const q = queueState.queue;
                queueState = await api('queue_step', {job: q.id, step: q.step, runner: queueSession});
                showQueue();
                if (queueRunning && !leaving && queueState.queue.step % 5 === 0) {
                    for (const state of scans.values()) { if (!state.panel.hidden && !state.active) await load(state); }
                }
            }
        } catch (error) { queueMessage = error.message; queuePending = queuePending || 'pause'; }
        finally {
            queueRunning = false;
            if (queueState.queue.status === 'running' && queueSession) {
                queuePending = queuePending || 'pause'; showQueue();
                if (leaving) leaveQueue();
                else {
                    try { queueState = await api(`queue_${queuePending}`, {job: queueState.queue.id, runner: queueSession}); }
                    catch (error) { queueMessage = queueMessage || error.message; }
                }
            }
            queueActive = false; queueSession = ''; queuePending = ''; showQueue();
            if (!leaving) {
                for (const state of scans.values()) { if (!state.panel.hidden && !state.active) { try { await load(state); } catch (_) { /* Reopening the row retries this read. */ } } }
            }
        }
    };
    const controlQueue = async operation => {
        if (queueBusy) return;
        if (queueActive) {
            if (operation !== 'pause' && operation !== 'cancel') return;
            queueRunning = false; queuePending = operation; showQueue();
            await queueWork; return;
        }
        queueBusy = true; queueMessage = ''; queuePending = ''; showQueue();
        scans.forEach(state => { state.running = false; });
        try {
            queueState = await api(`queue_${operation}`, {job: queueState.queue.id || ''});
            if ((operation === 'start' || operation === 'resume') && queueState.queue.status === 'running') {
                queueSession = queueState.queue.runner;
                if (leaving) leaveQueue();
                else { queueWork = runQueue(); }
            }
        } catch (error) {
            queueMessage = error.message;
            try { queueState = await api('queue_get'); } catch (_) { /* Keep saved progress. */ }
        } finally { queueBusy = false; showQueue(); }
    };
    const search = async () => {
        if (searching) return;
        searching = true;
        const progress = tracker.querySelector('.isc-search-progress');
        const resume = tracker.querySelector('.isc-search-resume');
        const pause = tracker.querySelector('.isc-search-pause');
        if (resume) resume.hidden = true;
        if (pause) pause.hidden = false;
        let job = JSON.parse(tracker.dataset.job);
        try {
            while (searching && job.status === 'running') {
                progress.textContent = `Searching… ${job.matched} matches, ${job.added} new images. Saved images are retained.`;
                ({job} = await api('search_step', {job: job.id, step: job.step}));
                tracker.dataset.job = JSON.stringify(job);
            }
            if (searching && job.status === 'complete') reload();
            else progress.textContent = 'Paused. Saved results are retained. Resume when ready.';
        } catch (error) { progress.textContent = error.message; }
        finally { searching = false; if (resume) resume.hidden = job.status === 'complete'; if (pause) pause.hidden = true; }
    };
    const stateFor = panel => {
        const image = panel.closest('.isc-result').dataset.iscId;
        if (!scans.has(image)) scans.set(image, {image, panel, running: false, active: false, job: {}});
        return scans.get(image);
    };
    const showJob = (state, failed = false) => {
        const {panel, job, running} = state;
        const earlierScope = !!job.id && job.engine !== Number(iscTracking.usageEngine);
        const live = running && !leaving;
        const status = failed ? 'error' : state.queued ? 'queued' : live ? 'running' : state.active ? 'pausing'
            : !job.id ? 'idle' : earlierScope ? 'stopped' : job.status === 'complete' ? (job.warning_count ? 'issues' : 'complete') : 'paused';
        showScanState(panel.querySelector('.isc-usage-scan'), status);
        panel.querySelector('.isc-usage-start').disabled = state.active || state.queued;
        panel.querySelector('.isc-usage-resume').hidden = earlierScope || state.active || state.queued || job.status !== 'running';
        panel.querySelector('.isc-usage-pause').hidden = !live;
        panel.querySelector('.isc-usage-progress').textContent = job.id
            ? `${running ? 'Scanning' : job.status === 'complete' ? 'Scan completed' : 'Scan incomplete'}: ${job.scanned} / ${job.total} documents · ${job.found} matches${job.warning_count ? ` · ${job.warning_count} scan warnings` : ''}. Started ${new Date(job.started * 1000).toLocaleString()}.`
            : 'No page scan saved yet.';
        if (earlierScope) panel.querySelector('.isc-usage-progress').textContent = 'Earlier scan used a different scope. Select Rescan usage to include unpublished content. Saved results are retained.';
        if (state.queued) panel.querySelector('.isc-usage-progress').textContent = 'Included in the project scan. Use the project controls above. ' + panel.querySelector('.isc-usage-progress').textContent;
    };
    const load = async (state, page = 1) => {
        const data = await api('usage_get', {image: state.image, result_page: page});
        state.job = data.job;
        state.queued = data.queued;
        // HTML is escaped by the authenticated, same-origin server renderer.
        state.panel.querySelector('.isc-usage-results').innerHTML = data.html;
        showJob(state);
    };
    const run = async (state, restart = false) => {
        if (state.active || state.queued || leaving) return;
        state.active = true; state.running = true; showJob(state);
        try {
            if (restart) state.job = (await api('usage_start', {image: state.image})).job;
            while (state.running && !leaving && state.job.status === 'running') {
                showJob(state);
                state.job = (await api('usage_step', {image: state.image, job: state.job.id, step: state.job.cursor})).job;
            }
            state.active = false; state.running = false;
            await load(state);
        } catch (error) {
            state.active = false; state.running = false; showJob(state, true);
            state.panel.querySelector('.isc-usage-progress').textContent = error.message;
        }
    };
    root.addEventListener('submit', event => {
        if (event.target.matches('.isc-remove-search') && !window.confirm('Remove this saved search and all of its image tracking, page references and history? Media files, pages and other saved searches will be kept.')) event.preventDefault();
    });
    root.addEventListener('click', async event => {
        const target = event.target.closest('button'); if (!target) return;
        if (target.matches('.isc-queue-start')) return controlQueue('start');
        if (target.matches('.isc-queue-pause')) return controlQueue('pause');
        if (target.matches('.isc-queue-resume')) return controlQueue('resume');
        if (target.matches('.isc-queue-cancel')) return controlQueue('cancel');
        if (target.matches('.isc-search-resume')) return search();
        if (target.matches('.isc-search-pause')) { searching = false; target.disabled = true; setTimeout(() => { target.disabled = false; }, 500); return; }
        if (target.matches('.isc-check')) {
            target.disabled = true;
            try { await api(target.dataset.op, {image: target.closest('.isc-result').dataset.iscId, token: target.dataset.token}); reload(); }
            catch (error) { target.closest('td').querySelector('.isc-track-status').textContent = error.message; target.disabled = false; }
            return;
        }
        if (target.matches('.isc-usage-toggle')) {
            const panel = document.getElementById(target.getAttribute('aria-controls'));
            const state = stateFor(panel);
            panel.hidden = !panel.hidden; target.setAttribute('aria-expanded', String(!panel.hidden));
            if (panel.hidden) { state.running = false; return; }
            try { await load(state); if (!state.job.id && !state.queued && !panel.hidden) await run(state, true); }
            catch (error) { showJob(state, true); panel.querySelector('.isc-usage-progress').textContent = error.message; }
            return;
        }
        const panel = target.closest('.isc-usage-row'); if (!panel) return;
        const state = stateFor(panel);
        if (target.matches('.isc-usage-start')) await run(state, true);
        if (target.matches('.isc-usage-resume')) await run(state);
        if (target.matches('.isc-usage-pause')) { state.running = false; showJob(state); }
        if (target.matches('.isc-usage-close')) {
            state.running = false; panel.hidden = true;
            const toggle = panel.closest('.isc-result').querySelector('.isc-usage-toggle'); toggle.setAttribute('aria-expanded', 'false'); toggle.focus();
        }
        if (target.matches('.isc-usage-page')) {
            try { await load(state, target.dataset.page); } catch (error) { panel.querySelector('.isc-usage-progress').textContent = error.message; }
        }
    });
    // Visibility changes keep this document's serial runner alive; unloading ends it.
    window.addEventListener('pagehide', () => { leaving = true; leaveQueue(); searching = false; scans.forEach(state => { state.running = false; showJob(state); }); });
    window.addEventListener('pageshow', () => { leaving = false; showQueue(); });
    showQueue();
    if (tracker?.dataset.auto === '1' && JSON.parse(tracker.dataset.job).status === 'running') {
        const url = new URL(location.href); url.searchParams.delete('isc_run'); history.replaceState(null, '', url);
        search();
    }
})();
