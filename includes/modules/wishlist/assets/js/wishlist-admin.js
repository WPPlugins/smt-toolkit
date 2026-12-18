/* global SMTTOOL_WL_ADMIN */
(function ($) {
    'use strict';

    var cfg = window.SMTTOOL_WL_ADMIN || {};

    /* ------------------------------------------------------------------
     * Sidebar tab switching (mirrors social-admin.js pattern)
     * ------------------------------------------------------------------ */

    $('.smt-settings-nav a').on('click', function (e) {
        e.preventDefault();
        var tab = $(this).data('tab');

        $(this).closest('.smt-settings-nav').find('a').removeClass('active');
        $(this).addClass('active');

        $('.smt-settings-tab').removeClass('active');
        $('.smt-settings-tab[data-tab="' + tab + '"]').addClass('active');
    });

    /* ------------------------------------------------------------------
     * Toggle "Max wishlists" row when multi-wishlist switch changes
     * ------------------------------------------------------------------ */

    $('#smt-wl-multi').on('change', function () {
        $('#smt-wl-max-row').toggle(this.checked);
    });

    /* ------------------------------------------------------------------
     * Save settings via AJAX
     * ------------------------------------------------------------------ */

    $('#smt-wl-settings-form').on('submit', function (e) {
        e.preventDefault();

        var $notice = $('.smt-wl-notice');
        var $btn    = $('.smt-wl-save-btn')
            .prop('disabled', true)
            .text(cfg.i18n.saving || 'Saving...');

        $.post(cfg.ajaxurl, {
            action:              'smttool_wl_save_settings',
            nonce:               cfg.nonce,
            auto_remove_on_cart: $('[name=auto_remove_on_cart]').is(':checked') ? 1 : 0,
            allow_comments:      $('[name=allow_comments]').is(':checked') ? 1 : 0,
            enable_share_link:   $('[name=enable_share_link]').is(':checked') ? 1 : 0,
            social_share:        $('[name=social_share]').is(':checked') ? 1 : 0,
            multi_wishlist:          $('[name=multi_wishlist]').is(':checked') ? 1 : 0,
            max_wishlists:           $('[name=max_wishlists]').val() || 3,
            wishlist_page_id:        $('[name=wishlist_page_id]').val() || '',
            disable_frontend_styles: $('[name=disable_frontend_styles]').is(':checked') ? 1 : 0,
        }, function (res) {
            $btn.prop('disabled', false).text(cfg.i18n.save || 'Save Settings');

            $notice
                .removeClass('is-error')
                .show()
                .html('<p>' + ( res.success
                    ? ( cfg.i18n.saved || 'Saved!' )
                    : ( cfg.i18n.error || 'Error.' ) ) + '</p>');

            if ( ! res.success ) {
                $notice.addClass('is-error');
            }

            setTimeout(function () { $notice.fadeOut(); }, 3000);
        }).fail(function () {
            $btn.prop('disabled', false).text(cfg.i18n.save || 'Save Settings');
            $notice.addClass('is-error').show().html('<p>' + (cfg.i18n.error || 'Error.') + '</p>');
        });
    });

}(jQuery));
