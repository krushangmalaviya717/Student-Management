        </main>
        <footer style="text-align: center; padding: 16px 12px; font-size: 12px; color: #888; border-top: 1px solid #edf2f7; margin-top: 32px;">
            &copy; <?= date('Y') ?> <?= e(get_setting('business_name', 'Devangi Sewing Classes')) ?> &bull; All Rights Reserved &bull; <span style="color: #10b981; font-weight: 600;">● System Active (v1.1.0)</span>
        </footer>
    </div>
</div>
<script>
(function () {
    var shell = document.getElementById('appShell');
    var toggle = document.getElementById('sidebarToggle');
    var closeBtn = document.getElementById('sidebarClose');
    var backdrop = document.getElementById('sidebarBackdrop');

    function closeSidebar() {
        if (shell) shell.classList.remove('sidebar-open');
    }

    if (toggle && shell) {
        toggle.addEventListener('click', function () {
            shell.classList.toggle('sidebar-open');
        });
    }
    if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
    if (backdrop) backdrop.addEventListener('click', closeSidebar);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeSidebar();
    });

    // Enforce whole-integer amounts and prevent accidental mouse-wheel changes on number inputs
    document.querySelectorAll('input[type="number"]').forEach(function (numInp) {
        numInp.addEventListener('wheel', function () {
            if (document.activeElement === numInp) {
                numInp.blur();
            }
        }, { passive: true });
        if (numInp.getAttribute('step') === '1') {
            numInp.addEventListener('keydown', function (e) {
                if (e.key === '.' || e.key === ',') {
                    e.preventDefault();
                }
            });
            numInp.addEventListener('input', function () {
                if (this.value && this.value.indexOf('.') !== -1) {
                    this.value = String(Math.round(parseFloat(this.value) || 0));
                }
            });
        }
    });

    // Global Live Search (debounced fetch + partial DOM swap, preserves input focus)
    var searchInputs = document.querySelectorAll('input[data-live-search]');
    searchInputs.forEach(function (inp) {
        var form = inp.closest('form');
        var target = document.getElementById('liveSearchResults');
        if (!form || !target) return;

        var timer = null;
        var activeCtrl = null;

        inp.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                if (activeCtrl) activeCtrl.abort();
                activeCtrl = new AbortController();

                var fd = new FormData(form);
                var params = new URLSearchParams();
                fd.forEach(function (val, key) {
                    if (key !== 'page') params.append(key, val);
                });

                var action = form.getAttribute('action') || window.location.pathname;
                if (action === '?') action = window.location.pathname;
                var url = action + (action.indexOf('?') === -1 ? '?' : '&') + params.toString();

                target.style.opacity = '0.6';
                target.style.transition = 'opacity 0.12s ease';

                fetch(url, { signal: activeCtrl.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(function (r) { return r.text(); })
                    .then(function (html) {
                        var doc = new DOMParser().parseFromString(html, 'text/html');
                        var newTarget = doc.getElementById('liveSearchResults');
                        if (newTarget) {
                            target.innerHTML = newTarget.innerHTML;
                        }
                        var curTotal = document.getElementById('liveSearchTotal');
                        var newTotal = doc.getElementById('liveSearchTotal');
                        if (curTotal && newTotal) {
                            curTotal.innerHTML = newTotal.innerHTML;
                        }
                        if (window.history && window.history.replaceState) {
                            window.history.replaceState(null, '', url);
                        }
                    })
                    .catch(function (err) {
                        if (err.name !== 'AbortError') console.error('Live search error:', err);
                    })
                    .finally(function () {
                        target.style.opacity = '1';
                    });
            }, 250);
        });
    });
})();
</script>
<?php if (function_exists('is_logged_in') && is_logged_in() && get_setting('daily_report_last_sent_date', '') !== date('Y-m-d')):
    $nowTs = time();
    $targetTs = strtotime(date('Y-m-d') . ' 19:10:02');
    $delayMs = max(0, ($targetTs - $nowTs) * 1000);
?>
<script>
(function () {
    var delayMs = <?= (int)$delayMs ?>;
    var cronUrl = <?= json_encode(url('api/daily_report_cron.php')) ?>;
    function triggerDailyClosingReport() {
        fetch(cronUrl, { method: 'POST', credentials: 'same-origin' }).catch(function () {});
    }
    if (delayMs === 0) {
        triggerDailyClosingReport();
    } else if (delayMs <= 43200000) {
        setTimeout(triggerDailyClosingReport, delayMs);
    }
})();
</script>
<?php endif; ?>
</body>
</html>
