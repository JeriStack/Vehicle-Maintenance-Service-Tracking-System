/**
 * assets/js/notifications.js
 * Vehicle Maintenance Service Tracking System - Real-time WebSocket Client
 *
 * Features:
 * - Signed-token RFC 6455 WebSocket connection with exponential backoff & tab visibility recovery
 * - Live connection indicator badge in navbar (Live WS vs Fallback Sync)
 * - Floating Bootstrap 5 Toast alerts with deep-links & Web Audio API chime
 * - Instant in-place live progress tracking on customer/track.php (stepper, progress bar, timeline)
 * - Safe, zero-flicker soft DOM reload for Admin, Owner, and Customer dashboards & queues
 * - Dual-layer HTTP fallback sync when WebSocket server is stopped
 */

(function () {
    'use strict';

    const config = window.VMS_CONFIG || {};
    if (!config.userId) {
        return; // Guest or auth screens
    }

    let socket = null;
    let isConnected = false;
    let reconnectAttempts = 0;
    let reconnectTimeout = null;
    let keepaliveInterval = null;
    let fallbackPollInterval = null;
    let softRefreshTimer = null;
    let isRefreshing = false;
    let lastKnownUnreadCount = null;
    let lastKnownBookingVersion = null;
    const knownNotificationIds = new Set();

    // Resolve WebSocket host cleanly for localhost (IPv4 127.0.0.1) and LAN IPs
    const pageHost = window.location.hostname || '127.0.0.1';
    const isLocalPage = (pageHost === 'localhost' || pageHost === '127.0.0.1' || pageHost === '::1');
    const configuredHost = (config.wsHost || '').trim();
    const WS_HOST = isLocalPage
        ? ((configuredHost === '' || configuredHost === 'localhost') ? '127.0.0.1' : configuredHost)
        : pageHost;
    const WS_PORT = config.wsPort || 8080;
    const WS_TOKEN = config.wsToken || '';
    const PROTOCOL = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
    const WS_URL = WS_TOKEN
        ? `${PROTOCOL}//${WS_HOST}:${WS_PORT}/?token=${encodeURIComponent(WS_TOKEN)}`
        : `${PROTOCOL}//${WS_HOST}:${WS_PORT}/`;
    const BASE_URL = config.baseUrl || '/';
    const FALLBACK_INTERVAL = config.wsFallbackPoll || 15000;

    const PROGRESS_STAGES = [
        'Pending',
        'Confirmed',
        'Checked In',
        'In Progress',
        'Quality Check',
        'Ready for Pickup',
        'Completed'
    ];

    const STAGE_BADGES = {
        'Pending': 'bg-secondary',
        'Confirmed': 'bg-info text-dark',
        'Checked In': 'bg-primary',
        'In Progress': 'bg-warning text-dark',
        'Quality Check': 'bg-primary',
        'Ready for Pickup': 'bg-success',
        'Completed': 'bg-success',
        'Cancelled': 'bg-danger'
    };

    const STAGE_ICONS = {
        'Pending': 'bi-clock-history',
        'Confirmed': 'bi-calendar-check',
        'Checked In': 'bi-box-arrow-in-right',
        'In Progress': 'bi-wrench-adjustable',
        'Quality Check': 'bi-shield-check',
        'Ready for Pickup': 'bi-bell-fill',
        'Completed': 'bi-check-circle-fill',
        'Cancelled': 'bi-x-circle-fill'
    };

    /**
     * Determine whether the current page should live-reload on domain events.
     */
    function getLivePageKind() {
        const path = window.location.pathname.toLowerCase();
        if (path.includes('/customer/track')) return 'track';
        if (path.includes('/customer/dashboard') || path.includes('/customer/bookings')) return 'customer_bookings';
        if (path.includes('/bookings/')) return 'owner_bookings';
        if (path.includes('/transactions/')) return 'transactions';
        if (path.includes('/admin/dashboard') || path.includes('/admin/bookings')) return 'admin_dashboard';
        if (path.includes('/dashboard/')) return 'owner_dashboard';
        if (path.includes('/notifications/')) return 'notifications';
        return 'other';
    }

    /**
     * Check if the user is actively typing in a form field or has an open modal.
     */
    function isUserInteractingWithForm() {
        if (document.querySelector('.modal.show')) {
            return true;
        }
        const active = document.activeElement;
        if (!active) return false;
        const tag = active.tagName;
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') {
            // Ignore the auto-refresh switch or read-only search fields with empty value
            if (active.id === 'autoRefreshToggle') return false;
            return true;
        }
        return false;
    }

    /**
     * Update navbar WebSocket live status pill.
     */
    function updateConnectionIndicator(state) {
        const indicator = document.getElementById('wsStatusIndicator');
        const dot = document.getElementById('wsStatusDot');
        const label = document.getElementById('wsStatusLabel');
        if (!indicator || !dot || !label) return;

        if (state === 'live') {
            dot.className = 'vms-ws-dot vms-ws-dot-live';
            label.textContent = 'Live';
            indicator.title = 'Real-time WebSocket connected';
            indicator.setAttribute('aria-label', 'Real-time WebSocket connected');
        } else if (state === 'connecting') {
            dot.className = 'vms-ws-dot vms-ws-dot-sync';
            label.textContent = 'Connecting';
            indicator.title = 'Connecting to real-time WebSocket server...';
            indicator.setAttribute('aria-label', 'Connecting to real-time server');
        } else {
            dot.className = 'vms-ws-dot vms-ws-dot-sync';
            label.textContent = 'Sync';
            indicator.title = 'Auto-sync fallback active (start WebSocket server for instant push)';
            indicator.setAttribute('aria-label', 'Auto-sync fallback active');
        }
    }

    /**
     * Synthesize a gentle notification chime using Web Audio API.
     */
    function playNotificationChime() {
        try {
            const AudioContext = window.AudioContext || window.webkitAudioContext;
            if (!AudioContext) return;
            const ctx = new AudioContext();

            const osc1 = ctx.createOscillator();
            const gain1 = ctx.createGain();
            osc1.type = 'sine';
            osc1.frequency.setValueAtTime(587.33, ctx.currentTime);
            gain1.gain.setValueAtTime(0.08, ctx.currentTime);
            gain1.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.25);
            osc1.connect(gain1);
            gain1.connect(ctx.destination);
            osc1.start(ctx.currentTime);
            osc1.stop(ctx.currentTime + 0.25);

            const osc2 = ctx.createOscillator();
            const gain2 = ctx.createGain();
            osc2.type = 'sine';
            osc2.frequency.setValueAtTime(880.00, ctx.currentTime + 0.1);
            gain2.gain.setValueAtTime(0.12, ctx.currentTime + 0.1);
            gain2.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.45);
            osc2.connect(gain2);
            gain2.connect(ctx.destination);
            osc2.start(ctx.currentTime + 0.1);
            osc2.stop(ctx.currentTime + 0.45);
        } catch (e) {
            // Audio policy may require user interaction first
        }
    }

    /**
     * Pick icon HTML and badge class for notification type.
     */
    function getNotificationStyle(typeRaw) {
        const type = String(typeRaw || 'REMINDER').toUpperCase();
        switch (type) {
            case 'OVERDUE':
                return { icon: '<i class="bi bi-exclamation-triangle-fill text-danger me-2"></i>', badge: 'bg-danger', label: 'OVERDUE' };
            case 'DUE':
                return { icon: '<i class="bi bi-clock-fill text-warning me-2"></i>', badge: 'bg-warning text-dark', label: 'DUE' };
            case 'BOOKING':
                return { icon: '<i class="bi bi-calendar-plus-fill text-primary me-2"></i>', badge: 'bg-primary', label: 'NEW BOOKING' };
            case 'BOOKING_UPDATE':
                return { icon: '<i class="bi bi-broadcast text-primary me-2"></i>', badge: 'bg-info text-dark', label: 'LIVE UPDATE' };
            case 'BOOKING_CANCELLED':
                return { icon: '<i class="bi bi-x-circle-fill text-danger me-2"></i>', badge: 'bg-danger', label: 'CANCELLED' };
            case 'INVOICE':
                return { icon: '<i class="bi bi-receipt-cutoff text-success me-2"></i>', badge: 'bg-success', label: 'INVOICE' };
            case 'PAYMENT':
                return { icon: '<i class="bi bi-cash-coin text-success me-2"></i>', badge: 'bg-success', label: 'PAYMENT' };
            case 'REMINDER':
                return { icon: '<i class="bi bi-bell-fill text-primary me-2"></i>', badge: 'bg-primary', label: 'REMINDER' };
            default:
                return { icon: '<i class="bi bi-info-circle-fill text-info me-2"></i>', badge: 'bg-info text-dark', label: type };
        }
    }

    /**
     * Resolve safe relative destination link for a notification toast.
     */
    function resolveTargetUrl(notification) {
        const raw = typeof notification.target_url === 'string' ? notification.target_url.trim() : '';
        if (raw && raw.startsWith('/')) {
            return raw;
        }
        return `${BASE_URL}notifications/index.php`;
    }

    /**
     * Show a floating Bootstrap 5 toast alert (respects user's Push Notifications setting).
     */
    function showNotificationToast(notification) {
        if (config.pushEnabled === false) return;
        const container = document.getElementById('vms-toast-container');
        if (!container) return;

        const title = escapeHtml(notification.title || 'Maintenance Alert');
        const message = escapeHtml(typeof notification.message === 'string' ? notification.message : '');
        const style = getNotificationStyle(notification.type);
        const targetUrl = resolveTargetUrl(notification);

        const toastId = 'toast-' + Date.now() + '-' + Math.floor(Math.random() * 1000);
        const toastHtml = `
            <div id="${toastId}" class="toast shadow-lg border-0 mb-3" role="alert" aria-live="assertive" aria-atomic="true" data-bs-delay="8000">
                <div class="toast-header bg-white border-bottom">
                    ${style.icon}
                    <strong class="me-auto text-dark">${title}</strong>
                    <span class="badge ${style.badge} me-2">${escapeHtml(style.label)}</span>
                    <small class="text-muted">Just now</small>
                    <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button>
                </div>
                <div class="toast-body bg-light">
                    <p class="mb-2 text-dark small">${message}</p>
                    <div class="d-flex justify-content-end gap-2 mt-2">
                        <a href="${escapeHtml(targetUrl)}" class="btn btn-sm btn-primary py-0 px-2 small">
                            <i class="bi bi-arrow-right-circle me-1"></i> View Details
                        </a>
                    </div>
                </div>
            </div>
        `;

        container.insertAdjacentHTML('beforeend', toastHtml);

        const toastEl = document.getElementById(toastId);
        if (toastEl && window.bootstrap && bootstrap.Toast) {
            const bsToast = new bootstrap.Toast(toastEl);
            bsToast.show();
            playNotificationChime();

            toastEl.addEventListener('hidden.bs.toast', () => {
                toastEl.remove();
            });
        }
    }

    /**
     * Update the navbar notification bell badge and unread count.
     */
    function updateBadges(unreadCount) {
        lastKnownUnreadCount = unreadCount;
        const badge = document.getElementById('notifBadge');
        const badgeCount = document.getElementById('notifBadgeCount');

        if (badge) {
            if (unreadCount > 0) {
                badge.classList.remove('d-none');
            } else {
                badge.classList.add('d-none');
            }
        }

        if (badgeCount) {
            badgeCount.textContent = `${unreadCount} unread`;
            badgeCount.className = unreadCount > 0 ? 'badge bg-danger rounded-pill' : 'badge bg-secondary rounded-pill';
        }
    }

    /**
     * Update sidebar pending bookings badge live when present.
     */
    function updateSidebarPendingBadge(count) {
        const badge = document.getElementById('sidebarPendingBookingsBadge');
        if (!badge || typeof count !== 'number') return;
        if (count > 0) {
            badge.textContent = String(count);
            badge.classList.remove('d-none');
        } else {
            badge.textContent = '0';
            badge.classList.add('d-none');
        }
    }

    /**
     * Prepend a new notification item into the navbar dropdown list.
     */
    function prependDropdownItem(notification) {
        const list = document.getElementById('navbarNotifList');
        if (!list) return;

        const placeholder = document.getElementById('notifEmptyPlaceholder');
        if (placeholder) {
            placeholder.remove();
        }

        const title = escapeHtml(notification.title || 'Notification');
        const msgText = typeof notification.message === 'string' ? notification.message : '';
        const shortMessage = escapeHtml(msgText.length > 60 ? msgText.substring(0, 60) + '...' : msgText);
        const id = notification.id || '';
        const targetUrl = resolveTargetUrl(notification);

        const itemHtml = `
            <a class="dropdown-item py-2 border-bottom notif-dropdown-item bg-light" data-notif-id="${escapeHtml(String(id))}" href="${escapeHtml(targetUrl)}">
                <div class="d-flex w-100 justify-content-between">
                    <small class="fw-bold text-primary">${title}</small>
                    <small class="text-muted" style="font-size: 0.7rem;">Just now</small>
                </div>
                <small class="text-wrap text-muted d-block">${shortMessage}</small>
            </a>
        `;

        list.insertAdjacentHTML('afterbegin', itemHtml);

        const items = list.querySelectorAll('.notif-dropdown-item');
        if (items.length > 5) {
            items[items.length - 1].remove();
        }
    }

    /**
     * Inject a live notification row strictly on notifications/index.php.
     */
    function injectNotificationInPage(notification) {
        const listGroup = document.getElementById('notificationsPageList');
        if (!listGroup) return;

        const title = escapeHtml(notification.title || '');
        const message = escapeHtml(typeof notification.message === 'string' ? notification.message : '');
        const style = getNotificationStyle(notification.type);
        const id = notification.id || '';

        const rowHtml = `
            <div class="list-group-item p-4 bg-light" id="notif-row-${escapeHtml(String(id))}">
                <div class="d-flex w-100 justify-content-between align-items-start">
                    <div>
                        <h5 class="mb-1 fw-bold text-primary">
                            ${style.icon} ${title}
                            <span class="badge bg-success rounded-pill ms-2" style="font-size: 0.65rem;">LIVE</span>
                        </h5>
                        <p class="mb-2 text-dark fs-6">${message}</p>
                        <small class="text-muted"><i class="bi bi-clock me-1"></i> Just now (live)</small>
                    </div>
                    ${id ? `
                    <div class="d-flex flex-column gap-2 text-end">
                        <a href="${BASE_URL}notifications/mark_read.php?id=${encodeURIComponent(id)}" class="btn btn-sm btn-outline-primary px-3 rounded-pill">
                            <i class="bi bi-check2"></i> Mark Read
                        </a>
                    </div>` : ''}
                </div>
            </div>
        `;

        listGroup.insertAdjacentHTML('afterbegin', rowHtml);
    }

    /**
     * Apply instant in-place live progress tracking update on customer/track.php.
     * Returns true if handled in-place, false if a soft DOM reload is preferred.
     */
    function applyLiveBookingUpdate(data) {
        const root = document.querySelector('[data-vms-track-booking-id]');
        if (!root) return false;

        const trackedId = parseInt(root.getAttribute('data-vms-track-booking-id') || '0', 10);
        const eventBookingId = parseInt(data.booking_id || data.id || '0', 10);
        if (!trackedId || !eventBookingId || trackedId !== eventBookingId) {
            return false;
        }

        // If invoice/payment/reschedule/cancel occurred, do a soft refresh so all cards & buttons stay in sync
        if (data.requires_refresh || data.status === 'Cancelled') {
            scheduleSoftRefresh('Booking details updated live');
            return true;
        }

        const newStatus = data.status || '';
        const newProgress = typeof data.progress_percent === 'number'
            ? data.progress_percent
            : parseInt(data.progress_percent || '0', 10);

        if (newStatus) {
            const badge = document.getElementById('trackStatusBadge');
            if (badge) {
                const badgeCls = STAGE_BADGES[newStatus] || 'bg-secondary';
                const iconCls = STAGE_ICONS[newStatus] || 'bi-circle';
                badge.className = `badge ${badgeCls} rounded-pill px-3 py-2 fs-6`;
                badge.innerHTML = `<i class="bi ${iconCls} me-1"></i> ${escapeHtml(newStatus)}`;
            }

            const pctEl = document.getElementById('trackProgressPercent');
            if (pctEl) {
                pctEl.textContent = `${newProgress}%`;
            }

            const bar = document.getElementById('trackProgressBar');
            if (bar) {
                bar.style.width = `${newProgress}%`;
                bar.setAttribute('aria-valuenow', String(newProgress));
                bar.className = 'progress-bar ' + (
                    newStatus === 'Completed'
                        ? 'bg-success'
                        : 'progress-bar-striped progress-bar-animated bg-primary'
                );
            }

            // Update 7-stage visual stepper
            const stageIdx = PROGRESS_STAGES.indexOf(newStatus);
            if (stageIdx >= 0) {
                document.querySelectorAll('[data-vms-stage-index]').forEach((stepEl) => {
                    const idx = parseInt(stepEl.getAttribute('data-vms-stage-index') || '-1', 10);
                    const stageName = stepEl.getAttribute('data-vms-stage-name') || '';
                    const isDone = stageIdx >= idx;
                    const isCurrent = stageIdx === idx;

                    stepEl.className = 'p-2 rounded border ' + (
                        isCurrent ? 'border-primary bg-light fw-bold' : (isDone ? 'border-success' : '')
                    );

                    const iconWrap = stepEl.querySelector('.vms-stage-icon');
                    if (iconWrap) {
                        iconWrap.className = 'fs-5 vms-stage-icon ' + (
                            isCurrent ? 'text-primary' : (isDone ? 'text-success' : 'text-muted opacity-50')
                        );
                        const iCls = (isDone && !isCurrent) ? 'bi-check-circle-fill' : (STAGE_ICONS[stageName] || 'bi-circle');
                        iconWrap.innerHTML = `<i class="bi ${iCls}"></i>`;
                    }

                    const textWrap = stepEl.querySelector('.vms-stage-label');
                    if (textWrap) {
                        textWrap.className = 'small vms-stage-label ' + (isDone ? 'text-dark' : 'text-muted');
                    }
                });
            }
        }

        // Update cost cells if present
        if (data.estimated_cost !== undefined && data.estimated_cost !== null) {
            const estEl = document.getElementById('trackEstCost');
            if (estEl) estEl.textContent = '₱' + Number(data.estimated_cost).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        if (data.final_cost !== undefined && data.final_cost !== null) {
            const finEl = document.getElementById('trackFinalCost');
            if (finEl) finEl.textContent = '₱' + Number(data.final_cost).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        // Prepend timeline row live
        const timeline = document.getElementById('trackTimelineList');
        if (timeline && (data.note || newStatus)) {
            const badgeCls = STAGE_BADGES[newStatus] || 'bg-secondary';
            const noteHtml = data.note ? `<p class="mb-1 text-dark small">${escapeHtml(data.note)}</p>` : '';
            const actorHtml = data.updated_by_name ? `<small class="text-muted">Updated by ${escapeHtml(data.updated_by_name)}</small>` : '';
            const itemHtml = `
                <div class="list-group-item px-0 py-3">
                    <div class="d-flex justify-content-between align-items-start mb-1">
                        <div>
                            <span class="badge ${badgeCls} rounded-pill me-2">${escapeHtml(newStatus || 'Update')}</span>
                            <span class="small fw-semibold text-primary">${newProgress}%</span>
                            <span class="badge bg-success rounded-pill ms-2" style="font-size: 0.65rem;">LIVE</span>
                        </div>
                        <small class="text-muted">Just now</small>
                    </div>
                    ${noteHtml}
                    ${actorHtml}
                </div>
            `;
            timeline.insertAdjacentHTML('afterbegin', itemHtml);
        }

        // If booking transitioned past Confirmed or to Completed, soft-refresh action buttons too
        if (newStatus === 'Checked In' || newStatus === 'Completed') {
            scheduleSoftRefresh('Booking stage updated');
        }

        return true;
    }

    /**
     * Show a non-intrusive refresh banner when user is editing a form/modal.
     */
    function showDeferredRefreshBanner(reason) {
        const main = document.querySelector('.main-content');
        if (!main || document.getElementById('vmsLiveRefreshBanner')) return;

        const banner = document.createElement('div');
        banner.id = 'vmsLiveRefreshBanner';
        banner.className = 'alert alert-info d-flex align-items-center justify-content-between shadow-sm mb-3 py-2';
        banner.setAttribute('role', 'status');
        banner.innerHTML = `
            <span class="small"><i class="bi bi-broadcast me-2"></i><strong>Live update received:</strong> ${escapeHtml(reason || 'New data is available.')}</span>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-primary py-0 px-2" id="vmsApplySoftRefreshBtn">Refresh Now</button>
                <button type="button" class="btn-close btn-sm" aria-label="Dismiss"></button>
            </div>
        `;
        main.prepend(banner);

        banner.querySelector('#vmsApplySoftRefreshBtn')?.addEventListener('click', () => {
            banner.remove();
            performSoftRefresh(true);
        });
        banner.querySelector('.btn-close')?.addEventListener('click', () => banner.remove());
    }

    /**
     * Debounced trigger for soft DOM reload of dashboards & queues.
     */
    function scheduleSoftRefresh(reason) {
        if (softRefreshTimer) {
            clearTimeout(softRefreshTimer);
        }
        softRefreshTimer = setTimeout(() => {
            if (isUserInteractingWithForm()) {
                showDeferredRefreshBanner(reason);
                return;
            }
            performSoftRefresh(false);
        }, 450);
    }

    /**
     * Fetch the current page in the background and swap `.main-content` cleanly (preserving scroll).
     */
    function performSoftRefresh(force) {
        if (isRefreshing) return;
        if (!force && isUserInteractingWithForm()) return;

        const main = document.querySelector('.main-content');
        if (!main) return;

        isRefreshing = true;
        const scrollY = window.scrollY;

        fetch(window.location.href, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            cache: 'no-store',
            credentials: 'same-origin'
        })
        .then(res => {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.text();
        })
        .then(html => {
            // Re-check form interaction right before swap
            if (!force && isUserInteractingWithForm()) {
                showDeferredRefreshBanner('New live updates are ready.');
                return;
            }
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const freshMain = doc.querySelector('.main-content');
            if (freshMain) {
                main.innerHTML = freshMain.innerHTML;
                window.scrollTo(0, scrollY);
            }
            // Sync sidebar pending bookings badge if present
            const freshSidebarBadge = doc.getElementById('sidebarPendingBookingsBadge');
            const currentSidebarBadge = document.getElementById('sidebarPendingBookingsBadge');
            if (freshSidebarBadge && currentSidebarBadge) {
                currentSidebarBadge.textContent = freshSidebarBadge.textContent;
                currentSidebarBadge.className = freshSidebarBadge.className;
            }
        })
        .catch(() => {
            // Silently skip transient refresh failures
        })
        .finally(() => {
            isRefreshing = false;
        });
    }

    /**
     * Handle incoming real-time WebSocket events.
     */
    function handleEvent(eventName, data) {
        const pageKind = getLivePageKind();

        switch (eventName) {
            case 'new_notification': {
                if (data.id && knownNotificationIds.has(data.id)) {
                    return;
                }
                if (data.id) {
                    knownNotificationIds.add(data.id);
                }

                const currentCount = lastKnownUnreadCount !== null ? lastKnownUnreadCount + 1 : 1;
                updateBadges(currentCount);

                showNotificationToast(data);
                prependDropdownItem(data);
                injectNotificationInPage(data);
                break;
            }

            case 'notification_read':
                if (data.id === 'all') {
                    updateBadges(0);
                    document.querySelectorAll('.notif-dropdown-item').forEach(el => el.classList.remove('bg-light'));
                } else if (data.id) {
                    const newCount = Math.max(0, (lastKnownUnreadCount || 1) - 1);
                    updateBadges(newCount);
                    const item = document.querySelector(`.notif-dropdown-item[data-notif-id="${data.id}"]`);
                    if (item) item.classList.remove('bg-light');
                    const row = document.getElementById(`notif-row-${data.id}`);
                    if (row) row.classList.remove('bg-light');
                }
                break;

            case 'booking_updated':
                if (pageKind === 'track') {
                    if (!applyLiveBookingUpdate(data)) {
                        scheduleSoftRefresh('Service booking updated');
                    }
                } else if (
                    pageKind === 'customer_bookings' ||
                    pageKind === 'owner_bookings' ||
                    pageKind === 'owner_dashboard' ||
                    pageKind === 'admin_dashboard'
                ) {
                    scheduleSoftRefresh(`Booking ${data.booking_code || ''} updated`);
                }
                break;

            case 'transaction_updated':
                if (
                    pageKind === 'transactions' ||
                    pageKind === 'owner_dashboard' ||
                    pageKind === 'owner_bookings' ||
                    pageKind === 'admin_dashboard' ||
                    pageKind === 'track'
                ) {
                    scheduleSoftRefresh(`Transaction ${data.reference_no || ''} updated`);
                }
                break;

            case 'service_updated':
                showNotificationToast({
                    title: 'Service Record Updated',
                    message: `Service update recorded for vehicle #${data.vehicle_id || ''}.`,
                    type: 'REMINDER'
                });
                if (pageKind === 'owner_dashboard' || pageKind === 'admin_dashboard') {
                    scheduleSoftRefresh('Service record updated');
                }
                break;

            case 'vehicle_updated':
                showNotificationToast({
                    title: 'Vehicle Information Updated',
                    message: `Vehicle ${data.plate_number || ''} was ${data.action || 'updated'}.`,
                    type: 'REMINDER'
                });
                if (pageKind === 'owner_dashboard' || pageKind === 'admin_dashboard') {
                    scheduleSoftRefresh('Vehicle list updated');
                }
                break;

            case 'system_alert':
                showNotificationToast({
                    title: data.title || 'System Alert',
                    message: data.message || '',
                    type: 'OVERDUE'
                });
                break;
        }
    }

    /**
     * Connect to the WebSocket Server.
     */
    function connectWebSocket() {
        if (!WS_TOKEN) {
            updateConnectionIndicator('fallback');
            startFallbackPolling();
            return;
        }
        if (socket && (socket.readyState === WebSocket.OPEN || socket.readyState === WebSocket.CONNECTING)) {
            return;
        }

        updateConnectionIndicator('connecting');

        try {
            socket = new WebSocket(WS_URL);

            socket.onopen = function () {
                isConnected = true;
                reconnectAttempts = 0;
                updateConnectionIndicator('live');

                if (fallbackPollInterval) {
                    clearInterval(fallbackPollInterval);
                    fallbackPollInterval = null;
                }

                if (keepaliveInterval) {
                    clearInterval(keepaliveInterval);
                }
                keepaliveInterval = setInterval(function () {
                    if (socket && socket.readyState === WebSocket.OPEN) {
                        try {
                            socket.send(JSON.stringify({ action: 'ping' }));
                        } catch (e) {}
                    }
                }, 25000);

                socket.send(JSON.stringify({
                    action: 'auth',
                    token: WS_TOKEN
                }));
            };

            socket.onmessage = function (event) {
                try {
                    const packet = JSON.parse(event.data);
                    const eventName = packet.event || packet.type || '';
                    const data = packet.data || packet.payload || {};

                    if (eventName === 'connected' || eventName === 'pong') {
                        return;
                    }
                    if (eventName === 'authenticated') {
                        isConnected = true;
                        updateConnectionIndicator('live');
                        return;
                    }
                    if (eventName === 'auth_error') {
                        updateConnectionIndicator('fallback');
                        return;
                    }
                    handleEvent(eventName, data);
                } catch (err) {
                    console.error('[VMS Realtime] Failed to parse message frame:', err);
                }
            };

            socket.onclose = function () {
                isConnected = false;
                if (keepaliveInterval) {
                    clearInterval(keepaliveInterval);
                    keepaliveInterval = null;
                }
                updateConnectionIndicator('fallback');
                scheduleReconnect();
            };

            socket.onerror = function () {
                isConnected = false;
                updateConnectionIndicator('fallback');
            };
        } catch (err) {
            updateConnectionIndicator('fallback');
            scheduleReconnect();
        }
    }

    /**
     * Exponential backoff reconnect strategy (2s -> 4s -> 8s -> 15s max).
     */
    function scheduleReconnect() {
        if (reconnectTimeout) {
            clearTimeout(reconnectTimeout);
        }

        startFallbackPolling();

        const delay = Math.min(15000, Math.pow(2, Math.min(reconnectAttempts, 4)) * 1000);
        reconnectAttempts++;

        reconnectTimeout = setTimeout(() => {
            if (!document.hidden) {
                connectWebSocket();
            }
        }, delay);
    }

    /**
     * Dual-layer HTTP fallback sync when WebSocket server is offline/restarting.
     */
    function startFallbackPolling() {
        if (fallbackPollInterval) return;

        fallbackPollInterval = setInterval(() => {
            if (isConnected) {
                clearInterval(fallbackPollInterval);
                fallbackPollInterval = null;
                return;
            }
            if (document.hidden) return;

            fetch(`${BASE_URL}actions/notification_action.php?action=check_unread`, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
                credentials: 'same-origin'
            })
            .then(res => res.json())
            .then(data => {
                if (!data || data.status !== 'ok') return;

                if (lastKnownUnreadCount !== null && data.unread_count > lastKnownUnreadCount) {
                    const diff = data.unread_count - lastKnownUnreadCount;
                    if (Array.isArray(data.latest) && data.latest.length > 0) {
                        for (let i = 0; i < Math.min(diff, data.latest.length); i++) {
                            handleEvent('new_notification', data.latest[i]);
                        }
                    }
                }
                updateBadges(data.unread_count);

                if (typeof data.pending_bookings === 'number') {
                    updateSidebarPendingBadge(data.pending_bookings);
                }

                // Auto-sync live dashboards & tracker if booking state version changed
                if (typeof data.booking_version === 'string' && data.booking_version !== '') {
                    if (lastKnownBookingVersion !== null && lastKnownBookingVersion !== data.booking_version) {
                        const pageKind = getLivePageKind();
                        if (pageKind !== 'other' && pageKind !== 'notifications') {
                            scheduleSoftRefresh('Booking status updated');
                        }
                    }
                    lastKnownBookingVersion = data.booking_version;
                }
            })
            .catch(() => {
                // Silently ignore transient polling errors
            });
        }, FALLBACK_INTERVAL);
    }

    /**
     * Safely escape text for HTML insertion.
     */
    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        const div = document.createElement('div');
        div.textContent = String(str);
        return div.innerHTML;
    }

    document.addEventListener('DOMContentLoaded', function () {
        const badgeCount = document.getElementById('notifBadgeCount');
        if (badgeCount) {
            const match = badgeCount.textContent.match(/\d+/);
            if (match) {
                lastKnownUnreadCount = parseInt(match[0], 10);
            }
        }

        connectWebSocket();

        // Allow clicking the Sync pill to retry WebSocket immediately
        const indicator = document.getElementById('wsStatusIndicator');
        if (indicator) {
            indicator.style.cursor = 'pointer';
            indicator.addEventListener('click', function () {
                if (!isConnected) {
                    reconnectAttempts = 0;
                    connectWebSocket();
                }
            });
        }

        // Reconnect immediately if user returns to tab while disconnected
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden && !isConnected) {
                reconnectAttempts = 0;
                connectWebSocket();
            }
        });
    });
})();
