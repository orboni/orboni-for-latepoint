/*
 * Orboni for LatePoint: once a crypto booking is saved, its confirmation step
 * carries the Orboni payment page to go to (data-orboni-latepoint-redirect);
 * the browser goes there. A confirmation reopened later carries none.
 */
(function ($) {
    'use strict';

    function follow(root) {
        var $box = $(root).find('[data-orboni-latepoint-redirect]').first();
        var url = $box.length ? String($box.attr('data-orboni-latepoint-redirect') || '') : '';
        if (url.indexOf('https://') === 0 || url.indexOf('http://') === 0) {
            $box.removeAttr('data-orboni-latepoint-redirect');
            window.location.assign(url);
        }
    }

    $(function () {
        $('body').on('latepoint:initStep:confirmation', '.latepoint-booking-form-element', function () {
            follow(this);
        });
    });
}(jQuery));
