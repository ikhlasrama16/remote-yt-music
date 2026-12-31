/*
 * Remote YT Music - Thin UI Motion & Shell Helper
 * Provides capped list stagger, accessible View Transitions with focus routing,
 * player dock entrance trigger, and keyboard-safe mobile sidebar drawer control.
 */
(function (global) {
  'use strict';

  var REDUCED_MOTION_QUERY = '(prefers-reduced-motion: reduce)';

  function prefersReducedMotion() {
    return !!(global.matchMedia && global.matchMedia(REDUCED_MOTION_QUERY).matches);
  }

  function focusElement(target) {
    if (!target) return;
    var el = typeof target === 'string' ? document.querySelector(target) : target;
    if (!el || typeof el.focus !== 'function') return;
    if (!el.hasAttribute('tabindex') && el.tabIndex < 0) {
      el.setAttribute('tabindex', '-1');
    }
    el.focus({ preventScroll: true });
  }

  /**
   * Assigns capped --i custom property for staggered CSS reveals.
   */
  function applyStagger(container, itemSelector, maxStagger) {
    var root = typeof container === 'string' ? document.querySelector(container) : container;
    if (!root) return;
    var cap = typeof maxStagger === 'number' ? maxStagger : 7;
    var items = root.querySelectorAll(itemSelector);
    for (var i = 0; i < items.length; i++) {
      items[i].style.setProperty('--i', String(Math.min(i, cap)));
    }
  }

  /**
   * Runs a directional view update using View Transitions API when supported,
   * falling back to CSS .ui-view-enter wipe and always routing focus for a11y.
   */
  function runViewTransition(updateDOM, options) {
    var opts = options || {};
    var direction = opts.direction === 'backward' ? 'backward' : 'forward';
    var stage = typeof opts.stage === 'string' ? document.querySelector(opts.stage) : opts.stage;

    if (prefersReducedMotion() || typeof document.startViewTransition !== 'function') {
      updateDOM();
      if (!prefersReducedMotion() && stage) {
        stage.classList.remove('ui-view-enter');
        stage.setAttribute('data-direction', direction);
        void stage.offsetWidth;
        stage.classList.add('ui-view-enter');
      }
      focusElement(opts.focusTarget);
      return Promise.resolve();
    }

    var transition;
    try {
      transition = document.startViewTransition({
        update: updateDOM,
        types: [direction]
      });
    } catch (_) {
      transition = document.startViewTransition(updateDOM);
    }

    return transition.finished.finally(function () {
      focusElement(opts.focusTarget);
    });
  }

  /**
   * Triggers the bottom player dock entrance animation once when becoming active.
   */
  function revealDock(dockEl) {
    var el = typeof dockEl === 'string' ? document.querySelector(dockEl) : dockEl;
    if (!el || el.getAttribute('data-dock-revealed') === 'true') return;
    el.setAttribute('data-dock-revealed', 'true');
    if (prefersReducedMotion()) return;
    el.setAttribute('data-state', 'entering');
    var clearState = function () {
      el.removeAttribute('data-state');
      el.removeEventListener('animationend', clearState);
    };
    el.addEventListener('animationend', clearState);
  }

  /**
   * Wires an accessible mobile slide-over sidebar drawer (Escape + backdrop + focus return).
   */
  function bindDrawer(config) {
    if (!config) return null;
    var sidebar = typeof config.sidebar === 'string' ? document.querySelector(config.sidebar) : config.sidebar;
    var backdrop = typeof config.backdrop === 'string' ? document.querySelector(config.backdrop) : config.backdrop;
    var openBtn = typeof config.openBtn === 'string' ? document.querySelector(config.openBtn) : config.openBtn;
    if (!sidebar) return null;

    var isOpen = false;

    function setOpen(next) {
      isOpen = !!next;
      sidebar.setAttribute('data-open', isOpen ? 'true' : 'false');
      if (backdrop) {
        backdrop.setAttribute('data-open', isOpen ? 'true' : 'false');
      }
      if (openBtn) {
        openBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      }
      if (isOpen) {
        var firstFocusable = sidebar.querySelector('a[href], button:not(:disabled), [tabindex="0"]');
        focusElement(firstFocusable || sidebar);
      } else if (openBtn) {
        focusElement(openBtn);
      }
    }

    if (openBtn) {
      openBtn.addEventListener('click', function () {
        setOpen(!isOpen);
      });
    }

    if (backdrop) {
      backdrop.addEventListener('click', function () {
        if (isOpen) setOpen(false);
      });
    }

    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && isOpen) {
        setOpen(false);
      }
    });

    if (Array.isArray(config.closeOnClickSelectors)) {
      config.closeOnClickSelectors.forEach(function (selector) {
        sidebar.addEventListener('click', function (event) {
          if (isOpen && event.target && event.target.closest(selector)) {
            setOpen(false);
          }
        });
      });
    }

    if (global.matchMedia) {
      var desktopMq = global.matchMedia('(min-width: 768px)');
      var onMediaChange = function (e) {
        if (e.matches && isOpen) {
          setOpen(false);
        }
      };
      if (typeof desktopMq.addEventListener === 'function') {
        desktopMq.addEventListener('change', onMediaChange);
      } else if (typeof desktopMq.addListener === 'function') {
        desktopMq.addListener(onMediaChange);
      }
    }

    return {
      open: function () { setOpen(true); },
      close: function () { setOpen(false); },
      toggle: function () { setOpen(!isOpen); }
    };
  }

  /**
   * Assigns directional transition type on cross-document navigation (index.php <-> host.php)
   * and triggers a subtle initial cascade on page reveal.
   */
  function getPageOrder(urlStr) {
    if (!urlStr) return 0;
    return urlStr.indexOf('host.php') !== -1 ? 1 : 0;
  }

  if ('onpagereveal' in global) {
    global.addEventListener('pagereveal', function (event) {
      if (!event.viewTransition) return;
      if (event.viewTransition.ready && typeof event.viewTransition.ready.catch === 'function') {
        event.viewTransition.ready.catch(function () {});
      }
      if (event.viewTransition.finished && typeof event.viewTransition.finished.catch === 'function') {
        event.viewTransition.finished.catch(function () {});
      }
      if (prefersReducedMotion()) return;
      var direction = 'forward';
      if (global.navigation && global.navigation.activation) {
        var fromUrl = global.navigation.activation.from ? global.navigation.activation.from.url : '';
        var toUrl = global.navigation.activation.entry ? global.navigation.activation.entry.url : '';
        if (getPageOrder(toUrl) < getPageOrder(fromUrl)) {
          direction = 'backward';
        }
      }
      if (event.viewTransition.types && typeof event.viewTransition.types.add === 'function') {
        event.viewTransition.types.add(direction);
      }
    });
  }

  /**
   * Triggers a crisp staggered entrance on a set of elements inside a container.
   */
  function cascadeEnter(container, selector, animClass, maxStagger) {
    if (prefersReducedMotion()) return;
    var root = typeof container === 'string' ? document.querySelector(container) : container;
    if (!root) return;
    var cls = animClass || 'ui-animate-fade-up';
    applyStagger(root, selector, typeof maxStagger === 'number' ? maxStagger : 7);
    var nodes = root.querySelectorAll(selector);
    for (var i = 0; i < nodes.length; i++) {
      nodes[i].classList.remove(cls);
      void nodes[i].offsetWidth;
      nodes[i].classList.add(cls);
    }
  }

  global.UiMotion = {
    prefersReducedMotion: prefersReducedMotion,
    applyStagger: applyStagger,
    cascadeEnter: cascadeEnter,
    runViewTransition: runViewTransition,
    revealDock: revealDock,
    bindDrawer: bindDrawer
  };
})(window);
