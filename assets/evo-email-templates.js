(function () {
    var logoInput = document.getElementById('legitx_logo_url');
    var logoPreviewWell = document.getElementById('legitx-logo-preview');
    var logoEmpty = document.getElementById('legitx-logo-empty');
    var removeBtn = document.getElementById('legitx-logo-remove-btn');
    var uploadBtn = document.getElementById('legitx-logo-upload-btn');
    var frame;
    var copy = window.LegitxEmailTemplatePreview || {};
    var status = document.getElementById('legitx-logo-status');
    if (!logoInput || !uploadBtn || !logoPreviewWell || !logoEmpty || !removeBtn) return;
    function showStatus(message) {
        if (!status) return;
        status.textContent = message || '';
        status.hidden = !message;
    }

    if (uploadBtn) {
        uploadBtn.addEventListener('click', function (e) {
            e.preventDefault();
            if (!window.wp || typeof window.wp.media !== 'function') { showStatus(copy.unavailable); return; }
            showStatus('');
            if (frame) { frame.open(); return; }
            frame = window.wp.media({ title: copy.chooseTitle, button: { text: copy.chooseButton }, library: { type: 'image' }, multiple: false });
            frame.on('select', function () {
                var selected = frame.state().get('selection').first();
                var attachment = selected && selected.toJSON();
                if (!attachment || attachment.type !== 'image' || !attachment.url) { showStatus(copy.invalid); return; }
                showStatus('');
                logoInput.value = attachment.url;
                logoPreviewWell.src = attachment.url;
                logoPreviewWell.style.display = '';
                logoEmpty.style.display = 'none';
                removeBtn.style.display = '';
                syncPreview();
            });
            frame.open();
        });
    }
    if (removeBtn) {
        removeBtn.addEventListener('click', function (e) {
            e.preventDefault();
            showStatus('');
            logoInput.value = '';
            logoPreviewWell.style.display = 'none';
            logoEmpty.style.display = '';
            removeBtn.style.display = 'none';
            syncPreview();
        });
    }

    var colorInput = document.getElementById('legitx_accent_color');
    var colorLabel = document.getElementById('legitx-accent-color-label');
    var styleRadios = document.querySelectorAll('.legitx-header-style-radio');
    var subheaderInput = document.getElementById('legitx_subheader');
    var subjectInput = document.getElementById('legitx_initial_subject');
    var introInput = document.getElementById('legitx_initial_intro');

    var previewHeader = document.getElementById('legitx-preview-header');
    var previewLogo = document.getElementById('legitx-preview-logo');
    var previewSubheader = document.getElementById('legitx-preview-subheader');
    var previewSubject = document.getElementById('legitx-preview-subject');
    var previewIntro = document.getElementById('legitx-preview-intro');
    var previewButton = document.getElementById('legitx-preview-button');
    if (!colorInput || !subheaderInput || !subjectInput || !introInput || !previewHeader || !previewLogo || !previewSubheader || !previewSubject || !previewIntro || !previewButton) return;

    function currentHeaderStyle() {
        for (var i = 0; i < styleRadios.length; i++) if (styleRadios[i].checked) return styleRadios[i].value;
        return 'solid';
    }

    function syncPreview() {
        var color = colorInput.value || '#2563eb';
        var style = currentHeaderStyle();
        if (colorLabel) colorLabel.textContent = color;

        Array.prototype.forEach.call(document.querySelectorAll('.legitx-header-style-radio'), function (radio) {
            radio.closest('label').style.borderColor = radio.checked ? '#2563eb' : '#c3c4c7';
        });

        if (style === 'gradient') {
            previewHeader.style.background = 'linear-gradient(135deg,' + color + ',#111827)';
            previewSubheader.style.color = 'rgba(255,255,255,.75)';
        } else {
            previewHeader.style.background = '#f8fafc';
            previewSubheader.style.color = '#64748b';
        }

        if (logoInput.value) { previewLogo.src = logoInput.value; previewLogo.style.display = ''; }
        else { previewLogo.style.display = 'none'; }

        previewSubheader.textContent = subheaderInput.value;
        previewSubject.textContent = (subjectInput.value || '').replace('{{store_name}}', copy.storeName || 'Your Store').replace('{{customer_name}}', 'Jamie').replace('{{order_number}}', '1024');
        previewIntro.textContent = (introInput.value || '').replace(/\{\{store_name\}\}/g, copy.storeName || 'Your Store').replace(/\{\{customer_name\}\}/g, 'Jamie');
        previewButton.style.background = color;
    }

    [colorInput, subheaderInput, subjectInput, introInput].forEach(function (el) {
        if (el) el.addEventListener('input', syncPreview);
    });
    styleRadios.forEach(function (radio) { radio.addEventListener('change', syncPreview); });

    syncPreview();
})();
