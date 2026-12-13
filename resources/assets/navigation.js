/* Docker Overview for VitoDeploy — runs on Vito's own pages.
 *
 * It adds an entry "Docker" to Vito's main navigation, with the number of compose projects that have a newer image
 * waiting, and an entry "Docker" to the menu of every server. Both open the overview inside Vito's layout, in place
 * of the page's content: the first for all servers, the second for that server. Vito's header and navigation stay
 * where they are. The overview itself runs in a frame of its own page, so neither side's styles or scripts can
 * disturb the other.
 *
 * Vito renders its pages with React and offers plugins no place in its navigation. Everything here is therefore
 * put in place after each render and borrows the markup of Vito's own entries to look native. If Vito's markup
 * changes and the navigation is not found, nothing happens: the overview stays reachable at its own address and
 * from the Features of every server. */
(() => {
  'use strict';

  const me = document.currentScript;
  if (!me || window.__dockerOverview) return;
  window.__dockerOverview = true;

  const OVERVIEW = me.dataset.overview;
  const SUMMARY = me.dataset.summary;
  const PARAM = 'docker-overview';
  // The overview of the WordPress plugin opens the same way. Only one of the two can be shown.
  const SIBLINGS = ['wordpress-overview'];
  const ITEM = 'data-docker-overview-item';
  const HOST = 'docker-overview-host';
  const OPEN = 'docker-overview-open';
  const ALL = 'all';
  let summary = null; // {containers, outdated, problems} once known
  let summaryAt = 0;
  let scheduled = false;

  // Three containers on a ship's deck, drawn for this plugin in the manner of Vito's outlined icons.
  const ICON =
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="9" width="4" height="4"/><rect x="8.5" y="9" width="4" height="4"/><rect x="14" y="9" width="4" height="4"/><rect x="8.5" y="3.5" width="4" height="4"/><path d="M2 16h20c-.6 2.8-2.7 4.5-6 4.5H8c-3.3 0-5.4-1.7-6-4.5z"/></svg>';

  const STYLE = `
html.${OPEN} main[data-slot="sidebar-inset"] > :not(header):not(#${HOST}) { display: none !important; }
#${HOST} { display: flex; flex: 1 1 auto; min-height: 0; }
#${HOST} > iframe { flex: 1 1 auto; width: 100%; height: calc(100svh - 3rem); border: 0; background: transparent; }
[${ITEM}] a { position: relative; }
[${ITEM}] svg { width: 1rem !important; height: 1rem !important; flex: none; }
[${ITEM}="main"] [data-label] { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
[${ITEM}="main"] [data-count] { position: absolute; top: 1px; right: 1px; min-width: 14px; height: 14px; padding: 0 3px; border-radius: 999px;
  background: #d97706; color: #fff; font: 600 9px/14px ui-sans-serif, system-ui, sans-serif; text-align: center; pointer-events: none; }
[${ITEM}] [data-count]:empty { display: none; }`;

  /** What is open: "all", the ID of a server, or null. */
  function opened() {
    const value = new URLSearchParams(location.search).get(PARAM);
    if (value === null) return null;
    return /^\d+$/.test(value) ? value : ALL;
  }

  /** The server whose pages Vito shows right now, from the address. */
  function currentServer() {
    const match = location.pathname.match(/^\/servers\/(\d+)(\/|$)/);
    return match ? match[1] : null;
  }

  function path(link) {
    return new URL(link.href, location.href).pathname.replace(/\/+$/, '');
  }

  /** The entry of Vito's navigation whose address is the wanted one; ours goes right after it. */
  function entry(wanted) {
    for (const link of document.querySelectorAll('ul[data-slot="sidebar-menu"] a[data-slot="sidebar-menu-button"]')) {
      if (path(link) === wanted && !link.closest(`[${ITEM}]`) && !link.closest('[data-wordpress-overview-item]')) {
        return link.closest('li');
      }
    }
    return null;
  }

  function withParam(value) {
    const url = new URL(location.href);
    value === null ? url.searchParams.delete(PARAM) : url.searchParams.set(PARAM, value);
    if (value !== null) SIBLINGS.forEach((other) => url.searchParams.delete(other));
    return url.pathname + url.search + url.hash;
  }

  /**
   * Put an entry after one of Vito's and keep it up to date.
   * kind: "main" for the navigation of Vito, "server" for the menu of a server. value: what the entry opens.
   */
  function addEntry(kind, after, value) {
    if (!after || !after.parentElement) return;

    const list = after.parentElement;
    let item = list.querySelector(`[${ITEM}="${kind}"]`);

    if (!item) {
      item = after.cloneNode(true);
      item.setAttribute(ITEM, kind);
      item.hidden = false;
      const link = item.querySelector('a');
      if (!link) return;
      link.removeAttribute('data-state');
      link.title = kind === 'main' ? 'Docker' : 'Docker containers of this server';
      link.setAttribute('aria-label', kind === 'main' ? 'Docker overview' : 'Docker containers of this server');
      // In the main navigation only the icon takes up room, as in Vito's own entries; the menu of a server has labels.
      link.innerHTML = kind === 'main' ? `${ICON}<span data-label>Docker</span><span data-count></span>` : `${ICON}<span>Docker</span>`;
      link.addEventListener('click', (event) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
        event.preventDefault();
        event.stopPropagation();
        open(link.dataset.opens);
      });
      after.after(item);
    }

    // Only real changes are written: this runs after every change to the page, and writing would be one.
    const link = item.querySelector('a');
    if (!link) return;
    const active = String(opened() === value);
    if (link.dataset.opens !== value) link.dataset.opens = value;
    if (link.getAttribute('href') !== withParam(value)) link.setAttribute('href', withParam(value));
    if (link.dataset.active !== active) link.dataset.active = active;

    const count = item.querySelector('[data-count]');
    const number = summary && summary.outdated > 0 ? String(summary.outdated) : '';
    if (count && count.textContent !== number) count.textContent = number;

    // While the overview is open, the entry of the page underneath is not the active one.
    if (opened() === value) {
      for (const other of list.querySelectorAll('a[data-active="true"]')) {
        if (other !== link) {
          other.dataset.active = 'false';
          other.dataset.dockerOverviewWasActive = '';
        }
      }
    } else {
      for (const other of list.querySelectorAll('a[data-docker-overview-was-active]')) {
        other.dataset.active = 'true';
        delete other.dataset.dockerOverviewWasActive;
      }
    }
  }

  function addEntries() {
    addEntry('main', entry('/sites'), ALL);

    const server = currentServer();
    if (server) addEntry('server', entry(`/servers/${server}/services`), server);
  }

  function open(value) {
    if (opened() !== value) history.pushState(history.state, '', withParam(value));
    render();
  }

  /** Show or remove the frame, depending on the address. */
  function render() {
    const main = document.querySelector('main[data-slot="sidebar-inset"]');
    let host = document.getElementById(HOST);
    const value = opened();

    if (value !== null && main) {
      const src = OVERVIEW + (value === ALL ? '' : `&server=${value}`);
      if (host && host.dataset.src !== src) {
        host.remove();
        host = null;
      }
      if (!host) {
        host = document.createElement('div');
        host.id = HOST;
        host.dataset.src = src;
        const frame = document.createElement('iframe');
        frame.title = 'Docker overview';
        frame.src = src;
        host.append(frame);
        const header = main.querySelector(':scope > header');
        header ? header.after(host) : main.prepend(host);
      }
      document.documentElement.classList.add(OPEN);
    } else {
      if (host) host.remove();
      document.documentElement.classList.remove(OPEN);
    }

    addEntries();
  }

  async function loadSummary() {
    if (Date.now() - summaryAt < 60000) return;
    summaryAt = Date.now();
    try {
      const response = await fetch(SUMMARY, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!response.ok || !(response.headers.get('content-type') || '').includes('json')) return;
      summary = await response.json();
      addEntries();
    } catch {
      // Not signed in, or offline: the entry simply has no number.
    }
  }

  function schedule() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(() => {
      scheduled = false;
      try {
        render();
        if (entry('/sites')) loadSummary();
      } catch {
        // Vito's markup is not what this script expects. It stays out of the way.
      }
    });
  }

  const style = document.createElement('style');
  style.textContent = STYLE;
  document.head.append(style);

  window.addEventListener('message', (event) => {
    if (event.origin !== location.origin) return;
    // The frame reports when a check or an action was started or finished, so the number in the navigation follows.
    if (event.data === 'docker-overview:changed') {
      summaryAt = 0;
      loadSummary();
    }
    // "All servers" inside the frame of one server.
    if (event.data === 'docker-overview:all' && opened() !== null) open(ALL);
  });
  // The WordPress overview is opened by a click on its entry, which keeps the rest of the address. Ours leaves first.
  document.addEventListener(
    'click',
    (event) => {
      const target = event.target instanceof Element ? event.target.closest('[data-wordpress-overview-item] a') : null;
      if (target && opened() !== null) history.replaceState(history.state, '', withParam(null));
    },
    true,
  );
  window.addEventListener('popstate', schedule);
  new MutationObserver(schedule).observe(document.documentElement, { childList: true, subtree: true });
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', schedule) : schedule();
})();
