<?php if (is_student_logged_in()): ?>
</div> <!-- End container-app -->

<?php
$stNav = current_student();
$isJoinedNav = !empty($stNav['entry_date']) || !empty($stNav['joined_batch_id']) || in_array($stNav['status'] ?? '', ['active', 'extended', 'course_completed', 'joining_confirmed']);
?>

<!-- Mobile Bottom Navigation Bar -->
<nav class="mobile-bottom-nav">
    <a href="/public/student/dashboard.php" class="nav-item <?= ($activePage === 'dashboard') ? 'active' : '' ?>">
        <i class="bi bi-grid-fill"></i>
        <span>Dashboard</span>
    </a>
    <?php if (!$isJoinedNav): ?>
        <a href="/public/student/queue.php" class="nav-item <?= ($activePage === 'queue') ? 'active' : '' ?>">
            <i class="bi bi-hourglass-split"></i>
            <span>Waiting</span>
        </a>
    <?php endif; ?>
    <a href="/public/student/fees.php" class="nav-item <?= ($activePage === 'fees') ? 'active' : '' ?>">
        <i class="bi bi-wallet2"></i>
        <span>Fees</span>
    </a>
    <a href="/public/student/profile.php" class="nav-item <?= ($activePage === 'profile') ? 'active' : '' ?>">
        <i class="bi bi-person-fill"></i>
        <span>Profile</span>
    </a>
</nav>
<?php endif; ?>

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
</script>

</body>
</html>