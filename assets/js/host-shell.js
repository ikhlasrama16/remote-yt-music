/*
 * Host Shell Glue (host.php)
 * Connects global AppSidebar, TopActionBar, BottomPlayerBar, Queue Filter Pills,
 * ScrollSpy navigation, and motion choreography with host.js without modifying host.js core logic.
 */
(function () {
  'use strict';

  function ready(fn) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', fn);
    } else {
      fn();
    }
  }

  ready(function () {
    var UiMotion = window.UiMotion;

    // 1. Mobile sidebar drawer
    var drawer = UiMotion
      ? UiMotion.bindDrawer({
          sidebar: '#hostSidebar',
          backdrop: '#hostSidebarBackdrop',
          openBtn: '#openHostSidebarBtn',
          closeOnClickSelectors: ['.ui-nav-item', '.ui-sidebar-subitem', '[data-drawer-close]']
        })
      : null;

    var closeBtn = document.querySelector('#hostSidebar [data-drawer-close]');
    if (closeBtn && drawer) {
      closeBtn.addEventListener('click', function () {
        drawer.close();
      });
    }

    // 2. Smooth anchor navigation + ScrollSpy active state in sidebar
    var navLinks = Array.prototype.slice.call(
      document.querySelectorAll('#hostSidebar a.ui-nav-item[href^="#"]')
    );
    var sectionIds = navLinks
      .map(function (link) {
        return (link.getAttribute('href') || '').replace(/^#/, '');
      })
      .filter(Boolean);

    function setActiveNav(id) {
      navLinks.forEach(function (link) {
        var match = link.getAttribute('href') === '#' + id;
        link.classList.toggle('active', match);
        if (match) {
          link.setAttribute('aria-current', 'page');
        } else {
          link.removeAttribute('aria-current');
        }
      });
    }

    navLinks.forEach(function (link) {
      link.addEventListener('click', function () {
        var id = (link.getAttribute('href') || '').replace(/^#/, '');
        if (!id) return;
        setActiveNav(id);
        var target = document.getElementById(id);
        if (target && UiMotion && !UiMotion.prefersReducedMotion()) {
          target.classList.remove('ui-section-arrive');
          void target.offsetWidth;
          target.classList.add('ui-section-arrive');
        }
      });
    });

    // Initial staggered entrance cascade on Host page load
    if (UiMotion && UiMotion.cascadeEnter) {
      UiMotion.cascadeEnter('.ui-shell-main', '.ui-host-panic, .card', 'ui-animate-fade-up', 6);
    }

    if ('IntersectionObserver' in window && sectionIds.length > 0) {
      var visibleSet = new Set();
      var observer = new IntersectionObserver(
        function (entries) {
          entries.forEach(function (entry) {
            if (!entry.target.id) return;
            if (entry.isIntersecting) {
              visibleSet.add(entry.target.id);
            } else {
              visibleSet.delete(entry.target.id);
            }
          });
          if (window.scrollY < 80) {
            setActiveNav(sectionIds[0]);
            return;
          }
          for (var i = 0; i < sectionIds.length; i++) {
            if (visibleSet.has(sectionIds[i])) {
              setActiveNav(sectionIds[i]);
              break;
            }
          }
        },
        { rootMargin: '-12% 0px -65% 0px', threshold: 0.05 }
      );

      sectionIds.forEach(function (id) {
        var el = document.getElementById(id);
        if (el) observer.observe(el);
      });
    }

    // 3. Mirror Host Track Meta -> Docked Bottom Player Bar + update scrubber fill CSS var
    var trackTitle = document.getElementById('hostTrackTitle');
    var trackArtist = document.getElementById('hostTrackArtist');
    var dockTitle = document.getElementById('hostDockTitle');
    var dockArtist = document.getElementById('hostDockArtist');
    var dockThumb = document.getElementById('hostDockThumb');
    var dockEl = document.getElementById('hostPlayerDock');
    var seekInput = document.getElementById('hostSeekInput');
    var playPauseBtn = document.getElementById('hostPlayPauseBtn');

    function syncHostPlayingState() {
      if (!dockEl) return;
      var isPlaying = document.documentElement.dataset.hostPlaying === '1';
      dockEl.setAttribute('data-playing', isPlaying ? 'true' : 'false');
      if (playPauseBtn) {
        playPauseBtn.setAttribute('aria-pressed', isPlaying ? 'true' : 'false');
        playPauseBtn.setAttribute('aria-label', isPlaying ? 'Jeda lagu' : 'Putar lagu');
      }
    }

    if (playPauseBtn) {
      playPauseBtn.addEventListener('click', function () {
        if (UiMotion && UiMotion.prefersReducedMotion()) return;
        playPauseBtn.removeAttribute('data-burst');
        void playPauseBtn.offsetWidth;
        playPauseBtn.setAttribute('data-burst', 'true');
        window.setTimeout(function () {
          playPauseBtn.removeAttribute('data-burst');
        }, 500);
      });
    }

    var playingAttrObs = new MutationObserver(syncHostPlayingState);
    playingAttrObs.observe(document.documentElement, { attributes: true, attributeFilter: ['data-host-playing'] });
    syncHostPlayingState();

    function syncDockMeta() {
      if (trackTitle && dockTitle) {
        var t = (trackTitle.textContent || '').trim();
        if (t && dockTitle.textContent !== t) {
          dockTitle.textContent = t;
          if (t !== 'Menunggu lagu...' && t !== 'Belum ada lagu diputar' && UiMotion && dockEl) {
            UiMotion.revealDock(dockEl);
          }
        }
      }
      if (trackArtist && dockArtist) {
        var a = (trackArtist.textContent || '').trim();
        if (a && dockArtist.textContent !== a) {
          dockArtist.textContent = a;
        }
      }
    }

    var metaObserver = new MutationObserver(syncDockMeta);
    if (trackTitle) metaObserver.observe(trackTitle, { childList: true, characterData: true, subtree: true });
    if (trackArtist) metaObserver.observe(trackArtist, { childList: true, characterData: true, subtree: true });
    syncDockMeta();

    function syncScrubberProgress() {
      if (!seekInput) return;
      var val = Number(seekInput.value) || 0;
      var pct = Math.max(0, Math.min(100, val));
      seekInput.style.setProperty('--progress-pct', pct + '%');
    }

    if (seekInput) {
      seekInput.addEventListener('input', syncScrubberProgress);
      window.setInterval(syncScrubberProgress, 500);
      syncScrubberProgress();
    }

    // 4. Mirror total queue count to sidebar badge + live Queue Filter Pills (Semua / Request / Auto-Radio)
    var hostQueueCount = document.getElementById('hostQueueCount');
    var hostRadioCount = document.getElementById('hostRadioCount');
    var sidebarQueueCount = document.getElementById('hostSidebarQueueCount');
    var hostQueueList = document.getElementById('hostQueueList');
    var filterBar = document.getElementById('hostQueueFilterBar');
    var activeFilter = 'all';

    function syncQueueBadge() {
      if (!sidebarQueueCount) return;
      var req = hostQueueCount ? parseInt(hostQueueCount.textContent || '0', 10) || 0 : 0;
      var rad = hostRadioCount ? parseInt(hostRadioCount.textContent || '0', 10) || 0 : 0;
      sidebarQueueCount.textContent = String(req + rad);
    }

    function applyQueueFilter() {
      if (!hostQueueList) return;
      var rows = hostQueueList.querySelectorAll('.track-row, .track-card');
      var visibleCount = 0;

      rows.forEach(function (row) {
        var isRadio = !!row.querySelector('.badge-radio');
        var show =
          activeFilter === 'all' ||
          (activeFilter === 'radio' && isRadio) ||
          (activeFilter === 'request' && !isRadio);
        row.style.display = show ? '' : 'none';
        if (show) visibleCount += 1;
      });

      var filterEmpty = hostQueueList.querySelector('.ui-filter-empty');
      if (rows.length > 0 && visibleCount === 0) {
        if (!filterEmpty) {
          filterEmpty = document.createElement('div');
          filterEmpty.className = 'empty-box ui-filter-empty';
          hostQueueList.appendChild(filterEmpty);
        }
        filterEmpty.textContent =
          activeFilter === 'request'
            ? 'Belum ada request teman di antrean.'
            : 'Belum ada lagu Auto-Radio di antrean.';
      } else if (filterEmpty) {
        filterEmpty.remove();
      }

      // Sync first queue thumbnail to dock thumb as subtle fallback when idle
      if (dockThumb && rows.length > 0) {
        var firstImg = rows[0].querySelector('.track-thumb');
        var src = firstImg ? firstImg.getAttribute('src') : '';
        if (src && src.indexOf('data:image/svg') !== 0 && dockThumb.getAttribute('src') !== src) {
          dockThumb.setAttribute('src', src);
        }
      }
    }

    if (filterBar) {
      filterBar.addEventListener('click', function (e) {
        var btn = e.target.closest('.ui-pill[data-queue-filter]');
        if (!btn) return;
        activeFilter = btn.getAttribute('data-queue-filter') || 'all';
        filterBar.querySelectorAll('.ui-pill[data-queue-filter]').forEach(function (pill) {
          var isAct = pill === btn;
          pill.classList.toggle('is-active', isAct);
          pill.setAttribute('aria-pressed', isAct ? 'true' : 'false');
        });
        applyQueueFilter();
      });
    }

    var countObs = new MutationObserver(syncQueueBadge);
    if (hostQueueCount) countObs.observe(hostQueueCount, { childList: true, characterData: true, subtree: true });
    if (hostRadioCount) countObs.observe(hostRadioCount, { childList: true, characterData: true, subtree: true });
    syncQueueBadge();

    if (hostQueueList) {
      var queueObs = new MutationObserver(function () {
        if (UiMotion) {
          UiMotion.applyStagger(hostQueueList, '.track-row, .track-card', 7);
        }
        hostQueueList.querySelectorAll('.track-row, .track-card').forEach(function (row) {
          row.classList.add('ui-animate-queue-row');
        });
        applyQueueFilter();
      });
      queueObs.observe(hostQueueList, { childList: true });
    }

    // 5. Sidebar quick actions (open Recap modal)
    var sidebarRecapBtn = document.getElementById('sidebarRecapBtn');
    var openRecapModalBtn = document.getElementById('openRecapModalBtn');
    if (sidebarRecapBtn && openRecapModalBtn) {
      sidebarRecapBtn.addEventListener('click', function () {
        openRecapModalBtn.click();
      });
    }
  });
})();
