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

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<script>
(function() {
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
})();
</script>

</body>
</html>