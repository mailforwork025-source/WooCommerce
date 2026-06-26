(function ($) {
    'use strict';

    var timerInterval = null;

    function initTimer() {
        var $timer = $('#bc-sr-reservation-timer');
        if (!$timer.length) return;

        var expiresStr = $timer.data('expires');
        if (!expiresStr) return;

        var expiresAt = new Date(expiresStr.replace(' ', 'T') + 'Z').getTime();
        if (isNaN(expiresAt)) {
            expiresAt = new Date(expiresStr).getTime();
        }

        var warningSecs = (bcSrConfig.warningSecs || 120) * 1000;

        function updateCountdown() {
            var now = Date.now();
            var remaining = expiresAt - now;

            if (remaining <= 0) {
                $timer.addClass('bc-sr-expired');
                $timer.find('.bc-sr-countdown').text('EXPIRED');
                clearInterval(timerInterval);
                showExpiredNotice();
                return;
            }

            if (remaining <= warningSecs) {
                $timer.addClass('bc-sr-warning');
            }

            var mins = Math.floor(remaining / 60000);
            var secs = Math.floor((remaining % 60000) / 1000);
            $timer.find('.bc-sr-countdown').text(
                String(mins).padStart(2, '0') + ':' + String(secs).padStart(2, '0')
            );
        }

        updateCountdown();
        timerInterval = setInterval(updateCountdown, 1000);
    }

    function showExpiredNotice() {
        if ($('.bc-sr-expired-notice').length) return;

        var notice = $('<div class="woocommerce-error bc-sr-expired-notice">' +
            bcSrConfig.expiredMsg + '</div>');
        $('#bc-sr-reservation-timer').after(notice);
    }

    $(document).ready(function () {
        initTimer();
    });
})(jQuery);
