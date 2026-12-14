<?php if (is_student_logged_in()): ?>
</div> <!-- End container-app -->

<!-- Mobile Bottom Navigation Bar -->
<nav class="mobile-bottom-nav" aria-label="Primary Navigation">
    <a href="/public/student/dashboard.php" class="nav-item <?= ($activePage === 'dashboard') ? 'active' : '' ?>">
        <i class="bi bi-grid-fill"></i>
        <span>હોમ</span>
    </a>
    <a href="/public/student/notices.php" class="nav-item position-relative <?= ($activePage === 'notices') ? 'active' : '' ?>">
        <i class="bi bi-bell-fill"></i>
        <?php if (!empty($hasUnreadNotices)): ?>
            <span class="ds-nav-dot" aria-label="Unread notices"></span>
        <?php endif; ?>
        <span>સૂચના</span>
    </a>
    <a href="/public/student/fees.php" class="nav-item <?= ($activePage === 'fees') ? 'active' : '' ?>">
        <i class="bi bi-wallet2"></i>
        <span>ફી</span>
    </a>
    <a href="/public/student/profile.php" class="nav-item <?= ($activePage === 'profile') ? 'active' : '' ?>">
        <i class="bi bi-person-fill"></i>
        <span>પ્રોફાઇલ</span>
    </a>
</nav>
<?php endif; ?>

<!-- Global Student Search Modal -->
<div class="modal fade" id="dsSearchModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable" style="max-width: 460px; margin: 14px auto;">
        <div class="modal-content border-0 shadow-lg ds-search-modal" style="border-radius: 20px; overflow: hidden;">
            <div class="modal-body p-3">
                <div class="ds-search-box">
                    <i class="bi bi-search text-muted"></i>
                    <input type="search" id="dsSearchInput" class="ds-search-input" placeholder="ફી, સૂચના, રજા, બેચ કે પહોંચ શોધો..." autocomplete="off">
                    <button type="button" class="btn-close btn-sm" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="ds-chip-group mt-2 mb-2" id="dsSearchQuickChips">
                    <button type="button" class="ds-chip-btn" onclick="dsSetSearch('ફી')">ફી</button>
                    <button type="button" class="ds-chip-btn" onclick="dsSetSearch('સૂચના')">સૂચના</button>
                    <button type="button" class="ds-chip-btn" onclick="dsSetSearch('રજા')">રજા</button>
                    <button type="button" class="ds-chip-btn" onclick="dsSetSearch('બેચ')">બેચ</button>
                </div>

                <div id="dsSearchResults" class="ds-search-results"></div>
            </div>
        </div>
    </div>
</div>

<!-- Notification Blocked Guide Modal -->
<div class="modal fade" id="pushBlockedModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 400px; margin: 16px auto;">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px; overflow: hidden;">
            <div class="modal-header border-0 pb-1" style="background: #f8fafc;">
                <h6 class="modal-title fw-bold text-dark">
                    <i class="bi bi-bell-slash-fill text-danger me-2"></i>નોટિફિકેશન ચાલુ કરો
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body pt-2">
                <p class="text-muted small mb-3">
                    સુરક્ષાના કારણે બ્રાઉઝર વેબસાઇટને સીધા ફોનના Settings માં જવા દેતું નથી. નીચેના ૩ સ્ટેપ્સથી તરત ચાલુ કરો:
                </p>
                <div class="p-3 rounded-3 mb-3" style="background: #f8fafc; border: 1px solid #e2e8f0; font-size: 0.84rem;" id="pushBlockedSteps">
                    <div class="mb-2"><strong>1.</strong> ઉપર એડ્રેસ બારમાં <strong>🔒 / ⚙️ આઇકોન</strong> પર ક્લિક કરો</div>
                    <div class="mb-2"><strong>2.</strong> <strong>Permissions / Site settings</strong> → <strong>Notifications</strong> ખોલો</div>
                    <div><strong>3.</strong> <strong>Allow</strong> પસંદ કરો અને નીચે <strong>Refresh</strong> દબાવો</div>
                </div>
                <div class="d-grid gap-2">
                    <button type="button" class="btn btn-primary fw-bold rounded-3 py-2" onclick="location.reload();">
                        <i class="bi bi-arrow-clockwise me-1"></i> ચાલુ થઈ ગયું — Refresh કરો
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Bootstrap JS -->
<script defer src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<script>
window.dsInitFaceAvatars = function() {
    if (!('FaceDetector' in window)) return;
    var imgs = document.querySelectorAll('img.ds-face-avatar');
    if (!imgs.length) return;
    var detector;
    try {
        detector = new window.FaceDetector({ fastMode: true, maxDetectedFaces: 1 });
    } catch (e) {
        return;
    }
    imgs.forEach(function(img) {
        if (img.dataset.dsFaceBound === '1') return;
        img.dataset.dsFaceBound = '1';
        function frameFace() {
            if (!img.naturalWidth || !img.naturalHeight) return;
            detector.detect(img).then(function(faces) {
                if (!faces || !faces.length) return;
                var box = faces[0].boundingBox;
                var cx = ((box.x + box.width / 2) / img.naturalWidth) * 100;
                var cy = ((box.y + box.height * 0.45) / img.naturalHeight) * 100;
                img.style.objectPosition = cx.toFixed(1) + '% ' + cy.toFixed(1) + '%';
                var faceRatio = Math.max(box.width / img.naturalWidth, box.height / img.naturalHeight);
                if (faceRatio > 0 && faceRatio < 0.45) {
                    var zoom = Math.min(2.1, Math.max(1.15, 0.52 / faceRatio));
                    img.style.transformOrigin = cx.toFixed(1) + '% ' + cy.toFixed(1) + '%';
                    img.style.transform = 'scale(' + zoom.toFixed(2) + ')';
                }
            }).catch(function() {});
        }
        if (img.complete) {
            frameFace();
        } else {
            img.addEventListener('load', frameFace, { once: true });
        }
    });
};
window.dsInitFaceAvatars();

