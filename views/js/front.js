/**
 * Los transportistas se filtran siempre en el servidor. Esto solo coloca el aviso en
 * OnePageCheckoutPS, que recarga los transportistas por AJAX y puede no pintar los hooks.
 */
(function () {
    'use strict';

    if (typeof window.restrictshipping_notice_url === 'undefined') {
        return;
    }

    function start() {
        var $ = window.jQuery;
        if (!$ || !document.getElementById('onepagecheckoutps')) {
            return;
        }

        var timer = null;
        var request = null;

        function place(html) {
            var $step = $('#onepagecheckoutps_step_two');
            if (!$step.length) {
                return;
            }
            // Deja un único aviso, siempre el último recibido
            $('#onepagecheckoutps .restrictshipping-notice').remove();
            if (html) {
                $step.prepend(html);
            }
        }

        function load() {
            if (request) {
                request.abort();
            }
            // global: false para que esta petición no vuelva a lanzar ajaxComplete
            request = $.ajax({
                url: window.restrictshipping_notice_url,
                dataType: 'json',
                cache: false,
                global: false
            }).done(function (data) {
                place(data && data.html ? data.html : '');
            }).always(function () {
                request = null;
            });
        }

        function schedule() {
            clearTimeout(timer);
            timer = setTimeout(load, 300);
        }

        // Eventos propios de OnePageCheckoutPS
        $(document).on('opc-load-carrier:completed opc-update-carrier:completed', schedule);

        // Respaldo para las versiones que no lanzan esos eventos
        $(document).ajaxComplete(function (event, xhr, settings) {
            var text = String(settings.url || '') + '&' + (typeof settings.data === 'string' ? settings.data : '');
            if (/loadCarrier|updateCarrier/i.test(text)) {
                schedule();
            }
        });

        schedule();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
