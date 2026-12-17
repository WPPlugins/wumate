(function($){
  // Filter Toggle (collapsible blocks) + remember per page load (in-page only)
  $(document).on('click', '.wumate-filter__toggle', function(){
    var $block = $(this).closest('.wumate-filter__block');
    $block.toggleClass('is-collapsed');
  });

  // Select2 init (if present)
  $(function(){
    if ($.fn.select2) {
      $('.wumate-filter__select[data-select2="1"]').select2({ width: '100%' });
    }
  });

  // AJAX filtering (progressive; respects Disable AJAX)
  function ajaxOn(){ return (window.WumateFilters && WumateFilters.ajax === 'yes'); }

  // Click on term links (non-Select2 UI)
  $(document).on('click', '.wumate-filter__list a', function(e){
    if (!ajaxOn()) return; // fallback to normal nav
    e.preventDefault();
    fetchReplace($(this).attr('href'));
  });

  // Change on Select2 multi
  $(document).on('change', '.wumate-filter__select', function(){
    if (!ajaxOn()) return;
    var tax = $(this).data('tax');
    var vals = $(this).val() || [];
    var url = new URL(window.location.href);
    if (vals.length) url.searchParams.set('wumate_tax_'+tax, vals.join(','));
    else url.searchParams.delete('wumate_tax_'+tax);
    fetchReplace(url.toString());
  });

  // Search form submit (our search widget)
  $(document).on('submit', '.wumate-filter-search', function(e){
    if (!ajaxOn()) return;
    e.preventDefault();
    var url = this.action + (this.action.indexOf('?')>-1?'&':'?') + $(this).serialize();
    fetchReplace(url);
  });

  function fetchReplace(url){
    var $wrap = $('.woocommerce .products').first();
    if (!$wrap.length) $wrap = $('.products').first();
    if (!$wrap.length) { window.location.href = url; return; }
    $wrap.addClass('wumate-loading');

    $.get(url).done(function(resp){
      var $html = $('<div>').append($.parseHTML(resp));
      var $newProducts = $html.find('.woocommerce .products').first();
      if (!$newProducts.length) $newProducts = $html.find('.products').first();
      var $newPag = $html.find('.woocommerce-pagination').first();

      if ($newProducts.length) $wrap.replaceWith($newProducts);
      if ($newPag.length && $('.woocommerce-pagination').length) {
        $('.woocommerce-pagination').replaceWith($newPag);
      }

      history.pushState({}, '', url);
    }).always(function(){
      $('.products.wumate-masonry').each(applyMasonry);
      $('.wumate-loading').removeClass('wumate-loading');
    });
  }

  // Masonry (CSS columns – graceful)
  function applyMasonry(){
    // Nothing required if CSS class is present (pure CSS columns)
  }

  $(function(){
    if ($('body').hasClass('wumate-has-masonry')) {
      $('.products').addClass('wumate-masonry');
    }
  });

})(jQuery);
