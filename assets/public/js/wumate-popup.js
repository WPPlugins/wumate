(function () {
  'use strict';

  // Selector that matches both generic .wumate-popup elements and any element
  // that opts into the engine via the data attribute (e.g. the cart panel).
  var POPUP_SEL = '.wumate-popup, [data-wumate-popup]';
  // Open popups only. (POPUP_SEL + '.is-open' would read as
  // ".wumate-popup, [data-wumate-popup].is-open" and match closed popups.)
  var OPEN_SEL = '.wumate-popup.is-open, [data-wumate-popup].is-open';

  var WumatePopup = {

    open: function (el) {
      if (!el) return;
      // Already open: keep its opener and focus trap (opening twice would
      // add a second trap and forget where focus came from).
      if (el.classList.contains('is-open')) return;
      // Remember the opener so focus can return to it on close.
      el._wumateOpener = document.activeElement;
      el.setAttribute('aria-hidden', 'false');
      el.classList.add('is-open');
      document.body.classList.add('wumate-popup-open');
      this._trapFocus(el);
    },

    close: function (el) {
      if (!el) return;
      el.setAttribute('aria-hidden', 'true');
      el.classList.remove('is-open');
      this._releaseFocus(el);
      if (el._wumateOpener && el._wumateOpener.focus && document.contains(el._wumateOpener)) {
        el._wumateOpener.focus();
      }
      el._wumateOpener = null;
      // Only remove body lock when no other popup is still open.
      if (!document.querySelector(OPEN_SEL)) {
        document.body.classList.remove('wumate-popup-open');
      }
    },

    // Visible, enabled focusable elements, read again on every Tab because
    // popup contents change while open (cross-sells load, cart panel updates).
    _focusable: function (el) {
      var nodes = el.querySelectorAll(
        'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
      );
      return Array.prototype.filter.call(nodes, function (n) {
        return n.getClientRects().length > 0 && window.getComputedStyle(n).visibility !== 'hidden';
      });
    },

    _trapFocus: function (el) {
      var self  = this;
      var items = this._focusable(el);

      // Move focus into the popup.
      if (items.length) items[0].focus();

      // On the document, so Tab is kept in the popup even when focus is
      // outside it (e.g. its focused element was replaced).
      el._wumateTabHandler = function (e) {
        if (!document.contains(el)) {
          // Replaced in the page (e.g. by cart fragments): stop trapping.
          document.removeEventListener('keydown', el._wumateTabHandler);
          return;
        }
        if (e.key !== 'Tab' || !el.classList.contains('is-open')) return;
        var list = self._focusable(el);
        if (!list.length) {
          e.preventDefault();
          return;
        }
        var first  = list[0];
        var last   = list[list.length - 1];
        var active = document.activeElement;
        if (!el.contains(active)) {
          e.preventDefault();
          (e.shiftKey ? last : first).focus();
        } else if (e.shiftKey && active === first) {
          e.preventDefault();
          last.focus();
        } else if (!e.shiftKey && active === last) {
          e.preventDefault();
          first.focus();
        }
      };

      document.addEventListener('keydown', el._wumateTabHandler);
    },

    _releaseFocus: function (el) {
      if (el._wumateTabHandler) {
        document.removeEventListener('keydown', el._wumateTabHandler);
        el._wumateTabHandler = null;
      }
    },
  };

  // ESC closes the topmost open popup/panel.
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var open = document.querySelector(OPEN_SEL);
    if (open) WumatePopup.close(open);
  });

  // Delegate close-trigger clicks — elements marked with [data-wumate-popup-close]
  // find their nearest popup ancestor and close it.
  document.addEventListener('click', function (e) {
    var trigger = e.target.closest('[data-wumate-popup-close]');
    if (!trigger) return;
    var popup = trigger.closest(POPUP_SEL);
    if (popup) WumatePopup.close(popup);
  });

  // Open triggers: any element with data-wumate-popup-open="<popup id>".
  document.addEventListener('click', function (e) {
    var trigger = e.target.closest ? e.target.closest('[data-wumate-popup-open]') : null;
    if (!trigger) return;
    var popup = document.getElementById(trigger.getAttribute('data-wumate-popup-open'));
    if (!popup) return;
    e.preventDefault();
    WumatePopup.open(popup);
    popup._wumateOpener = trigger; // return focus here on close (Safari does not focus clicked buttons)
  });

  window.WumatePopup = WumatePopup;
})();
