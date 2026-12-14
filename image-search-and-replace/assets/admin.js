(() => {
    'use strict';
    const root = document.querySelector('.isc-admin');
    if (!root) return;
    const withoutExtension = name => name.replace(/\.(?:jpe?g|png|webp)$/i, '');
    const uploadExtension = file => file ? file.name.slice(withoutExtension(file.name).length).toLowerCase() : '';
    const dimensions = (width, height) => {
        let a = width, b = height;
        while (b) { const remainder = a % b; a = b; b = remainder; }
        return `${width} × ${height} px · Ratio ${width / a}:${height / a}`;
    };
    root.querySelectorAll('.isc-replace-form').forEach(form => {
        const preview = form.querySelector('.isc-new-preview');
        form.querySelector('.isc-current-dimensions').textContent = dimensions(Number(preview.dataset.width), Number(preview.dataset.height));
    });
    const replacementName = form => {
        const file = form.querySelector('[name="isc_file"]').files[0];
        const entered = form.querySelector('[name="isc_filename"]').value.trim();
        return withoutExtension(entered || file.name) + uploadExtension(file);
    };
    const updateMode = form => {
        const rename = form.querySelector('[name="isc_mode"]:checked').value === 'rename';
        const options = form.querySelector('.isc-rename-options');
        options.hidden = !rename;
        options.querySelector('input').disabled = !rename;
    };
    const updateDimensions = form => {
        const preview = form.querySelector('.isc-new-preview');
        const status = form.querySelector('.isc-ratio-status');
        if (preview.hidden || !preview.naturalWidth) return;
        const width = preview.naturalWidth, height = preview.naturalHeight;
        const originalWidth = Number(preview.dataset.width), originalHeight = Number(preview.dataset.height);
        const sameRatio = width * originalHeight === height * originalWidth;
        const crop = form.querySelector('[name="isc_crop"]').checked;
        status.dataset.match = sameRatio ? 'same' : 'different';
        const comparison = sameRatio
            ? `Same aspect ratio. ${width === originalWidth && height === originalHeight ? 'Pixel dimensions also match.' : 'Pixel dimensions differ.'}`
            : `Different aspect ratio: the uploaded image is ${width * originalHeight > height * originalWidth ? 'wider' : 'taller'}.`;
        status.textContent = `${comparison} ${crop
            ? `Cropping selected: replacement will ${sameRatio ? 'scale' : 'center-crop'} to ${originalWidth} × ${originalHeight} px.${sameRatio ? '' : ' Some image content will be cropped.'}`
            : `Replacement keeps ${width} × ${height} px and the full image. No cropping or upscaling.`}`;
        status.hidden = false;
    };
    root.addEventListener('input', event => {
        if (event.target.matches('[name="isc_filename"]')) event.target.dataset.custom = event.target.value ? 'true' : '';
    });
    root.addEventListener('change', event => {
        if (event.target.matches('[name="isc_mode"]')) { updateMode(event.target.form); return; }
        if (event.target.matches('[name="isc_crop"]')) { updateDimensions(event.target.form); return; }
        if (!event.target.matches('[name="isc_file"]')) return;
        const input = event.target;
        const form = input.closest('form');
        const preview = form.querySelector('.isc-new-preview');
        const status = form.querySelector('.isc-file-status');
        const newDimensions = form.querySelector('.isc-new-dimensions');
        const ratioStatus = form.querySelector('.isc-ratio-status');
        const empty = form.querySelector('.isc-preview-empty');
        input.setCustomValidity('');
        preview.onload = null; preview.onerror = null;
        if (preview.dataset.objectUrl) URL.revokeObjectURL(preview.dataset.objectUrl);
        delete preview.dataset.objectUrl;
        preview.hidden = true;
        preview.removeAttribute('src');
        newDimensions.textContent = '';
        ratioStatus.hidden = true; ratioStatus.textContent = ''; delete ratioStatus.dataset.match;
        empty.hidden = false; empty.textContent = 'No file selected';
        const file = input.files[0];
        form.querySelector('.isc-selected-name').textContent = file ? file.name : 'No file selected';
        const filename = form.querySelector('[name="isc_filename"]');
        if (!filename.dataset.custom) filename.value = file ? withoutExtension(file.name) : '';
        const extension = uploadExtension(file);
        form.querySelector('.isc-extension-hint').textContent = extension
            ? `Extension: ${extension} (from the uploaded file).`
            : 'The extension will be added from the uploaded file.';
        updateMode(form);
        status.textContent = file ? file.name : 'No file selected';
        if (!file) return;
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 26214400) {
            empty.textContent = 'Preview unavailable';
            input.setCustomValidity('Choose a JPEG, PNG or static WebP image no larger than 25 MB.');
            input.reportValidity();
            return;
        }
        const url = URL.createObjectURL(file);
        empty.textContent = 'Loading preview…';
        preview.dataset.objectUrl = url;
        preview.onload = () => {
            if (preview.dataset.objectUrl !== url || input.files[0] !== file) return;
            preview.hidden = false;
            empty.hidden = true;
            const width = preview.naturalWidth, height = preview.naturalHeight;
            newDimensions.textContent = dimensions(width, height);
            updateDimensions(form);
            if (preview.naturalWidth * preview.naturalHeight > 24000000) {
                input.setCustomValidity('The image must not exceed 24 megapixels.');
                input.reportValidity();
            }
        };
        preview.onerror = () => {
            if (preview.dataset.objectUrl !== url || input.files[0] !== file) return;
            preview.hidden = true; empty.hidden = false; empty.textContent = 'Preview unavailable';
            newDimensions.textContent = ''; ratioStatus.hidden = true;
            status.textContent = 'Unable to preview this image. Select another file.';
            input.setCustomValidity('Unable to read the image.');
        };
        preview.src = url;
    });
    root.addEventListener('click', async event => {
        const update = event.target.closest('.isc-update');
        if (update) {
            if (update.closest('.isc-result').querySelector('[data-busy="true"]')) return;
            const panel = document.getElementById(update.getAttribute('aria-controls'));
            panel.hidden = !panel.hidden;
            update.setAttribute('aria-expanded', String(!panel.hidden));
        }
        const cancel = event.target.closest('.isc-cancel');
        if (cancel) {
            const panel = cancel.closest('.isc-editor-row');
            const form = cancel.closest('form');
            const input = form.querySelector('[name="isc_file"]');
            form.reset();
            form.querySelector('[name="isc_filename"]').dataset.custom = '';
            input.dispatchEvent(new Event('change', { bubbles: true }));
            panel.dispatchEvent(new CustomEvent('isc-editor-reset', { bubbles: true }));
            panel.hidden = true;
            const toggle = panel.closest('.isc-result').querySelector('.isc-update');
            toggle.setAttribute('aria-expanded', 'false');
            toggle.focus();
        }
        const copy = event.target.closest('.isc-copy');
        if (copy) {
            const row = copy.closest('tr');
            const input = row.querySelector('.isc-url');
            const status = row.querySelector('.isc-copy-status');
            try {
                await navigator.clipboard.writeText(input.value);
                status.textContent = 'URL copied';
                copy.textContent = 'Copied';
                setTimeout(() => { copy.textContent = 'Copy URL'; }, 1800);
            } catch (_) {
                input.focus();
                input.select();
                status.textContent = 'Press Ctrl+C to copy the selected URL.';
            }
        }
    });
    root.addEventListener('submit', event => {
        if (!event.target.matches('.isc-replace-form')) return;
        const form = event.target;
        if (form.hidden || form.dataset.submitting) { event.preventDefault(); return; }
        const rename = form.querySelector('[name="isc_mode"]:checked').value === 'rename';
        let question = rename
            ? `Replace the image and rename it to "${replacementName(form)}"? This updates site references, the media title and URL, and removes old files. A number is added if the name is taken. There is no undo button.`
            : 'Replace the original image and all registered thumbnails with the selected image? The original URLs will stay the same. There is no undo button.';
        const shared = form.querySelector('.isc-shared-images');
        if (shared) question += `\n\n${shared.textContent}`;
        question += form.querySelector('[name="isc_crop"]').checked
            ? '\n\nCropping is enabled: each file will be center-cropped or scaled to its previous dimensions.'
            : '\n\nKeep the uploaded image dimensions and full content. No cropping or upscaling. Page layout and image display settings stay unchanged.';
        if (!window.confirm(question)) {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = 'true';
        const editor = form.closest('.isc-replacement-editor');
        editor.dataset.busy = 'true';
        editor.querySelectorAll('[role=tab]').forEach(tab => { tab.disabled = true; });
        const button = form.querySelector('.isc-submit');
        button.disabled = true;
        button.textContent = 'Processing... Keep this page open.';
        form.querySelector('.isc-cancel').disabled = true;
    });
})();