(function() {
    var quickPages = [
        { type: 'પેજ', icon: 'bi-grid-fill', title: 'હોમ ડેશબોર્ડ', sub: 'કોર્સ પ્રગતિ અને મુખ્ય વિગતો', url: '/public/student/dashboard.php', keys: 'home dashboard કોર્સ પ્રગતિ ડેશબોર્ડ' },
        { type: 'પેજ', icon: 'bi-wallet2', title: 'ફી અને પહોંચ', sub: 'જમા ફી, બાકી બિલ અને રસીદ', url: '/public/student/fees.php', keys: 'fee fees receipt invoice ફી પહોંચ રસીદ બિલ' },
        { type: 'પેજ', icon: 'bi-bell-fill', title: 'સૂચના બોર્ડ (Notices)', sub: 'ક્લાસ અને રજાની અપડેટ્સ', url: '/public/student/notices.php', keys: 'notice notices update સૂચના નોટિસ રજા' },
        { type: 'પેજ', icon: 'bi-calendar2-check', title: 'રજા / એક્સટેન્શન અરજી', sub: 'નવી રજા, મોકૂફી કે રી-કોર્સ અરજી', url: '/public/student/requests.php', keys: 'leave pause extension request રજા અરજી એક્સટેન્શન' },
        { type: 'પેજ', icon: 'bi-journal-richtext', title: 'ડિઝાઇન અને નોટ્સ (Learning)', sub: 'સ્લીવ, બ્લાઉઝ, કુરતી ડિઝાઇન અને ચાર્ટ્સ/PDF', url: '/public/student/learning.php', keys: 'design sleeve blouse kurti chaniya choli pdf chart notes ડિઝાઇન નોટ્સ ચાર્ટ' },
        { type: 'પેજ', icon: 'bi-scissors', title: 'પ્રેક્ટિસ / રિવિઝન સ્લોટ', sub: 'કોર્સ પૂર્ણ થયા બાદ મશીન પ્રેક્ટિસ બુકિંગ', url: '/public/student/practice.php', keys: 'practice alumni revision slot પ્રેક્ટિસ રિવિઝન સ્લોટ' },
        { type: 'પેજ', icon: 'bi-calendar3', title: 'કોર્સ કેલેન્ડર અને રજાઓ', sub: 'ક્લાસની રજાઓ, Pause અને અંતિમ તારીખ', url: '/public/student/holidays.php', keys: 'calendar holiday end date pause કેલેન્ડર રજા અંતિમ તારીખ' },
        { type: 'પેજ', icon: 'bi-rulers', title: 'મારી માપ બુક (Measurements)', sub: 'બ્લાઉઝ, કુરતી અને ડ્રેસના માપ સેવ/એડિટ કરો', url: '/public/student/measurements.php', keys: 'measurement maap blouse kurti book માપ બુક' },
        { type: 'પેજ', icon: 'bi-person-fill', title: 'મારી પ્રોફાઇલ અને બેચ', sub: 'આઈડી કાર્ડ, બેચ સમય અને સેટિંગ્સ', url: '/public/student/profile.php', keys: 'profile batch time id card પ્રોફાઇલ બેચ સમય' },
        { type: 'પેજ', icon: 'bi-hourglass-split', title: 'વેઇટિંગ ક્રમ (Queue)', sub: 'લાઇવ વેઇટિંગ સ્ટેટસ', url: '/public/student/queue.php', keys: 'waiting queue status વેઇટિંગ ક્રમ' },
        { type: 'પેજ', icon: 'bi-award', title: 'સર્ટિફિકેટ', sub: 'કોર્સ પૂર્ણ થયાનું સર્ટિફિકેટ', url: '/public/student/certificate.php', keys: 'certificate સર્ટિફિકેટ' }
    ];

    var searchTimer = null;
    var activeFetch = null;

    function escHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function(m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
        });
    }

    function renderResults(items, q) {
        var box = document.getElementById('dsSearchResults');
        if (!box) return;
        if (!items.length) {
            box.innerHTML = '<div class="text-center text-muted py-4 small">"' + escHtml(q) + '" માટે કોઈ પરિણામ મળ્યું નથી.</div>';
            return;
        }
        box.innerHTML = items.map(function(it) {
            return '<a href="' + escHtml(it.url) + '" class="ds-search-item" onclick="dsCloseSearch();">' +
                '<div class="ds-search-item-icon"><i class="bi ' + escHtml(it.icon) + '"></i></div>' +
                '<div style="min-width:0;flex:1;">' +
                    '<div class="ds-search-item-title">' + escHtml(it.title) + '</div>' +
                    '<div class="ds-search-item-sub">' + escHtml(it.sub) + '</div>' +
                '</div>' +
                '<span class="ds-search-badge">' + escHtml(it.type) + '</span>' +
            '</a>';
        }).join('');
    }

    function runSearch(raw) {
        var q = String(raw || '').trim();
        var lower = q.toLowerCase();
        var localMatches = !q
            ? quickPages.slice(0, 5)
            : quickPages.filter(function(p) {
                return (p.title + ' ' + p.sub + ' ' + p.keys).toLowerCase().indexOf(lower) !== -1;
            });

        renderResults(localMatches, q);

        if (q.length < 2) return;
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function() {
            if (activeFetch) {
                try { activeFetch.abort(); } catch (e) {}
            }
            activeFetch = ('AbortController' in window) ? new AbortController() : null;
            fetch('/public/student/search_api.php?q=' + encodeURIComponent(q), {
                credentials: 'same-origin',
                signal: activeFetch ? activeFetch.signal : undefined
            }).then(function(r) { return r.ok ? r.json() : null; })
              .then(function(data) {
                  if (!data || !data.ok) return;
                  var combined = localMatches.concat(data.results || []);
                  renderResults(combined, q);
              }).catch(function() {});
        }, 200);
    }

    window.openDsSearch = function() {
        var el = document.getElementById('dsSearchModal');
        if (!el || !window.bootstrap || !window.bootstrap.Modal) return;
        var modal = window.bootstrap.Modal.getOrCreateInstance(el);
        modal.show();
        var input = document.getElementById('dsSearchInput');
        if (input) {
            input.value = '';
            runSearch('');
            setTimeout(function() { input.focus(); }, 180);
        }
    };

    window.dsCloseSearch = function() {
        var el = document.getElementById('dsSearchModal');
        if (!el || !window.bootstrap || !window.bootstrap.Modal) return;
        var inst = window.bootstrap.Modal.getInstance(el);
        if (inst) inst.hide();
    };

    window.dsSetSearch = function(term) {
        var input = document.getElementById('dsSearchInput');
        if (!input) return;
        input.value = term;
        input.focus();
        runSearch(term);
    };

    document.addEventListener('DOMContentLoaded', function() {
        var input = document.getElementById('dsSearchInput');
        if (input) {
            input.addEventListener('input', function() {
                runSearch(input.value);
            });
        }
    });

    // Prevent iOS Safari pinch-zoom and double-tap zoom (except inside protected document viewer)
    document.addEventListener('gesturestart', function(e) {
        if (e.target && e.target.closest && e.target.closest('#dsProtectedModal')) return;
        e.preventDefault();
    }, { passive: false });
    var lastTouchEnd = 0;
    document.addEventListener('touchend', function(e) {
        if (e.target && e.target.closest && e.target.closest('#dsProtectedModal')) return;
        var now = Date.now();
        if (now - lastTouchEnd <= 300) {
            e.preventDefault();
        }
        lastTouchEnd = now;
    }, { passive: false });
})();
</script>

</body>
</html>