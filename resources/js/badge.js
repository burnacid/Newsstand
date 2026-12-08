// The unread count on the browser tab ("(12) Reader - Newsstand") and, where the browser supports it, on the
// installed app's icon. What it counts is a per-person choice (Settings → Appearance); the server answers null
// when it is turned off. Pages only carry the <meta name="newsstand-unread"> when someone is signed in.
//
// Refreshed when a page loads or Livewire navigates, after anything that changes read state (the
// "unread-changed" event the reader, dashboards and others dispatch), when the tab becomes visible again,
// and every two minutes while it is visible.

const PREFIX = /^\(\d+\+?\)\s/;
const POLL_MS = 120_000;

let count = null;
let pending = null;
let controller = null;

const endpoint = () => document.querySelector('meta[name="newsstand-unread"]')?.content;

function setAppBadge(n) {
    if (!('setAppBadge' in navigator)) return;

    (n > 0 ? navigator.setAppBadge(n) : navigator.clearAppBadge()).catch(() => {});
}

function apply() {
    const title = document.title.replace(PREFIX, '');
    document.title = count > 0 ? `(${count > 99 ? '99+' : count}) ${title}` : title;
    setAppBadge(count ?? 0);
}

async function refresh() {
    const url = endpoint();

    if (!url) {
        count = null;
        apply();

        return;
    }

    if (document.hidden) return;

    controller?.abort();
    controller = new AbortController();

    try {
        const response = await fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal,
        });

        if (!response.ok || !response.headers.get('content-type')?.includes('json')) return;

        const data = await response.json();
        count = Number.isInteger(data.count) ? data.count : null;
        apply();
    } catch {
        // Offline, signed out or aborted: keep what is shown.
    }
}

// Several events often arrive together (mark read + navigate): ask once.
function schedule(delay = 300) {
    clearTimeout(pending);
    pending = setTimeout(refresh, delay);
}

document.addEventListener('DOMContentLoaded', () => schedule(0));

// wire:navigate swaps the <title>: put the count back right away, then check it.
document.addEventListener('livewire:navigated', () => {
    apply();
    schedule();
});

document.addEventListener('livewire:init', () => {
    window.Livewire.on('unread-changed', () => schedule());
});

document.addEventListener('visibilitychange', () => {
    if (!document.hidden) schedule(0);
});

setInterval(() => {
    if (!document.hidden) refresh();
}, POLL_MS);
