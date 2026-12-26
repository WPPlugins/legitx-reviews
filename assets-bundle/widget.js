(function() {
  let SCRIPT_URL = window.location.origin;
  const scripts = document.getElementsByTagName('script');
  for (let i = 0; i < scripts.length; i++) {
    if (scripts[i].src.includes('widget.js')) {
      SCRIPT_URL = new URL(scripts[i].src).origin;
      break;
    }
  }

  function escapeHtml(value) {
    return String(value ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }

  function first(source, keys, fallback) {
    for (const key of keys) if (source && source[key] !== undefined && source[key] !== null && source[key] !== '') return source[key];
    return fallback;
  }

  function normalizeReview(review) {
    const customerName = text(first(review, ['customerName', 'author', 'name', 'reviewerName'], 'Customer'), 'Customer');
    const productId = first(review, ['productId', 'product_id', 'productID', 'post_id'], review.product && review.product.id);
    const mediaUrls = Array.isArray(review.mediaUrls) ? review.mediaUrls : [];
    const photoUrls = Array.isArray(review.photoUrls) ? review.photoUrls : mediaUrls;
    return { id: first(review, ['id', 'reviewId', 'comment_ID'], ''), productId: productId === undefined || productId === null ? '' : String(productId), customerName, productName: first(review, ['productName', 'product_name'], ''), rating: Math.max(1, Math.min(5, Math.round(Number(first(review, ['rating', 'stars'], 5)) || 5))), title: first(review, ['title', 'reviewTitle'], 'Review'), content: first(review, ['content', 'review', 'body', 'comment_content'], ''), date: first(review, ['date', 'createdAt', 'created_at', 'comment_date'], ''), photoUrls, isVerified: flag(first(review, ['isVerified', 'verified', 'verifiedBuyer'], false), false) };
  }

  function number(value, min, max, fallback) {
    if (value === null || value === undefined || (typeof value === 'string' && !value.trim())) return fallback;
    if (typeof value !== 'number' && typeof value !== 'string') return fallback;
    const result = Number(value);
    return Number.isFinite(result) ? Math.max(min, Math.min(max, Math.round(result))) : fallback;
  }
  function choice(value, choices, fallback) { return choices.includes(value) ? value : fallback; }
  function flag(value, fallback) {
    if ([true, 1, '1', 'yes', 'true', 'on'].includes(value)) return true;
    if ([false, 0, '0', 'no', 'false', 'off'].includes(value)) return false;
    return fallback;
  }
  function text(value, fallback) { return typeof value === 'string' && value.trim() ? value : fallback; }
  function normalizeSettings(settings) {
    const s = settings && typeof settings === 'object' ? settings : {};
    const fonts = { system: 'system-ui', inter: 'Inter', inherit: 'inherit', serif: 'serif' };
    const fontKey = typeof s.fontFamily === 'string' ? s.fontFamily.toLowerCase() : 'system';
    const radius = typeof s.borderRadius === 'string' ? s.borderRadius.replace(/px$/i, '') : s.borderRadius;
    const legacyCount = number(s.reviewsPerPage, 1, 48, 12);
    const legacyColumns = number(s.columns, 0, 6, 3);
    return {
      layoutProfiles: {
        list: {columns: number(s.listColumns, 1, 6, 1), limit: number(s.listReviewsPerPage, 1, 48, legacyCount)},
        grid: {columns: number(s.gridColumns, 0, 6, legacyColumns), limit: number(s.gridReviewsPerPage, 1, 48, legacyCount)},
        carousel: {columns: 1, limit: number(s.carouselReviewLimit, 1, 48, legacyCount), slides: number(s.carouselSlidesVisible, 1, 6, 1), gap: px(s.carouselGap, '24px'), interval: number(s.carouselInterval, 1, 30, 5)},
        photo_gallery: {columns: number(s.galleryColumns, 0, 6, legacyColumns), limit: number(s.galleryPhotoLimit, 1, 48, legacyCount), gap: px(s.galleryGap, '14px'), radius: px(s.galleryRadius, px(radius, '12px'))}
      },
      layout: validLayout(s.layout), columns: number(s.columns, 0, 4, 3), limit: number(s.reviewsPerPage, 1, 48, 12),
      primaryColor: color(s.primaryColor, '#2563eb'), starColor: color(s.starColor, '#f59e0b'),
      backgroundColor: color(s.backgroundColor, '#ffffff'), textColor: color(s.textColor, '#172033'),
      borderColor: color(s.borderColor, '#e2e8f0'), borderRadius: px(radius, '12px'),
      fontFamily: Object.prototype.hasOwnProperty.call(fonts, fontKey) ? fonts[fontKey] : 'system-ui',
      cardStyle: choice(s.cardStyle, ['bordered', 'elevated', 'minimal'], 'bordered'),
      showRatingSummary: flag(s.showRatingSummary, true), showFilters: flag(s.showFilters, true),
      showSearch: flag(s.showSearch, true), showSort: flag(s.showSort, true),
      showVerifiedBadge: flag(s.showVerifiedBadge, true), showReviewerAvatar: flag(s.showReviewerAvatar, true),
      showReviewDate: flag(s.showReviewDate, true), showProductName: flag(s.showProductName, true), showPhotos: flag(s.showPhotos, true),
      imageShape: choice(s.imageShape, ['rounded', 'square', 'circle'], 'rounded'),
      imageSize: choice(s.imageSize, ['small', 'medium', 'large'], 'medium'),
      carouselAutoplay: flag(s.carouselAutoplay, false), showArrows: flag(s.carouselArrows, true), showDots: flag(s.carouselDots, true),
      formTitle: text(s.formTitle, 'Leave a review'), buttonLabel: text(s.formButtonLabel, 'Submit review'),
      formSuccessMessage: text(s.formSuccessMessage, 'Thanks. Your review has been submitted for approval.')
    };
  }

  function px(value, fallback) { const n = number(value, 0, 80, null); return n === null ? fallback : n + 'px'; }
  function validLayout(value) { return choice(value, ['list', 'grid', 'carousel', 'summary', 'photo_gallery', 'rating_breakdown', 'review_form'], 'list'); }
  function color(value, fallback) { return typeof value === 'string' && /^#[0-9a-f]{3}([0-9a-f]{3})?$/i.test(value) ? value : fallback; }

  function getContainerSettings(container, globalSettings) {
    const attr = key => container.getAttribute('data-' + key);
    const layout = validLayout(attr('layout') || globalSettings.layout);
    const profile = globalSettings.layoutProfiles[layout] || globalSettings;
    const borderRadius = px(attr('border-radius') ?? attr('card-border-radius'), globalSettings.borderRadius);
    return {
      ...globalSettings,
      layout,
      productId: number(attr('product-id'), 0, Number.MAX_SAFE_INTEGER, 0),
      limit: number(attr('limit'), 1, 48, profile.limit), explicitLimit: attr('limit') !== null && attr('limit') !== '',
      columns: number(attr('columns'), layout === 'list' ? 1 : 0, 6, profile.columns),
      primaryColor: color(attr('primary-color'), globalSettings.primaryColor), borderRadius,
      imageGap: px(attr('image-gap'), layout === 'photo_gallery' ? profile.gap : '14px'), imageRadius: px(attr('image-border-radius'), layout === 'photo_gallery' ? profile.radius : borderRadius),
      carouselGap: px(attr('carousel-gap') ?? attr('card-gap'), layout === 'carousel' ? profile.gap : '24px'), slidesVisible: number(attr('slides-visible'), 1, 6, profile.slides || 1),
      carouselInterval: number(attr('carousel-interval'), 1, 30, profile.interval || 5), carouselAutoplay: flag(attr('carousel-autoplay'), globalSettings.carouselAutoplay),
      showOverlay: flag(attr('show-overlay'), true), lightbox: flag(attr('lightbox'), true),
      showVerifiedBadge: flag(attr('show-verified-badge') ?? attr('show-verified'), globalSettings.showVerifiedBadge),
      showStars: flag(attr('show-stars'), true), showReviewer: flag(attr('show-reviewer'), true),
      showArrows: flag(attr('show-arrows'), globalSettings.showArrows), showDots: flag(attr('show-dots'), globalSettings.showDots),
      showTotal: flag(attr('show-total'), true), formTitle: text(attr('form-title'), globalSettings.formTitle),
      buttonLabel: text(attr('button-label'), globalSettings.buttonLabel)
    };
  }

  function filterReviews(reviews, settings) {
    return (!settings.productId || settings.productId < 1) ? reviews : reviews.filter(review => String(review.productId) === String(settings.productId));
  }

  function selectReviews(reviews, state) {
    const query = state.search.trim().toLowerCase();
    const filtered = reviews.filter(review => (!state.rating || review.rating === state.rating) &&
      (!query || [review.title, review.content, review.customerName, review.productName].some(field => String(field || '').toLowerCase().includes(query))));
    if (state.sort === 'highest') filtered.sort((a, b) => b.rating - a.rating);
    if (state.sort === 'lowest') filtered.sort((a, b) => a.rating - b.rating);
    if (state.sort === 'recent') filtered.sort((a, b) => (Date.parse(b.date) || 0) - (Date.parse(a.date) || 0));
    return filtered;
  }

  function shortcodeAttributes(raw) { const attrs = {}; const attrRegex = /([a-zA-Z0-9_-]+)="([^"]*)"/g; let match; while ((match = attrRegex.exec(raw)) !== null) attrs[match[1]] = match[2]; return attrs; }
  function layoutFromShortcode(shortcodeName, attrs) { if (shortcodeName === 'legitx_carousel' || shortcodeName === 'legitx_carousel') return 'carousel'; if (shortcodeName === 'legitx_photo_gallery' || shortcodeName === 'legitx_photo_gallery') return 'photo_gallery'; if (shortcodeName === 'legitx_rating_breakdown' || shortcodeName === 'legitx_rating_breakdown') return 'rating_breakdown'; if (shortcodeName === 'legitx_review_form' || shortcodeName === 'legitx_review_form') return 'review_form'; return attrs.layout || ''; }
  function attrNameToDataName(name) { return 'data-' + String(name).replace(/_/g, '-'); }

  function createContainersFromShortcodes(containers) {
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, null, false);
    const nodes = [];
    let node;
    while ((node = walker.nextNode())) {
      const text = node.textContent;
      if (text.includes('[legitx_reviews') || text.includes('[legitx_carousel') || text.includes('[legitx_photo_gallery') || text.includes('[legitx_rating_breakdown') || text.includes('[legitx_review_form') || text.includes('[legitx_reviews') || text.includes('[legitx_carousel') || text.includes('[legitx_photo_gallery') || text.includes('[legitx_rating_breakdown') || text.includes('[legitx_review_form')) nodes.push(node);
    }
    nodes.forEach(textNode => {
      const parent = textNode.parentNode;
      if (!parent || parent.tagName === 'SCRIPT' || parent.tagName === 'STYLE') return;
      const content = textNode.textContent;
      const regex = /\[(legitx_reviews|legitx_carousel|legitx_photo_gallery|legitx_rating_breakdown|legitx_review_form|legitx_reviews|legitx_carousel|legitx_photo_gallery|legitx_rating_breakdown|legitx_review_form)([^\]]*)\]/g;
      const fragment = document.createDocumentFragment();
      let lastIndex = 0, match;
      while ((match = regex.exec(content)) !== null) {
        const preText = content.substring(lastIndex, match.index);
        if (preText) fragment.appendChild(document.createTextNode(preText));
        const attrs = shortcodeAttributes(match[2] || '');
        const div = document.createElement('div');
        div.className = 'legitx-widget-container';
        const layout = layoutFromShortcode(match[1], attrs);
        if (layout) div.setAttribute('data-layout', layout);
        div.setAttribute('data-product-id', attrs.product_id || attrs.productId || '0');
        Object.keys(attrs).forEach(key => { if (key !== 'layout' && key !== 'product_id' && key !== 'productId') div.setAttribute(attrNameToDataName(key), attrs[key]); });
        fragment.appendChild(div); containers.push(div); lastIndex = match.index + match[0].length;
      }
      const postText = content.substring(lastIndex);
      if (postText) fragment.appendChild(document.createTextNode(postText));
      if (lastIndex > 0) parent.replaceChild(fragment, textNode);
    });
  }

  async function fetchJson(path) {
    const wpBase = window.LegitXWP?.rootUrl;
    const url = wpBase ? `${wpBase}legitx/v1/widget/${path}` : `${SCRIPT_URL}/api/widget/${path}`;
    const res = await fetch(url, path === 'settings' ? {cache: 'no-store'} : undefined);
    if (!res.ok) throw new Error(`${path} request failed: ${res.status}`);
    return res.json();
  }

  async function postReviewForm(formData) {
    const wpBase = window.LegitXWP?.rootUrl;
    const url = wpBase ? `${wpBase}legitx/v1/widget/reviews` : `${SCRIPT_URL}/api/widget/reviews`;
    const hasFiles = Array.from(formData.getAll('photos[]')).some(file => file && file.size);
    let options;
    if (hasFiles) {
      options = { method: 'POST', body: formData };
    } else {
      const jsonData = Object.fromEntries(formData.entries());
      options = { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(jsonData) };
    }
    // WordPress cookie authentication needs the REST nonce. Never send it across origins.
    const nonce = window.LegitXWP?.nonce;
    if (wpBase && nonce && new URL(url, window.location.origin).origin === window.location.origin) {
      options.headers = { ...options.headers, 'X-WP-Nonce': nonce };
    }
    // Fetch a fresh intent nonce at submit time; cached public pages may be old.
    if (wpBase && new URL(url, window.location.origin).origin === window.location.origin) {
      const intent = await fetch(`${wpBase}legitx/v1/widget/review-nonce`, {
        cache: 'no-store', headers: nonce ? {'X-WP-Nonce': nonce} : {}
      });
      const data = await intent.json();
      if (!intent.ok || typeof data.nonce !== 'string' || !data.nonce) throw new Error('Reload the review form and try again.');
      options.headers = {...options.headers, 'X-Legitx-Review-Nonce': data.nonce};
    }
    const res = await fetch(url, options);
    const json = await res.json().catch(() => ({}));
    if (!res.ok || json.success === false) throw new Error(json.message || `reviews request failed: ${res.status}`);
    return json;
  }

  function renderWidget(container, reviews, settings) {
    const photoSize = {small: '48px', medium: '68px', large: '100px'}[settings.imageSize];
    const thumbRadius = {rounded: '8px', square: '0px', circle: '50%'}[settings.imageShape];
    const font = settings.fontFamily === 'inherit' ? 'inherit' : settings.fontFamily + ',system-ui,sans-serif';
    const grid = settings.columns > 0 ? 'repeat(' + settings.columns + ', minmax(0, 1fr))' : 'repeat(auto-fit,minmax(min(100%,250px),1fr))';
    const gallery = settings.columns > 0 ? 'repeat(' + settings.columns + ', minmax(0, 1fr))' : 'repeat(auto-fill,minmax(160px,1fr))';
    const slideWidth = settings.slidesVisible > 1 ? 'calc((100% - ' + ((settings.slidesVisible - 1) * parseFloat(settings.carouselGap)) + 'px) / ' + settings.slidesVisible + ')' : 'calc(100% - 16px)';
    const vars = {
      '--wr-primary': settings.primaryColor, '--wr-star': settings.starColor, '--wr-background': settings.backgroundColor,
      '--wr-text': settings.textColor, '--wr-border': settings.borderColor, '--wr-radius': settings.borderRadius,
      '--wr-font': font, '--wr-photo-gap': settings.imageGap, '--wr-photo-radius': settings.imageRadius,
      '--wr-photo-size': photoSize, '--wr-thumb-radius': thumbRadius, '--wr-carousel-gap': settings.carouselGap,
      '--wr-grid-columns': grid, '--wr-list-columns': grid, '--wr-photo-columns': gallery, '--wr-slide-width': slideWidth
    };
    Object.entries(vars).forEach(([key, value]) => container.style.setProperty(key, value));
    const avg = reviews.length ? (reviews.reduce((acc, r) => acc + r.rating, 0) / reviews.length).toFixed(1) : '0.0';
    const base = '<div class="wr-widget wr-layout-' + escapeHtml(settings.layout) + '" data-card-style="' + escapeHtml(settings.cardStyle) + '" data-columns="' + settings.columns + '">';
    if (['list','grid','carousel'].includes(settings.layout)) {
      const items = settings.explicitLimit ? reviews.slice(0, settings.limit) : reviews;
      container.innerHTML = base + renderHeader(avg, reviews.length, settings) + renderDisplayTools(settings) + '<div class="wr-display-results"></div><div class="wr-inline-form" hidden>' + renderReviewForm(settings) + '</div></div>';
      const results = container.querySelector('.wr-display-results');
      if (!results) return;
      const state = { search: '', rating: 0, sort: '', page: 0 };
      const renderResults = () => {
        const matched = selectReviews(items, state);
        const isCarousel = settings.layout === 'carousel';
        const pages = Math.max(1, Math.ceil(matched.length / settings.limit));
        state.page = Math.max(0, Math.min(pages - 1, state.page));
        const firstIndex = isCarousel ? 0 : state.page * settings.limit;
        const page = matched.slice(firstIndex, firstIndex + settings.limit);
        const cards = !page.length ? '<div class="wr-empty">No reviews found for this selection.</div>' :
          isCarousel ? renderCarousel(page, settings) : '<div class="' + (settings.layout === 'grid' ? 'wr-grid' : 'wr-review-list') + '">' +
          page.map(r => settings.layout === 'grid' ? renderGridCard(r, settings) : renderListCard(r, settings)).join('') + '</div>';
        results.innerHTML = cards + (!isCarousel && pages > 1 ? '<div class="wr-display-pagination"><button type="button" data-wr-page="prev"' + (state.page === 0 ? ' disabled' : '') + '>Previous</button><span aria-live="polite">Page ' + (state.page + 1) + ' of ' + pages + '</span><button type="button" data-wr-page="next"' + (state.page + 1 === pages ? ' disabled' : '') + '>Next</button></div>' : '');
        bindCarousel(container, settings);
      };
      const setState = (key, value) => { state[key] = value; state.page = 0; renderResults(); };
      container.querySelector('[data-wr-search]')?.addEventListener('input', e => setState('search', e.target.value));
      container.querySelector('[data-wr-rating]')?.addEventListener('change', e => setState('rating', Number(e.target.value)));
      container.querySelector('[data-wr-sort]')?.addEventListener('change', e => setState('sort', e.target.value));
      results.addEventListener('click', e => { const button = e.target.closest('[data-wr-page]'); if (!button || button.disabled) return; state.page += button.dataset.wrPage === 'next' ? 1 : -1; renderResults(); });
      const reviewButton = container.querySelector('[data-wr-write]');
      const inlineForm = container.querySelector('.wr-inline-form');
      reviewButton?.addEventListener('click', () => { inlineForm.hidden = !inlineForm.hidden; reviewButton.setAttribute('aria-expanded', String(!inlineForm.hidden)); if (!inlineForm.hidden) inlineForm.querySelector('select')?.focus(); });
      renderResults();
      bindReviewForm(container, settings);
      return;
    }
    let contentHtml = '';
    if (settings.layout === 'review_form') contentHtml = renderReviewForm(settings);
    else if (settings.layout === 'photo_gallery') {
      const photoItems = settings.showPhotos ? flattenPhotoReviews(reviews).slice(0, settings.limit) : [];
      contentHtml = photoItems.length ? renderPhotoGallery(photoItems, settings) : '<div class="wr-empty">No photo reviews found for this selection.</div>';
    }
    else if (settings.layout === 'summary') contentHtml = renderSummary(reviews, avg, settings);
    else if (settings.layout === 'rating_breakdown') contentHtml = renderRatingBreakdown(reviews, settings);
    container.innerHTML = base + contentHtml + '</div>';
    bindPhotoGallery(container, settings); bindReviewForm(container, settings);
  }

  function renderHeader(avgRating, count, settings) {
    return '<div class="wr-header"><div><h3 style="margin:0;font-size:18px;font-weight:900;color:inherit">Customer Reviews</h3>' +
      (settings.showRatingSummary ? '<div style="display:flex;align-items:center;gap:8px;margin-top:4px"><div class="wr-stars">' + getStarRating(Math.round(Number(avgRating))) + '</div><strong>' + escapeHtml(avgRating) + '</strong><span class="wr-meta">(' + count + ')</span></div>' : '') +
      '</div><button type="button" class="wr-action" data-wr-write aria-expanded="false">Write review</button></div>';
  }
  function renderDisplayTools(settings) {
    if (!settings.showFilters && !settings.showSearch && !settings.showSort) return '';
    return '<div class="wr-display-tools">' +
      (settings.showFilters ? '<label>Rating<select data-wr-rating><option value="0">All ratings</option>' + [5,4,3,2,1].map(n => '<option value="' + n + '">' + n + ' star' + (n === 1 ? '' : 's') + '</option>').join('') + '</select></label>' : '') +
      (settings.showSearch ? '<label>Search reviews<input type="search" data-wr-search></label>' : '') +
      (settings.showSort ? '<label>Sort reviews<select data-wr-sort><option value="">Default order</option><option value="recent">Most recent</option><option value="highest">Highest rating</option><option value="lowest">Lowest rating</option></select></label>' : '') +
      '</div>';
  }
  function renderSummary(reviews, avgRating, settings) { return `<div class="wr-summary-card"><div class="wr-summary-val">${escapeHtml(avgRating)}</div><div class="wr-stars" style="justify-content:center;font-size:24px;margin:12px 0">${getStarRating(Math.round(Number(avgRating)))}</div>${settings.showTotal ? `<p style="font-size:11px;color:inherit;font-weight:bold;text-transform:uppercase;letter-spacing:1px">Based on ${reviews.length} reviews</p>` : ''}</div>`; }
  function renderRatingBreakdown(reviews, settings) { const total = reviews.length; const counts = { 1:0,2:0,3:0,4:0,5:0 }; reviews.forEach(review => { counts[Math.max(1, Math.min(5, Math.round(Number(review.rating) || 0)))] += 1; }); const rows = [5,4,3,2,1].map(rating => { const count = counts[rating] || 0; const percent = total ? Math.round((count / total) * 100) : 0; return `<div class="wr-breakdown-row"><div class="wr-breakdown-label">${rating} ★</div><div class="wr-breakdown-track" aria-label="${rating} star reviews: ${percent}%"><div class="wr-breakdown-fill" style="width:${percent}%"></div></div><div class="wr-breakdown-meta"><span class="wr-breakdown-count">${count}</span> <span class="wr-breakdown-percent">(${percent}%)</span></div></div>`; }).join(''); return `<div class="wr-breakdown-card"><div class="wr-breakdown-head"><h3 class="wr-breakdown-title">Rating Breakdown</h3>${settings.showTotal ? `<div class="wr-breakdown-total">${total} ${total === 1 ? 'review' : 'reviews'}</div>` : ''}</div><div class="wr-breakdown-list">${rows}</div></div>`; }
  function renderAvatar(review, settings) {
    return settings.showReviewerAvatar ? '<div class="wr-avatar" aria-hidden="true">' + escapeHtml(review.customerName.charAt(0).toUpperCase() || 'C') + '</div>' : '';
  }
  function renderMeta(review, settings) {
    const parts = [];
    if (settings.showProductName && review.productName) parts.push(escapeHtml(review.productName));
    if (settings.showReviewDate && review.date) parts.push(escapeHtml(review.date));
    return parts.length ? '<div class="wr-meta">' + parts.join(' · ') + '</div>' : '';
  }
  function renderGridCard(review, settings) {
    return `<article class="wr-review-card"><div class="wr-stars">${getStarRating(review.rating)}</div><div class="wr-review-title">${escapeHtml(review.title)}</div><p class="wr-content">${escapeHtml(review.content)}</p>${renderPhotos(review,settings)}<div class="wr-customer">${renderAvatar(review,settings)}<div><strong>${escapeHtml(review.customerName)}</strong>${settings.showVerifiedBadge && review.isVerified ? '<br><span class="wr-badge">Verified Buyer</span>' : ''}${renderMeta(review,settings)}</div></div></article>`;
  }
  function renderCarousel(reviews, settings) {
    const carouselId = 'wr-carousel-' + Math.random().toString(36).slice(2);
    return `<div class="wr-carousel" data-legitx-carousel="true">${settings.showArrows || settings.carouselAutoplay ? '<div class="wr-carousel-controls" aria-label="Review carousel controls">' + (settings.carouselAutoplay ? '<button type="button" class="wr-autoplay-toggle" data-wr-autoplay>Pause autoplay</button>' : '') + (settings.showArrows ? '<button class="wr-carousel-btn" type="button" data-wr-carousel-prev="' + carouselId + '" aria-label="Previous reviews">‹</button><button class="wr-carousel-btn" type="button" data-wr-carousel-next="' + carouselId + '" aria-label="Next reviews">›</button>' : '') + '</div>' : ''}<div class="wr-carousel-track" id="${carouselId}" tabindex="0" aria-label="Scrollable customer reviews">${reviews.map(r => '<div class="wr-carousel-slide">' + renderCarouselCard(r, settings) + '</div>').join('')}</div>${settings.showDots ? '<div class="wr-carousel-dots" aria-label="Review carousel pagination">' + reviews.map((r,i) => '<button class="wr-carousel-dot' + (i === 0 ? ' is-active' : '') + '" type="button" data-wr-carousel-dot="' + carouselId + '" data-wr-slide-index="' + i + '" aria-label="Go to review ' + (i+1) + '"></button>').join('') + '</div>' : ''}</div>`;
  }
  function renderCarouselCard(review, settings) {
    return `<article class="wr-carousel-card"><div class="wr-carousel-card-inner">${settings.showStars ? '<div class="wr-stars wr-carousel-stars">' + getStarRating(review.rating) + '</div>' : ''}<blockquote class="wr-carousel-quote">&quot;${escapeHtml(review.title || 'Review')}&quot;</blockquote>${review.content ? '<p class="wr-carousel-content">' + escapeHtml(review.content) + '</p>' : ''}${renderPhotos(review,settings)}${settings.showReviewer ? '<div class="wr-carousel-name">' + renderAvatar(review,settings) + '<span>' + escapeHtml(review.customerName) + '</span>' + (settings.showVerifiedBadge && review.isVerified ? '<span class="wr-carousel-check">✓</span>' : '') + '</div>' : ''}${settings.showVerifiedBadge && review.isVerified ? '<div class="wr-carousel-verified">Verified Shopper</div>' : ''}${renderMeta(review,settings)}</div></article>`;
  }
  function renderListCard(review, settings) {
    return `<article class="wr-review-card"><div class="wr-review-header"><div class="wr-customer">${renderAvatar(review,settings)}<div><strong>${escapeHtml(review.customerName)}</strong> ${settings.showVerifiedBadge && review.isVerified ? '<span class="wr-badge">Verified</span>' : ''}<div class="wr-stars">${getStarRating(review.rating)}</div>${renderMeta(review,settings)}</div></div></div><div class="wr-review-title">${escapeHtml(review.title)}</div><p class="wr-content">${escapeHtml(review.content)}</p>${renderPhotos(review,settings)}</article>`;
  }
  function renderPhotos(review, settings) {
    if (!settings.showPhotos || !review.photoUrls.length) return '';
    return '<div class="wr-photo-preview">' + review.photoUrls.map(url => '<img src="' + escapeHtml(url) + '" loading="lazy" referrerpolicy="no-referrer" alt="Review photo">').join('') + '</div>';
  }
  function flattenPhotoReviews(reviews) { return reviews.flatMap(review => (review.photoUrls || []).filter(Boolean).map(url => ({ ...review, photoUrl: url }))); }
  function renderPhotoGallery(items, settings) { return `<div class="wr-photo-gallery" data-legitx-photo-gallery="true" data-lightbox="${settings.lightbox ? 'yes' : 'no'}">${items.map((item, index) => `<button type="button" class="wr-photo-item" data-wr-photo-index="${index}" data-wr-photo-url="${escapeHtml(item.photoUrl)}" data-wr-photo-name="${escapeHtml(item.customerName)}" data-wr-photo-title="${escapeHtml(item.title)}" data-wr-photo-content="${escapeHtml(item.content)}" data-wr-photo-rating="${escapeHtml(item.rating)}"><img src="${escapeHtml(item.photoUrl)}" alt="Review photo from ${escapeHtml(item.customerName)}" referrerPolicy="no-referrer">${settings.showOverlay ? `<span class="wr-photo-overlay"><span class="wr-photo-name">${escapeHtml(item.customerName)}</span><span class="wr-photo-rating">${getStarRating(item.rating)}</span></span>` : ''}</button>`).join('')}</div>`; }

  function renderReviewForm(settings) {
    return `<div class="wr-review-form-card"><h3 class="wr-review-form-title">${escapeHtml(settings.formTitle)}</h3><form class="wr-review-form" data-legitx-review-form="true"><input type="text" class="wr-honeypot" name="website" tabindex="-1" autocomplete="off"><input type="hidden" name="productId" value="${escapeHtml(settings.productId || 0)}"><label>Rating<select name="rating" required><option value="5">5 stars</option><option value="4">4 stars</option><option value="3">3 stars</option><option value="2">2 stars</option><option value="1">1 star</option></select></label><div class="wr-review-form-row"><label>Name<input type="text" name="customerName" required></label><label>Email<input type="email" name="customerEmail" required></label></div><label>Review title<input type="text" name="title" placeholder="Great product"></label><label>Your review<textarea name="content" required placeholder="Tell us what you liked, what changed, or what others should know."></textarea></label><label>Add photos <span class="wr-form-help">Optional. Upload up to 5 JPG, PNG, WebP, or GIF images. Max 5 MB each.</span><input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple data-legitx-photo-input="true"></label><div class="wr-form-selected-files" data-legitx-selected-files hidden></div><button type="submit">${escapeHtml(settings.buttonLabel)}</button><p class="wr-form-note">Reviews are submitted for approval before they appear publicly.</p><div class="wr-form-message" hidden></div></form></div>`;
  }

  function bindReviewForm(container, settings) {
    const form = container.querySelector('[data-legitx-review-form="true"]');
    if (!form) return;
    const fileInput = form.querySelector('[data-legitx-photo-input="true"]');
    const selectedFiles = form.querySelector('[data-legitx-selected-files]');
    if (fileInput && selectedFiles) {
      fileInput.addEventListener('change', () => {
        const files = Array.from(fileInput.files || []);
        selectedFiles.textContent = files.length ? `${files.length} photo${files.length === 1 ? '' : 's'} selected` : '';
        selectedFiles.hidden = !files.length;
      });
    }
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const message = form.querySelector('.wr-form-message');
      const button = form.querySelector('button[type="submit"]');
      const formData = new FormData(form);
      formData.set('productId', String(settings.productId || 0));
      try {
        button.disabled = true;
        message.hidden = true;
        await postReviewForm(formData);
        form.reset();
        if (form.elements.productId) form.elements.productId.value = String(settings.productId || 0);
        if (selectedFiles) { selectedFiles.textContent = ''; selectedFiles.hidden = true; }
        message.className = 'wr-form-message wr-form-message-success';
        message.textContent = settings.formSuccessMessage;
        message.hidden = false;
      } catch (error) {
        message.className = 'wr-form-message wr-form-message-error';
        message.textContent = error.message || 'Review submission failed. Please try again.';
        message.hidden = false;
      } finally {
        button.disabled = false;
      }
    });
  }

  function bindPhotoGallery(container, settings) { const gallery = container.querySelector('[data-legitx-photo-gallery="true"]'); if (!gallery) return; if (settings.lightbox === false) { const block = event => { if (event.target.closest('.wr-photo-item')) { event.preventDefault(); event.stopPropagation(); } }; gallery.addEventListener('click', block, true); gallery.addEventListener('keydown', event => { if (event.key === 'Enter' || event.key === ' ') block(event); }, true); return; } gallery.addEventListener('click', event => { const item = event.target.closest('.wr-photo-item'); if (!item) return; openPhotoLightbox({ url: item.getAttribute('data-wr-photo-url') || '', name: item.getAttribute('data-wr-photo-name') || 'Customer', title: item.getAttribute('data-wr-photo-title') || 'Review', content: item.getAttribute('data-wr-photo-content') || '', rating: item.getAttribute('data-wr-photo-rating') || '5' }); }); }
  function openPhotoLightbox(data) { closePhotoLightbox(); const overlay = document.createElement('div'); overlay.className = 'wr-photo-lightbox'; overlay.setAttribute('role', 'dialog'); overlay.setAttribute('aria-modal', 'true'); overlay.innerHTML = `<div class="wr-photo-lightbox-card"><button type="button" class="wr-photo-close" aria-label="Close photo review">×</button><div class="wr-photo-lightbox-image"><img src="${escapeHtml(data.url)}" alt="Review photo from ${escapeHtml(data.name)}" referrerPolicy="no-referrer"></div><div class="wr-photo-lightbox-copy"><div class="wr-stars" style="font-size:18px;margin-bottom:12px">${getStarRating(Number(data.rating))}</div><h3 style="margin:0 0 10px;font-size:22px;line-height:1.2;color:#0f172a">${escapeHtml(data.title)}</h3><p style="margin:0 0 18px;color:#475569;line-height:1.6;font-size:14px">${escapeHtml(data.content)}</p><div style="font-size:12px;font-weight:900;text-transform:uppercase;letter-spacing:.08em;color:#0f172a">${escapeHtml(data.name)}</div></div></div>`; overlay.addEventListener('click', event => { if (event.target === overlay || event.target.closest('.wr-photo-close')) closePhotoLightbox(); }); document.body.appendChild(overlay); document.addEventListener('keydown', handlePhotoLightboxKeydown); }
  function closePhotoLightbox() { const existing = document.querySelector('.wr-photo-lightbox'); if (existing) existing.remove(); document.removeEventListener('keydown', handlePhotoLightboxKeydown); }
  function handlePhotoLightboxKeydown(event) { if (event.key === 'Escape') closePhotoLightbox(); }
  const carouselTimers = new WeakMap();
  function bindCarousel(container, settings) {
    if (carouselTimers.has(container)) { window.clearInterval(carouselTimers.get(container)); carouselTimers.delete(container); }
    const carousel = container.querySelector('[data-legitx-carousel="true"]');
    if (!carousel) return;
    const track = carousel.querySelector('.wr-carousel-track');
    if (!track) return;
    const slides = Array.from(track.querySelectorAll('.wr-carousel-slide'));
    const dots = Array.from(carousel.querySelectorAll('.wr-carousel-dot'));
    const toggle = carousel.querySelector('[data-wr-autoplay]');
    const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)');
    let paused = !!reducedMotion?.matches;
    let hovering = false, focused = false;
    const position = index => Math.min(Math.max(0, track.scrollWidth - track.clientWidth), slides[index].offsetLeft - slides[0].offsetLeft);
    const activeIndex = () => slides.reduce((best, _, i) => Math.abs(position(i) - track.scrollLeft) < Math.abs(position(best) - track.scrollLeft) ? i : best, 0);
    const setActive = () => { const index = activeIndex(); dots.forEach((dot,i) => {dot.classList.toggle('is-active', i === index); dot.setAttribute('aria-current', i === index ? 'true' : 'false');}); };
    const move = index => { if (slides.length) track.scrollTo({left: position(Math.max(0, Math.min(slides.length - 1,index))), behavior: reducedMotion?.matches ? 'auto' : 'smooth'}); };
    const step = direction => {
      const current = activeIndex(), max = track.scrollWidth - track.clientWidth;
      if (direction > 0 && track.scrollLeft >= max - 2) move(0);
      else if (direction < 0 && track.scrollLeft <= 2) move(slides.length - 1);
      else move(current + direction);
    };
    track.addEventListener('scroll', () => window.requestAnimationFrame(setActive));
    carousel.addEventListener('click', event => {
      const dot = event.target.closest('[data-wr-carousel-dot]');
      if (dot) move(Number(dot.dataset.wrSlideIndex));
      else if (event.target.closest('[data-wr-carousel-prev]')) step(-1);
      else if (event.target.closest('[data-wr-carousel-next]')) step(1);
    });
    if (settings.carouselAutoplay && slides.length > 1 && toggle) {
      const updateToggle = () => { toggle.textContent = paused ? 'Resume autoplay' : 'Pause autoplay'; };
      updateToggle();
      toggle.addEventListener('click', () => {paused = !paused; updateToggle();});
      carousel.addEventListener('mouseenter', () => {hovering = true;});
      carousel.addEventListener('mouseleave', () => {hovering = false;});
      carousel.addEventListener('focusin', () => {focused = true;});
      carousel.addEventListener('focusout', e => {focused = carousel.contains(e.relatedTarget);});
      const timer = window.setInterval(() => {
        if (!track.isConnected) {window.clearInterval(timer); carouselTimers.delete(container); return;}
        if (!paused && !hovering && !focused && !document.hidden && !reducedMotion?.matches) step(1);
      }, settings.carouselInterval * 1000);
      carouselTimers.set(container,timer);
    } else if (toggle) toggle.hidden = true;
    setActive();
  }
  function getStarRating(count) { const safeCount = Math.max(0, Math.min(5, Math.round(Number(count) || 0))); return '★'.repeat(safeCount) + '☆'.repeat(5 - safeCount); }

  async function initWidget(root) {
    const scope = root && root.querySelectorAll ? root : document;
    const containers = Array.from(scope.querySelectorAll('.legitx-widget-container, #legitx-widget, #legitx-widget'));
    if (scope === document) createContainersFromShortcodes(containers);
    const pendingContainers = containers.filter(container => !container.dataset.legitxRendered);
    if (!pendingContainers.length) return;
    try {
      const [reviews, globalSettings] = await Promise.all([fetchJson('reviews'), fetchJson('settings')]);
      const normalizedReviews = Array.isArray(reviews) ? reviews.map(normalizeReview) : [];
      const normalizedSettings = normalizeSettings(globalSettings);
      pendingContainers.forEach(container => { const settings = getContainerSettings(container, normalizedSettings); container.dataset.legitxRendered = '1'; renderWidget(container, filterReviews(normalizedReviews, settings), settings); });
    } catch (err) {
      console.error('Legitx Reviews widget: Failed to load data', err);
      pendingContainers.forEach(container => { container.innerHTML = '<div style="padding:16px;border:1px solid #fee2e2;background:#fff1f2;color:#991b1b;border-radius:8px;font-size:13px">Legitx reviews could not be loaded.</div>'; });
    }
  }

  window.LegitxReviewsWidgetInit = initWidget;
  window.LegitXWidgetInit = initWidget;
  if (window.jQuery && window.elementorFrontend && window.elementorFrontend.hooks) window.elementorFrontend.hooks.addAction('frontend/element_ready/widget', function($scope) { initWidget($scope && $scope[0] ? $scope[0] : document); });
  if (window.MutationObserver) { const observer = new MutationObserver(mutations => { for (const mutation of mutations) for (const node of mutation.addedNodes) if (node && node.nodeType === 1 && (node.matches?.('.legitx-widget-container') || node.querySelector?.('.legitx-widget-container'))) { initWidget(node.matches?.('.legitx-widget-container') ? node.parentNode || document : node); return; } }); observer.observe(document.documentElement, { childList: true, subtree: true }); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => initWidget(document)); else initWidget(document);
})();
