/* landing-layout-cleanup */
(function() {
                    document.querySelectorAll('.legitx-product-body form').forEach(function(form) {
                        var textarea = form.querySelector('textarea[name="content"]');
                        if (textarea && textarea.closest('label')) {
                            textarea.closest('label').classList.add('legitx-wide-field');
                        }
                        if (!form.querySelector('.legitx-photo-placeholder')) {
                            var placeholder = document.createElement('div');
                            placeholder.className = 'legitx-photo-placeholder';
                            placeholder.innerHTML = '<span class="legitx-photo-placeholder-title">Photo uploads unavailable</span><span class="legitx-photo-placeholder-text">You can still submit your review without photos.</span>';
                            var button = form.querySelector('button[type="submit"], button[name="legitx_submit_request_review"]');
                            if (button) form.insertBefore(placeholder, button);
                            else form.appendChild(placeholder);
                        }
                    });
                })();

/* landing-photo-uploads */
(function() {
                    document.querySelectorAll('.legitx-product-body form').forEach(function(form) {
                        form.setAttribute('enctype', 'multipart/form-data');
                        var holder = form.querySelector('.legitx-photo-placeholder');
                        if (!holder) {
                            holder = document.createElement('div');
                            holder.className = 'legitx-photo-placeholder';
                            var button = form.querySelector('button[type="submit"], button[name="legitx_submit_request_review"]');
                            if (button) form.insertBefore(holder, button);
                            else form.appendChild(holder);
                        }
                        if (holder.querySelector('input[type="file"]')) return;
                        holder.innerHTML = '<span class="legitx-photo-placeholder-title">Add photos to your review</span><span class="legitx-photo-placeholder-text">Upload up to 5 JPG, PNG, WebP, or GIF images. Each photo must be 5 MB or smaller.</span><label class="legitx-photo-upload-label">Review photos<input class="legitx-photo-upload-input" type="file" name="legitx_review_photos[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple></label><span class="legitx-photo-upload-help">Photos are optional, but they make reviews more helpful for future customers.</span><div class="legitx-photo-upload-preview" aria-live="polite"></div>';
                        var input = holder.querySelector('input[type="file"]');
                        var preview = holder.querySelector('.legitx-photo-upload-preview');
                        if (input && preview) {
                            input.addEventListener('change', function() {
                                preview.innerHTML = '';
                                Array.prototype.slice.call(input.files || [], 0, 5).forEach(function(file) {
                                    if (!file.type || file.type.indexOf('image/') !== 0) return;
                                    var img = document.createElement('img');
                                    img.alt = '';
                                    img.src = URL.createObjectURL(file);
                                    img.onload = function() { URL.revokeObjectURL(img.src); };
                                    preview.appendChild(img);
                                });
                            });
                        }
                    });
                })();

/* multi-product-polish */
(function() {
                    var card = document.querySelector('.legitx-request-card');
                    if (!card) return;
                    var items = Array.prototype.slice.call(card.querySelectorAll('.legitx-product-review'));
                    if (!items.length) return;

                    if (items.length > 1) {
                        card.classList.add('legitx-has-multiple-products');
                    }

                    var existingProgress = card.querySelector('.legitx-request-progress');
                    if (!existingProgress) {
                        var progress = document.createElement('div');
                        progress.className = 'legitx-request-progress';
                        progress.innerHTML = items.length === 1
                            ? '<strong>One product is ready for review.</strong> Submit the form below to complete this request.'
                            : '<strong>' + items.length + ' products are ready for review.</strong> Please submit one review per product. After each submission, the page will update to show what is still pending.';
                        var muted = card.querySelector('.legitx-muted');
                        if (muted && muted.parentNode) muted.parentNode.insertBefore(progress, muted.nextSibling);
                        else card.insertBefore(progress, card.firstChild);
                    }

                    items.forEach(function(item, index) {
                        if (!item.querySelector('.legitx-product-badge')) {
                            var badge = document.createElement('div');
                            badge.className = 'legitx-product-badge';
                            badge.textContent = items.length === 1 ? 'Product review' : 'Product ' + (index + 1) + ' of ' + items.length;
                            var body = item.querySelector('.legitx-product-body') || item;
                            body.insertBefore(badge, body.firstChild);
                        }
                        if (!item.querySelector('.legitx-product-helper')) {
                            var helper = document.createElement('span');
                            helper.className = 'legitx-product-helper';
                            helper.textContent = 'This review will be tied to this product and marked as a verified customer review.';
                            var h2 = item.querySelector('h2');
                            if (h2 && h2.parentNode) h2.parentNode.insertBefore(helper, h2.nextSibling);
                        }
                    });
                })();

/* completion-ux-admin-email */
(function() {
                    var summary = window.LegitxRequestSummary;
                    var card = document.querySelector('.legitx-request-card');
                    if (!card || !summary) return;
                    var progress = card.querySelector('.legitx-request-progress');
                    if (!progress) {
                        progress = document.createElement('div');
                        progress.className = 'legitx-request-progress';
                        var muted = card.querySelector('.legitx-muted');
                        if (muted && muted.parentNode) muted.parentNode.insertBefore(progress, muted.nextSibling);
                        else card.insertBefore(progress, card.firstChild);
                    }
                    progress.classList.remove('legitx-progress-complete', 'legitx-progress-partial');
                    var total = Number(summary.total || 0);
                    var completed = Number(summary.completed || 0);
                    var pending = Number(summary.pending || 0);
                    if (total > 0 && pending === 0) {
                        progress.remove();
                    } else if (completed > 0 && pending > 0) {
                        progress.classList.add('legitx-progress-partial');
                        progress.innerHTML = '<strong>' + completed + ' of ' + total + ' product reviews submitted.</strong><div class="legitx-request-next-step">' + pending + ' product' + (pending === 1 ? ' still needs' : 's still need') + ' a review. Complete the remaining form' + (pending === 1 ? '' : 's') + ' below when you are ready.</div>';
                    }
                })();
