(function ($) {

  function openPanel() {
    if (!(window.WumateCartPanel && parseInt(WumateCartPanel.enabled, 10))) return;
    var el = document.getElementById('wumate-cart-panel');
    if (!el) return;
    // One overlay at a time: an open popup (e.g. cross-sells, which has its
    // own "View cart" link) keeps the panel closed.
    if (document.querySelector('.wumate-popup.is-open')) return;
    WumatePopup.open(el);
  }

  // Opening after an add to cart. In the cross-sell "Popup" mode the popup
  // is the one thing that opens (wumate-xsell.js opens this panel itself
  // when it has nothing to show).
  function autoOpen() {
    if (window.WumateXsellPopupMode) return;
    openPanel();
  }
  window.WumateCartPanelOpen = openPanel;

  function closePanel() {
    var el = document.getElementById('wumate-cart-panel');
    if (!el) return;
    WumatePopup.close(el);
  }

  function getFragments(resp) {
    // WordPress returns {success:true, data:{...}}
    var data = (resp && resp.data) ? resp.data : resp;
    return (data && data.fragments) ? data.fragments : null;
  }

  // The open panel is replaced by its fragment: remember what is needed to
  // hand the new one over as it was (open, the opener to return focus to,
  // and the focused control of the same cart line).
  function panelState() {
    var el = document.getElementById('wumate-cart-panel');
    if (!el || !el.classList.contains('is-open')) return null;
    var active = document.activeElement;
    var item   = active && el.contains(active) && active.closest ? active.closest('.wumate-cp-item') : null;
    var cls    = active && el.contains(active) ? String(active.className || '').split(' ')[0] : '';
    return { opener: el._wumateOpener, key: item ? item.getAttribute('data-key') : '', cls: cls };
  }

  function restorePanel(state) {
    var el = document.getElementById('wumate-cart-panel');
    if (!state || !el) return;
    // The fragment may replace the whole panel (closed markup) or only its
    // contents (panel stays open); either way focus goes back to the control.
    if (!el.classList.contains('is-open')) {
      WumatePopup.open(el);
      el._wumateOpener = state.opener;
    }
    var target = null;
    if (state.cls) {
      var scope = state.key ? el.querySelector('.wumate-cp-item[data-key="' + state.key + '"]') : el;
      target = scope ? scope.querySelector('.' + state.cls) : null;
    }
    if (!target && state.cls && WumatePopup._focusable) {
      target = WumatePopup._focusable(el)[0] || null; // e.g. that line was removed
    }
    if (target && target.focus) target.focus();
  }

  function replacePanelFromFragments(fragments, cartChanged) {
    if (!fragments) return;

    var state = panelState();

    // Every fragment: this panel plus the theme's header cart / mini-cart
    // and count, so all of them show the same cart.
    $.each(fragments, function (sel, html) {
      try { $(sel).replaceWith(html); } catch (e) {}
    });

    restorePanel(state);

    // Changed from the panel: let WooCommerce and other plugins (e.g. the
    // live free shipping bar) react, as after a mini-cart change.
    if (cartChanged) {
      $(document.body).trigger('wc_fragments_refreshed');
    }
  }

  function ajaxUrl() {
    return (window.WumateCartPanel && WumateCartPanel.ajax_url) || '';
  }

  function panelNonce() {
    return (window.WumateCartPanel && WumateCartPanel.nonce) || '';
  }

  /* ===============
   * Open after non-AJAX add to cart (single product reload)
   * =============== */
  try {
    var params = new URLSearchParams(window.location.search);
    if ((window.WumateCartPanel && parseInt(WumateCartPanel.enabled, 10)) && (parseInt(WumateCartPanel.addedNow, 10) || params.get('added-to-cart') || params.get('add-to-cart'))) {
      setTimeout(autoOpen, 250);
    }
  } catch (e) {}

  /* ===============
   * Custom shortcode button add to cart
   * =============== */
  $(document).on('click', '.wumate-atc-btn', function (e) {
    var $btn = $(this);
    var pid = $btn.data('product-id');
    var nonce = $btn.data('nonce');

    if (!pid || !nonce) return;

    e.preventDefault();
    $btn.prop('disabled', true);

    $.post(ajaxUrl(), {
      action: 'wumate_add_to_cart',
      product_id: pid,
      nonce: nonce
    }).done(function (resp) {
      if (!resp || !resp.success) {
        // e.g. product out of stock: show WooCommerce's own message.
        fallback();
        return;
      }

      var fragments = getFragments(resp);
      replacePanelFromFragments(fragments);

      var data = resp.data || resp;
      if (data.showPanel) autoOpen();

      // Let other modules react (e.g. the cross-sell popup).
      $(document.body).trigger('wumate_added_to_cart', [pid]);

    }).fail(fallback).always(function () {
      $btn.prop('disabled', false);
    });

    // Stale nonce (cached page) or other failure: plain add-to-cart request.
    function fallback() {
      var url = $btn.data('fallback');
      if (url) window.location.href = url;
    }
  });

  /* ===============
   * Remove item
   * =============== */
  // After the panel is rebuilt the next line's button slides under the
  // pointer; its hover style waits until the mouse actually moves.
  function settle() {
    var el = document.getElementById('wumate-cart-panel');
    if (!el) return;
    el.classList.add('wumate-cp-settling');
    var done = function () {
      el.classList.remove('wumate-cp-settling');
      el.removeEventListener('mousemove', done);
    };
    el.addEventListener('mousemove', done);
  }

  $(document).on('click', '.wumate-cp-remove', function () {
    var $item = $(this).closest('.wumate-cp-item');
    var key   = $item.data('key');
    if (!key || $item.hasClass('is-removing')) return;

    // Show at once which line is going (and ignore repeat clicks).
    $item.addClass('is-removing').attr('aria-busy', 'true');

    $.post(ajaxUrl(), {
      action: 'wumate_remove_cart_item',
      nonce: panelNonce(),
      cart_item_key: key
    }).done(function (resp) {
      if (!resp || !resp.success) {
        $item.removeClass('is-removing').removeAttr('aria-busy');
        return;
      }

      var fragments = getFragments(resp);
      replacePanelFromFragments(fragments, true);
      settle();
      openPanel();
    }).fail(function (xhr) {
      $item.removeClass('is-removing').removeAttr('aria-busy');
      panelError(xhr);
    });
  });

  // Message from a refused change (e.g. a product inside a bundle), shown
  // above the panel footer for a few seconds.
  var errorTimer = null;
  function panelError(xhr) {
    var msg = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
    var $footer = $('#wumate-cart-panel .wumate-cart-panel__footer');
    if (!msg || !$footer.length) return;
    var $el = $('#wumate-cart-panel .wumate-cp-error');
    if (!$el.length) $el = $('<p class="wumate-cp-error" role="alert"></p>').insertBefore($footer);
    $el.text(msg);
    clearTimeout(errorTimer);
    errorTimer = setTimeout(function () { $el.remove(); }, 5000);
  }

  /* ===============
   * Qty plus / minus
   * =============== */
  // The number changes at once; the request goes when clicking stops, one
  // request at a time (WooCommerce saves the whole cart session per request,
  // so overlapping requests could undo each other's change).
  var qtyPending = {};   // cart item key → quantity still to send
  var qtyBusy = false;
  var qtyTimer = null;

  function hasPendingQty() {
    for (var k in qtyPending) {
      if (Object.prototype.hasOwnProperty.call(qtyPending, k)) return true;
    }
    return false;
  }

  function flushQty() {
    if (qtyBusy) return;
    var key = null;
    for (var k in qtyPending) {
      if (Object.prototype.hasOwnProperty.call(qtyPending, k)) { key = k; break; }
    }
    if (key === null) return;
    var qty = qtyPending[key];
    delete qtyPending[key];
    qtyBusy = true;

    $.post(ajaxUrl(), {
      action: 'wumate_update_cart_qty',
      nonce: panelNonce(),
      cart_item_key: key,
      qty: qty
    }).done(function (resp) {
      // A newer change is queued: its response carries the final cart, and
      // the panel keeps showing the numbers already clicked.
      if (hasPendingQty()) return;
      if (!resp || !resp.success) {
        refreshFragments(); // show the cart as it really is
        return;
      }
      replacePanelFromFragments(getFragments(resp), true);
      openPanel();
    }).fail(function (xhr) {
      if (!hasPendingQty()) refreshFragments();
      panelError(xhr);
    }).always(function () {
      qtyBusy = false;
      flushQty();
    });
  }

  $(document).on('click', '.wumate-cp-qty-plus, .wumate-cp-qty-minus', function () {
    var $item = $(this).closest('.wumate-cp-item');
    var key = $item.data('key');
    if (!key) return;

    var $input = $item.find('.wumate-cp-qty-input');
    var current = parseInt($input.val(), 10) || 1;
    var qty = $(this).hasClass('wumate-cp-qty-plus') ? current + 1 : Math.max(1, current - 1);
    if (qty === current) return;

    $input.val(qty);
    qtyPending[key] = qty;
    clearTimeout(qtyTimer);
    qtyTimer = setTimeout(flushQty, 250);
  });

  // A typed quantity is saved the same way.
  $(document).on('change', '.wumate-cp-qty-input', function () {
    var key = $(this).closest('.wumate-cp-item').data('key');
    if (!key) return;
    var qty = Math.max(1, parseInt($(this).val(), 10) || 1);
    $(this).val(qty);
    qtyPending[key] = qty;
    clearTimeout(qtyTimer);
    qtyTimer = setTimeout(flushQty, 250);
  });

  /* ===============
   * Default WooCommerce AJAX add to cart
   * =============== */
  // WooCommerce has already applied the returned fragments (panel included)
  // when added_to_cart fires; open after its own handlers ran.
  $(document.body).on('added_to_cart', function () {
    if (!(window.WumateCartPanel && parseInt(WumateCartPanel.enabled, 10))) return;
    setTimeout(autoOpen, 0);
  });

  /* ===============
   * Product Button block (block themes) / other Store API adds: no
   * fragments come back, so fetch them, then open the panel.
   * =============== */
  function refreshFragments() {
    var url = window.WumateCartPanel && WumateCartPanel.fragments_url;
    if (!url) return $.Deferred().reject().promise();
    return $.post(url, { time: Date.now() }).then(function (resp) {
      if (resp && resp.fragments) {
        replacePanelFromFragments(resp.fragments, true);
      }
      return resp;
    });
  }

  document.body.addEventListener('wc-blocks_added_to_cart', function () {
    refreshFragments().always(function () {
      if (window.WumateCartPanel && parseInt(WumateCartPanel.enabled, 10)) autoOpen();
    });
  });
  document.body.addEventListener('wc-blocks_removed_from_cart', function () {
    refreshFragments();
  });

  // ESC key, overlay click, and close button click are handled globally
  // by wumate-popup.js via [data-wumate-popup-close] and the keydown delegate.

})(jQuery);
