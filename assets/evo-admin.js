(() => {
  const shell = document.querySelector('.legitx-evo-shell');
  if (!shell) return;
  const nav = shell.querySelector('.legitx-evo-nav');
  const toggle = shell.querySelector('.legitx-evo-mobile-toggle');
  if (toggle && nav) {
    toggle.addEventListener('click', () => {
      const open = nav.classList.toggle('is-open');
      toggle.setAttribute('aria-expanded', String(open));
      toggle.setAttribute('aria-label', open ? 'Close LegitX navigation' : 'Open LegitX navigation');
    });
    nav.addEventListener('click', event => {
      if (event.target.closest('a') && window.matchMedia('(max-width: 782px)').matches) {
        nav.classList.remove('is-open');
        toggle.setAttribute('aria-expanded', 'false');
      }
    });
  }
  document.querySelectorAll('.legitx-toggle input').forEach(input => {
    const label = input.closest('label');
    if (label && !label.getAttribute('aria-label')) {
      const row = label.closest('.flex');
      const text = row ? row.querySelector('.text-xs') : null;
      if (text) label.setAttribute('aria-label', text.textContent.trim());
    }
  });
  // Filter the rows already loaded into the view. Keep the count and empty
  // state in sync without caching, exposing, or changing any customer data.
  const setupFilter = (kind, tableId) => {
    const input = document.getElementById(`legitx-${kind}-filter`);
    const table = document.getElementById(tableId);
    const summary = document.getElementById(`legitx-${kind}-filter-count`);
    const empty = document.getElementById(`legitx-${kind}-filter-empty`);
    if (!input || !table || !summary || !empty) return;
    const count = summary.querySelector('[data-legitx-visible-count]');
    if (!count) return;
    const rows = Array.from(table.querySelectorAll('tbody tr[data-legitx-filter]'));
    const update = () => {
      const query = input.value.trim().toLocaleLowerCase();
      let visible = 0;
      rows.forEach(row => {
        const matches = (row.getAttribute('data-legitx-filter') || '').toLocaleLowerCase().includes(query);
        row.hidden = !matches;
        if (matches) visible++;
      });
      count.textContent = String(visible);
      empty.hidden = visible !== 0;
    };
    input.addEventListener('input', update);
    update();
  };
  setupFilter('review', 'legitx-reviews-table');
  setupFilter('request', 'legitx-requests-table');
  const editor = document.querySelector('[data-legitx-display-editor]');
  if (editor) {
    const preview = editor.querySelector('.legitx-widget-preview');
    const stage = editor.querySelector('.legitx-display-stage');
    const track = preview?.querySelector('[data-preview-cards]');
    const controls = preview?.querySelector('[data-carousel-controls]');
    const dots = preview?.querySelector('[data-carousel-dots]');
    const previous = controls?.querySelector('[data-carousel-prev]');
    const next = controls?.querySelector('[data-carousel-next]');
    const pause = controls?.querySelector('[data-carousel-pause]');
    const originals = track ? Array.from(track.children) : [];
    // Sample cards only: no customer records, REST calls, or live email.
    if (track && originals.length) {
      for (let i = originals.length; i < 48; i++) {
        const card = originals[i % originals.length].cloneNode(true);
        card.hidden = true;
        track.appendChild(card);
      }
    }
    const cards = track ? Array.from(track.children) : [];
    const motion = window.matchMedia?.('(prefers-reduced-motion: reduce)');
    let timer = null, paused = false, hovered = false, focused = false;
    let carousel = false, count = 2, shown = 1, index = 0, dotCount = 0;
    const number = (key, min, max, fallback) => {
      const input = editor.querySelector('[data-profile-value="' + key + '"]');
      const n = input && input.value !== '' ? Number(input.value) : NaN;
      return Number.isFinite(n) ? Math.max(min, Math.min(max, Math.trunc(n))) : fallback;
    };
    const checked = key => !!editor.querySelector('[data-preview-key="' + key + '"]')?.checked;
    const canMove = () => carousel && count > shown;
    const maxIndex = () => Math.max(0, count - shown);
    const position = i => Math.min(Math.max(0, track.scrollWidth - track.clientWidth), Math.abs(cards[i].offsetLeft - cards[0].offsetLeft));
    const updateActive = () => {
      if (!carousel || !track || !count) return;
      const scroll = Math.abs(track.scrollLeft);
      index = Array.from({length:maxIndex() + 1}, (_, i) => i).reduce((best, i) =>
        Math.abs(position(i) - scroll) < Math.abs(position(best) - scroll) ? i : best, 0);
      Array.from(dots?.children || []).forEach((dot, i) => {
        dot.classList.toggle('is-active', i === index);
        if (i === index) dot.setAttribute('aria-current', 'true');
        else dot.removeAttribute('aria-current');
      });
    };
    const move = (i, immediate = false) => {
      if (!carousel || !track || !count) return;
      index = Math.max(0, Math.min(maxIndex(), i));
      // Scroll within the preview only; never page-jump or interact with live content.
      const sign = getComputedStyle(track).direction === 'rtl' ? -1 : 1;
      track.scrollTo({left: sign * position(index), behavior: immediate || motion?.matches ? 'instant' : 'smooth'});
    };
    const step = direction => {
      updateActive();
      move((index + direction + maxIndex() + 1) % (maxIndex() + 1));
    };
    const syncPause = () => {
      if (!pause) return;
      pause.textContent = paused || motion?.matches ? 'Resume autoplay' : 'Pause autoplay';
      pause.disabled = !!motion?.matches;
      pause.setAttribute('aria-label', motion?.matches ? 'Autoplay disabled by reduced motion preference' : pause.textContent);
    };
    const stop = () => {
      if (timer !== null) window.clearInterval(timer);
      timer = null;
    };
    const syncTimer = () => {
      stop();
      syncPause();
      if (!canMove() || !checked('carouselAutoplay') || paused || motion?.matches) return;
      timer = window.setInterval(() => {
        if (!track.isConnected) { stop(); return; }
        if (!document.hidden && !hovered && !focused && !motion?.matches) step(1);
      }, number('carouselInterval',1,30,5) * 1000);
    };
    const updateCarousel = layout => {
      if (!track || !controls || !dots || !previous || !next || !pause || !cards.length) return;
      const wasCarousel = carousel;
      carousel = layout === 'carousel';
      if (!carousel) {
        stop();
        controls.hidden = true;
        dots.hidden = true;
        cards.forEach((card, i) => { card.hidden = i >= 2; });
        track.removeAttribute('tabindex');
        track.scrollLeft = 0;
        index = 0;
        return;
      }
      if (!wasCarousel) { index = 0; paused = false; }
      const previousCount = count;
      count = Math.min(cards.length, number('carouselReviewLimit',1,48,12));
      const configured = number('carouselSlidesVisible',1,6,1);
      shown = Math.min(count, stage.classList.contains('is-mobile') ? 1 : configured);
      const gap = number('carouselGap',0,48,24);
      preview.style.setProperty('--lx-carousel-gap', gap + 'px');
      preview.style.setProperty('--lx-carousel-basis', 'calc((100% - ' + ((shown - 1) * gap) + 'px) / ' + shown + ')');
      cards.forEach((card, i) => { card.hidden = i >= count; });
      track.setAttribute('tabindex', '0');
      const arrows = checked('carouselArrows') && canMove();
      const autoplay = checked('carouselAutoplay') && canMove();
      controls.hidden = !arrows && !autoplay;
      previous.hidden = next.hidden = !arrows;
      pause.hidden = !autoplay;
      dots.hidden = !checked('carouselDots') || !canMove();
      const desiredDots = maxIndex() + 1;
      if (desiredDots !== dotCount || previousCount !== count) {
        // Keep the active dot buttons when settings outside pagination change.
        dots.replaceChildren();
        for (let i = 0; i < desiredDots; i++) {
          const dot = document.createElement('button');
          dot.type = 'button';
          dot.setAttribute('aria-label', 'Go to sample review ' + (i + 1));
          dot.dataset.sampleIndex = String(i);
          dot.addEventListener('click', () => move(i));
          dots.appendChild(dot);
        }
        dotCount = desiredDots;
      }
      move(index, true);
      updateActive();
      syncTimer();
    };
    previous?.addEventListener('click', () => step(-1));
    next?.addEventListener('click', () => step(1));
    pause?.addEventListener('click', () => { paused = !paused; syncTimer(); });
    track?.addEventListener('scroll', updateActive);
    track?.addEventListener('keydown', event => {
      if (!carousel || event.target !== track || !['ArrowLeft','ArrowRight'].includes(event.key)) return;
      event.preventDefault();
      const rtl = getComputedStyle(track).direction === 'rtl';
      step((event.key === 'ArrowRight') !== rtl ? 1 : -1);
    });
    preview?.addEventListener('mouseenter', () => { hovered = true; });
    preview?.addEventListener('mouseleave', () => { hovered = false; });
    preview?.addEventListener('focusin', () => { focused = true; });
    preview?.addEventListener('focusout', event => { focused = preview.contains(event.relatedTarget); });
    motion?.addEventListener?.('change', syncTimer);
    window.addEventListener('pagehide', stop);
    window.addEventListener('pageshow', syncTimer);
    const cssVars = { primaryColor: '--lx-primary', starColor: '--lx-star', backgroundColor: '--lx-bg', textColor: '--lx-text', borderColor: '--lx-border' };
    const updatePreview = input => {
      const key = input.dataset.previewKey;
      if (!key || !preview) return;
      const value = input.type === 'checkbox' ? input.checked : input.value;
      if (cssVars[key]) preview.style.setProperty(cssVars[key], value);
      if (key === 'borderRadius') {
        preview.style.setProperty('--lx-radius', `${value}px`);
        const output = editor.querySelector('[data-radius-output]');
        if (output) output.textContent = value;
      }
      if (key === 'layout' && !editor.querySelector('[data-layout-profile]')) preview.dataset.layout = value;
      if (key === 'imageShape') preview.querySelectorAll('.legitx-preview-photo').forEach(el => { el.style.borderRadius = {rounded:'8px',square:'0',circle:'50%'}[value] || '8px'; });
      if (key === 'imageSize') preview.querySelectorAll('.legitx-preview-photo').forEach(el => { const size = {small:'48px',medium:'68px',large:'100px'}[value] || '68px'; el.style.width = size; el.style.height = size; });
      if (key === 'cardStyle') {
        preview.classList.remove('card-bordered', 'card-elevated', 'card-minimal');
        preview.classList.add(`card-${value}`);
      }
      if (key === 'fontFamily') {
        preview.classList.remove('font-system', 'font-inter', 'font-inherit', 'font-serif');
        preview.classList.add(`font-${value}`);
      }
      const visibility = { showRatingSummary: '.legitx-widget-summary > div', showFilters: '[data-preview-rating]', showSearch: '.legitx-widget-tools input', showSort: '[data-preview-sort]', showReviewerAvatar: '.legitx-preview-avatar', showVerifiedBadge: '.legitx-preview-verified', showReviewDate: '.legitx-preview-date', showProductName: '.legitx-preview-product', showPhotos: '.legitx-preview-photo' };
      if (visibility[key]) preview.querySelectorAll(visibility[key]).forEach(el => { el.hidden = !value; el.style.display = value ? '' : 'none'; });
    };
    editor.querySelectorAll('[data-preview-key]').forEach(input => {
      input.addEventListener('input', () => updatePreview(input));
      input.addEventListener('change', () => updatePreview(input));
      updatePreview(input);
    });
    const profileSelect = editor.querySelector('[data-layout-profile]');
    const updateProfile = () => {
      if (!profileSelect || !preview) return;
      const layout = profileSelect.value;
      preview.dataset.layout = layout;
      editor.querySelectorAll('[data-layout-panel]').forEach(panel => { panel.hidden = panel.dataset.layoutPanel !== layout; });
      const values = key => Number(editor.querySelector('[data-profile-value="' + key + '"]')?.value);
      const columnKey = {list:'listColumns',grid:'gridColumns',carousel:'carouselSlidesVisible',photo_gallery:'galleryColumns'}[layout];
      const columns = Math.max(1, Math.min(6, values(columnKey) || 3));
      preview.style.setProperty('--lx-preview-columns', String(columns));
      preview.style.setProperty('--lx-gallery-gap', (values('galleryGap') || 0) + 'px');
      preview.style.setProperty('--lx-gallery-radius', (values('galleryRadius') || 0) + 'px');
      updateCarousel(layout);
      const gallery = preview.querySelector('.legitx-preview-gallery');
      if (gallery) {
        gallery.hidden = layout !== 'photo_gallery';
        Array.from(gallery.children).forEach((tile, i) => { tile.hidden = i >= values('galleryPhotoLimit'); });
      }
    };
    profileSelect?.addEventListener('change', updateProfile);
    editor.querySelectorAll('[data-profile-value]').forEach(input => input.addEventListener('input', updateProfile));
    editor.querySelectorAll('[data-preview-key^=carousel]').forEach(input => input.addEventListener('change', updateProfile));
    updateProfile();
    editor.addEventListener('invalid', event => {
      const panel = event.target.closest('[data-layout-panel]');
      if (panel && profileSelect) { profileSelect.value = panel.dataset.layoutPanel; updateProfile(); }
    }, true);
    editor.querySelectorAll('[data-preview-device]').forEach(button => button.addEventListener('click', () => {
      editor.querySelectorAll('[data-preview-device]').forEach(item => item.classList.remove('is-active'));
      button.classList.add('is-active');
      stage.classList.remove('is-tablet', 'is-mobile');
      if (button.dataset.previewDevice !== 'desktop') stage.classList.add(`is-${button.dataset.previewDevice}`);
      updateProfile();
    }));
    editor.querySelectorAll('[data-copy-shortcode]').forEach(button => button.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(button.dataset.copyShortcode);
        const old = button.textContent;
        button.textContent = 'Copied';
        window.setTimeout(() => { button.textContent = old; }, 1400);
      } catch (error) {
        window.prompt('Copy shortcode:', button.dataset.copyShortcode);
      }
    }));
    const reset = editor.querySelector('[data-confirm-reset]');
    if (reset) reset.addEventListener('click', event => {
      if (!window.confirm('Reset all display settings to the LegitX defaults?')) event.preventDefault();
    });
  }

})();