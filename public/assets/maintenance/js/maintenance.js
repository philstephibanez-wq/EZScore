/* jQuery is bundled locally; the page does not require JavaScript to render. */
(function () {
    'use strict';
    if (!window.jQuery) { return; }
    window.jQuery(function ($) {
        $('.maintenance-card').attr('data-ui-ready', 'true');
    });
}());
