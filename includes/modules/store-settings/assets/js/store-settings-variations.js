/**
 * SMT Store - Show Quick View on Select Options
 * Intercepts "Select options" clicks on variable products in archive/widget pages
 * and opens the Ajax Engine Quick View modal instead of navigating to the product page.
 * Does nothing if the Quick View module is not active (window.SMTTOOL_QUICK_VIEW absent).
 */
(function ($) {
    'use strict';

    $(document).on(
        'click',
        '.products .product .button.product_type_variable, .widget .product_list_widget a.button.product_type_variable',
        function (e) {
            // Bail if Quick View is not loaded
            if (!window.SMTTOOL_QUICK_VIEW || !window.SMTTOOL_QUICK_VIEW.rest_url) return;

            var $btn      = $(this);
            var $li       = $btn.closest('li.product, .product');
            var productId = parseInt($li.data('product_id') || $li.find('[data-product_id]').data('product_id'), 10);

            if (!productId) return;

            e.preventDefault();
            e.stopPropagation();

            // Synthesize a Quick View button click - ajax-quick-view.js delegates on this selector
            var $tmp = $('<button class="smt-quick-view-btn">')
                .attr('data-product-id', productId)
                .css({ position: 'absolute', visibility: 'hidden' })
                .appendTo('body');
            $tmp.trigger('click');
            $tmp.remove();
        }
    );

})(jQuery);
