/**
 * Yerel giriş sayfasına Microsoft ile giriş düğmesi ekler.
 */
(function () {
    'use strict';

    function mount() {
        var form = document.getElementById('login');
        if (!form || document.querySelector('.wam-ms-login')) {
            return;
        }
        var root = (typeof M !== 'undefined' && M.cfg && M.cfg.wwwroot) ? M.cfg.wwwroot : '';
        var link = document.createElement('a');
        link.className = 'wam-ms-login';
        link.href = root + '/local/wamakademi/microsoft_start.php';
        link.textContent = 'Microsoft ile giriş';
        form.appendChild(link);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount);
    } else {
        mount();
    }
})();
