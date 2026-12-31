/*
 * Guest Shell Glue (index.php)
 * Connects global AppSidebar, TopActionBar, HeroCoverflow, and BottomPlayerBar
 * with existing guest.js DOM updates without modifying guest.js core logic.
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

    // 1. Bind mobile sidebar drawer
    var drawer = UiMotion
      ? UiMotion.bindDrawer({
          sidebar: '#guestSidebar',
          backdrop: '#guestSidebarBackdrop',
          openBtn: '#openGuestSidebarBtn',
          closeOnClickSelectors: ['.ui-nav-item', '.ui-sidebar-subitem', '[data-drawer-close]']
        })
      : null;

    var closeBtn = document.querySelector('#guestSidebar [data-drawer-close]');
    if (closeBtn && drawer) {
      closeBtn.addEventListener('click', function () {
        drawer.close();
      });
    }

    // 2. Bind collapsible sidebar playlist/mood group
    document.querySelectorAll('[data-collapse-target]').forEach(function (toggle) {
      toggle.addEventListener('click', function () {
        var targetId = toggle.getAttribute('data-collapse-target');
        var list = targetId ? document.getElementById(targetId) : null;
        if (!list) return;
        var expanded = toggle.getAttribute('aria-expanded') !== 'false';
        toggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
        list.hidden = expanded;
      });
    });

    // 3. Quick mood links in sidebar -> open Explore tab & click matching mood chip
    document.querySelectorAll('#guestSidebar [data-quick-query]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var mood = btn.getAttribute('data-quick-query');
        var exploreTab = document.getElementById('tabExploreBtn');
        if (exploreTab) exploreTab.click();
        if (mood) {
          var chip = document.querySelector('#exploreMoodChips .chip[data-mood="' + mood + '"]');
          if (chip) chip.click();
        }
      });
    });

    // 4. Submitting topbar search from any other tab switches to Search tab cleanly
    var searchForm = document.getElementById('searchForm');
    if (searchForm) {
      searchForm.addEventListener('submit', function () {
        var searchTab = document.getElementById('tabSearchBtn');
        if (searchTab && !searchTab.classList.contains('active')) {
          searchTab.click();
        }
      }, true);
    }

    // 5. Topbar Recap icon button delegates to #tabRecapBtn
    var topRecapBtn = document.getElementById('topRecapBtn');
    if (topRecapBtn) {
      topRecapBtn.addEventListener('click', function () {
        var recapTab = document.getElementById('tabRecapBtn');
        if (recapTab) recapTab.click();
      });
    }

    // 6. Sync Now Playing hero -> Docked Bottom Player Bar, Play/Pause morph, & live equalizer state
    var nowThumb = document.getElementById('nowThumb');
    var nowTitle = document.getElementById('nowTitle');
    var nowArtist = document.getElementById('nowArtist');
    var nowStateBadge = document.getElementById('nowStateBadge');
    var guestToggleBtn = document.getElementById('guestToggleBtn');
    var voteSkipBtn = document.getElementById('voteSkipBtn');
    var dockThumb = document.getElementById('dockThumb');
    var dockTitle = document.getElementById('dockTitle');
    var dockArtist = document.getElementById('dockArtist');
    var dockStatePill = document.getElementById('dockStatePill');
    var dockPlayPauseBtn = document.getElementById('dockPlayPauseBtn');
    var dockNextBtn = document.getElementById('dockNextBtn');
    var dockFocusHeroBtn = document.getElementById('dockFocusHeroBtn');
    var dockEl = document.getElementById('guestPlayerDock');

    function triggerPlayBurst() {
      if (!dockPlayPauseBtn || (UiMotion && UiMotion.prefersReducedMotion())) return;
      dockPlayPauseBtn.removeAttribute('data-burst');
      void dockPlayPauseBtn.offsetWidth;
      dockPlayPauseBtn.setAttribute('data-burst', 'true');
      window.setTimeout(function () {
        if (dockPlayPauseBtn) dockPlayPauseBtn.removeAttribute('data-burst');
      }, 500);
    }

    function syncPlaybackVisualState() {
      var badgeText = nowStateBadge ? (nowStateBadge.textContent || '').trim() : '';
      var isPlaying = badgeText.toLowerCase() === 'memutar';
      if (dockEl) {
        dockEl.setAttribute('data-playing', isPlaying ? 'true' : 'false');
      }
      if (guestToggleBtn) {
        guestToggleBtn.setAttribute('data-playing', isPlaying ? 'true' : 'false');
        guestToggleBtn.setAttribute('aria-pressed', isPlaying ? 'true' : 'false');
        guestToggleBtn.setAttribute('aria-label', isPlaying ? 'Jeda lagu di Speaker Host' : 'Putar lagu di Speaker Host');
      }
      if (dockStatePill && badgeText) {
        dockStatePill.textContent = badgeText;
      }
      if (dockPlayPauseBtn && guestToggleBtn) {
        var canControl = guestToggleBtn.style.display !== 'none';
        dockPlayPauseBtn.style.display = canControl ? '' : 'none';
        dockPlayPauseBtn.setAttribute('aria-pressed', isPlaying ? 'true' : 'false');
        dockPlayPauseBtn.setAttribute('aria-label', isPlaying ? 'Jeda lagu' : 'Putar lagu');
        dockPlayPauseBtn.title = isPlaying ? 'Jeda (Spasi)' : 'Putar (Spasi)';
      }
      if (dockNextBtn && voteSkipBtn) {
        dockNextBtn.disabled = !!voteSkipBtn.disabled;
        dockNextBtn.title = (voteSkipBtn.textContent || 'Skip Lagu').trim();
      }
    }

    function syncDockMeta() {
      if (nowThumb && dockThumb && nowThumb.src && dockThumb.src !== nowThumb.src) {
        dockThumb.src = nowThumb.src;
      }
      if (nowTitle && dockTitle) {
        var t = (nowTitle.textContent || '').trim();
        if (t && dockTitle.textContent !== t) {
          dockTitle.textContent = t;
          if (t !== 'Belum ada lagu diputar' && UiMotion && dockEl) {
            UiMotion.revealDock(dockEl);
          }
        }
      }
      if (nowArtist && dockArtist) {
        var a = (nowArtist.textContent || '').trim();
        if (a && dockArtist.textContent !== a) {
          dockArtist.textContent = a;
        }
      }
      syncPlaybackVisualState();
    }

    if (dockPlayPauseBtn && guestToggleBtn) {
      dockPlayPauseBtn.addEventListener('click', function () {
        triggerPlayBurst();
        guestToggleBtn.click();
      });
    }

    if (guestToggleBtn) {
      guestToggleBtn.addEventListener('click', function () {
        triggerPlayBurst();
      });
    }

    if (dockNextBtn && voteSkipBtn) {
      dockNextBtn.addEventListener('click', function () {
        if (!voteSkipBtn.disabled) voteSkipBtn.click();
      });
    }

    if (dockFocusHeroBtn) {
      dockFocusHeroBtn.addEventListener('click', function () {
        window.scrollTo({
          top: 0,
          behavior: UiMotion && UiMotion.prefersReducedMotion() ? 'auto' : 'smooth'
        });
      });
    }

    // Spacebar shortcut for quick Play/Pause when not typing in an input
    document.addEventListener('keydown', function (e) {
      if (e.code !== 'Space' || e.ctrlKey || e.metaKey || e.altKey) return;
      var tag = (document.activeElement && document.activeElement.tagName || '').toLowerCase();
      if (tag === 'input' || tag === 'textarea' || tag === 'select' || tag === 'button' || tag === 'a') return;
      if (!guestToggleBtn || guestToggleBtn.style.display === 'none') return;
      e.preventDefault();
      triggerPlayBurst();
      guestToggleBtn.click();
    });

    var metaObserver = new MutationObserver(syncDockMeta);
    if (nowThumb) metaObserver.observe(nowThumb, { attributes: true, attributeFilter: ['src'] });
    if (nowTitle) metaObserver.observe(nowTitle, { childList: true, characterData: true, subtree: true });
    if (nowArtist) metaObserver.observe(nowArtist, { childList: true, characterData: true, subtree: true });
    if (nowStateBadge) metaObserver.observe(nowStateBadge, { childList: true, characterData: true, subtree: true });
    if (guestToggleBtn) metaObserver.observe(guestToggleBtn, { attributes: true, attributeFilter: ['style'] });
    if (voteSkipBtn) metaObserver.observe(voteSkipBtn, { attributes: true, childList: true, characterData: true, subtree: true });
    syncDockMeta();

    // 7. Populate flanking HeroCoverflow slides from queue/explore covers + apply stagger on renders
    function updateCoverflowSides() {
      var imgs = document.querySelectorAll('#requestList .track-thumb, #autoradioList .track-thumb, #exploreContainer .explore-card img');
      var srcs = [];
      for (var i = 0; i < imgs.length && srcs.length < 4; i++) {
        var src = imgs[i].getAttribute('src');
        if (src && src.indexOf('data:image/svg') !== 0 && srcs.indexOf(src) === -1) {
          srcs.push(src);
        }
      }
      var slots = ['coverSlotM1', 'coverSlotP1', 'coverSlotM2', 'coverSlotP2'];
      for (var s = 0; s < slots.length; s++) {
        var imgEl = document.getElementById(slots[s]);
        if (imgEl && srcs[s] && imgEl.getAttribute('src') !== srcs[s]) {
          imgEl.setAttribute('src', srcs[s]);
        }
      }
    }

    function observeStagger(containerId, itemSelector, animateClass) {
      var container = document.getElementById(containerId);
      if (!container) return;
      var obs = new MutationObserver(function () {
        if (UiMotion) {
          UiMotion.applyStagger(container, itemSelector, 7);
        }
        container.querySelectorAll(itemSelector).forEach(function (item) {
          item.classList.add(animateClass);
        });
        updateCoverflowSides();
      });
      obs.observe(container, { childList: true, subtree: true });
    }

    observeStagger('exploreContainer', '.explore-card', 'ui-animate-card');
    observeStagger('searchResults', '.track-card', 'ui-animate-queue-row');
    observeStagger('requestList', '.track-card', 'ui-animate-queue-row');
    observeStagger('autoradioList', '.track-card', 'ui-animate-queue-row');

    // 8. Sync sidebar aria-pressed + directional page/tab transition & staggered cascade
    var viewStage = document.getElementById('guestViewStage');
    var tabButtons = Array.prototype.slice.call(
      document.querySelectorAll('#guestSidebar .ui-nav-item[data-tab]')
    );
    var tabOrder = ['search', 'explore', 'queue', 'activity', 'recap'];
    var activeTabIndex = 0;

    function syncTabAria() {
      tabButtons.forEach(function (item) {
        var active = item.classList.contains('active');
        item.classList.toggle('is-active', active);
        item.setAttribute('aria-pressed', active ? 'true' : 'false');
        if (active) {
          var idx = tabOrder.indexOf(item.getAttribute('data-tab') || '');
          if (idx !== -1) activeTabIndex = idx;
        }
      });
    }

    tabButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var nextTab = btn.getAttribute('data-tab') || '';
        var nextIdx = tabOrder.indexOf(nextTab);
        var direction = nextIdx !== -1 && nextIdx < activeTabIndex ? 'backward' : 'forward';

        window.requestAnimationFrame(function () {
          syncTabAria();
          if (!viewStage || (UiMotion && UiMotion.prefersReducedMotion())) return;

          viewStage.classList.remove('ui-view-enter');
          viewStage.setAttribute('data-direction', direction);
          void viewStage.offsetWidth;
          viewStage.classList.add('ui-view-enter');

          var visibleSec = viewStage.querySelector('.ui-section:not([style*="display: none"]):not([style*="display:none"])');
          if (visibleSec && UiMotion && UiMotion.cascadeEnter) {
            UiMotion.cascadeEnter(visibleSec, '.ui-section-head, .chips, .card', 'ui-animate-fade-up', 6);
            UiMotion.cascadeEnter(visibleSec, '.explore-card', 'ui-animate-card', 7);
            UiMotion.cascadeEnter(visibleSec, '.track-card, .track-row', 'ui-animate-queue-row', 7);
          }
        });
      });
    });
    syncTabAria();

    // Initial subtle entrance cascade on first load
    if (UiMotion && UiMotion.cascadeEnter) {
      UiMotion.cascadeEnter('.ui-shell-main', '.ui-coverflow, #guestViewStage', 'ui-animate-fade-up', 4);
    }

    // 9. Pager chevron buttons for horizontal chip strip scrolling
    document.querySelectorAll('[data-scroll-target]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var sel = btn.getAttribute('data-scroll-target');
        var dir = btn.getAttribute('data-scroll-dir') === 'prev' ? -240 : 240;
        var el = sel ? document.querySelector(sel) : null;
        if (el) {
          el.scrollBy({ left: dir, behavior: UiMotion && UiMotion.prefersReducedMotion() ? 'auto' : 'smooth' });
        }
      });
    });
  });
})();
