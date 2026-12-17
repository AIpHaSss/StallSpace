// StallSpace front-end behaviour (plain JS, no framework needed)
import { getCompactPageItems } from './pagination-items.js';
import { bindVendorStallMap, VendorStallSelector } from './vendor-stall-selector.js';

window.StallSpaceGetCompactPageItems = getCompactPageItems;
window.StallSpaceVendorStallSelector = VendorStallSelector;
window.StallSpaceBindVendorStallMap = bindVendorStallMap;

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-portal-sidebar-width-toggle]').forEach((toggle) => {
        const sidebar = document.getElementById(toggle.getAttribute('aria-controls'));
        const preferenceKey = toggle.dataset.preferenceKey;
        const desktop = window.matchMedia(`(min-width: ${toggle.dataset.desktopMinWidth || 821}px)`);

        if (!sidebar || !preferenceKey) {
            return;
        }

        let preferredCollapsed = false;

        try {
            preferredCollapsed = window.localStorage.getItem(preferenceKey) === 'collapsed';
        } catch (error) {
            console.warn('The portal sidebar preference could not be loaded.', error);
        }

        const applyPreference = () => {
            sidebar.classList.toggle('is-collapsed', preferredCollapsed && desktop.matches);
            toggle.setAttribute('aria-label', preferredCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
            toggle.setAttribute('title', preferredCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
        };

        const savePreference = () => {
            try {
                window.localStorage.setItem(preferenceKey, preferredCollapsed ? 'collapsed' : 'expanded');
            } catch (error) {
                console.warn('The portal sidebar preference could not be saved.', error);
            }
        };

        toggle.addEventListener('click', () => {
            if (!desktop.matches) {
                return;
            }

            preferredCollapsed = !preferredCollapsed;
            applyPreference();
            savePreference();
        });

        if (desktop.addEventListener) {
            desktop.addEventListener('change', applyPreference);
        } else {
            desktop.addListener(applyPreference);
        }

        applyPreference();
    });

    document.querySelectorAll('[data-notification-widget]').forEach((widget) => {
        const trigger = widget.querySelector('[data-notification-trigger]');
        const dropdown = widget.querySelector('[data-notification-dropdown]');
        const unreadIndicator = widget.querySelector('[data-notification-indicator]');
        const unreadLabel = widget.querySelector('[data-notification-unread-label]');
        const status = widget.querySelector('[data-notification-status]');
        const unreadCountLabel = (count) => count === 1 ? '1 unread' : `${count} unread`;

        if (!trigger || !dropdown || !unreadIndicator || !unreadLabel || !status) {
            return;
        }

        const closeDropdown = (restoreFocus = false) => {
            dropdown.hidden = true;
            trigger.setAttribute('aria-expanded', 'false');

            if (restoreFocus) {
                trigger.focus();
            }
        };

        const updateUnreadCount = (count) => {
            const safeCount = Math.max(0, count);
            widget.dataset.unreadCount = String(safeCount);
            unreadIndicator.hidden = safeCount === 0;
            unreadLabel.textContent = unreadCountLabel(safeCount);
            trigger.setAttribute(
                'aria-label',
                safeCount > 0 ? `Notifications, ${safeCount} unread` : 'Notifications'
            );

            const markAllButton = widget.querySelector('[data-notification-mark-all]');

            if (markAllButton && safeCount === 0) {
                markAllButton.hidden = true;
            }
        };

        const showStatus = (message) => {
            status.textContent = message;
            status.hidden = false;
        };

        const postJson = async (url) => {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': widget.dataset.csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok || response.redirected || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('Notification update failed.');
            }

            return response.json();
        };

        trigger.addEventListener('click', () => {
            const isOpening = dropdown.hidden;
            dropdown.hidden = !isOpening;
            trigger.setAttribute('aria-expanded', String(isOpening));
            status.hidden = true;
        });

        document.addEventListener('pointerdown', (event) => {
            if (!widget.contains(event.target)) {
                closeDropdown();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !dropdown.hidden) {
                closeDropdown(true);
            }
        });

        widget.addEventListener('focusout', (event) => {
            if (!widget.contains(event.relatedTarget)) {
                closeDropdown();
            }
        });

        widget.querySelectorAll('[data-notification-read-url]').forEach((link) => {
            link.addEventListener('click', async (event) => {
                if (
                    event.defaultPrevented
                    || event.button !== 0
                    || event.metaKey
                    || event.ctrlKey
                    || event.shiftKey
                    || event.altKey
                ) {
                    return;
                }

                event.preventDefault();

                try {
                    await postJson(link.dataset.notificationReadUrl);
                    const item = link.closest('[data-notification-item]');

                    if (item?.classList.contains('is-unread')) {
                        item.classList.remove('is-unread');
                        item.classList.add('is-read');
                        const readState = item.querySelector('[data-notification-read-state]');

                        if (readState) {
                            readState.textContent = 'Read';
                        }

                        updateUnreadCount(Number(widget.dataset.unreadCount) - 1);
                    }

                    window.location.assign(link.href);
                } catch {
                    showStatus('Could not update this notification. Please try again.');
                }
            });
        });

        const markAllForm = widget.querySelector('[data-notification-mark-all]');
        markAllForm?.addEventListener('submit', async (event) => {
            event.preventDefault();
            const button = markAllForm.querySelector('button[type="submit"]');

            if (button) {
                button.disabled = true;
            }

            try {
                await postJson(markAllForm.action);
                widget.querySelectorAll('[data-notification-item].is-unread').forEach((item) => {
                    item.classList.remove('is-unread');
                    item.classList.add('is-read');
                    const readState = item.querySelector('[data-notification-read-state]');

                    if (readState) {
                        readState.textContent = 'Read';
                    }
                });
                updateUnreadCount(0);
            } catch {
                showStatus('Could not mark notifications as read. Please try again.');

                if (button) {
                    button.disabled = false;
                }
            }
        });
    });

    // Show / hide password fields (eye icon)
    document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const input = document.getElementById(btn.dataset.togglePassword);
            if (input) input.type = input.type === 'password' ? 'text' : 'password';
        });
    });

    // Activation code: digits only
    document.querySelectorAll('[data-digits-only]').forEach((input) => {
        const maxDigits = Number(input.getAttribute('maxlength')) || Number.MAX_SAFE_INTEGER;

        input.addEventListener('input', () => {
            input.value = input.value.replace(/\D/g, '').slice(0, maxDigits);
        });
    });

    // Auto-submit filter selects
    document.querySelectorAll('[data-autosubmit]').forEach((el) => {
        el.addEventListener('change', () => el.form && el.form.submit());
    });

    // Fade out success alerts
    document.querySelectorAll('.alert-success').forEach((el) => {
        setTimeout(() => { el.style.opacity = '0'; el.style.height = '0'; el.style.padding = '0'; el.style.margin = '0'; }, 6000);
    });
});
