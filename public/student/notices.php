<?php
$pageTitle = 'સૂચના બોર્ડ - Devangi Sewing Classes';
$activePage = 'notices';
require_once __DIR__ . '/includes/header.php';
require_student_login();

reload_student_session();
$s = current_student();

// Fetch notices for student's batch or all batches
$stmtNotices = db()->prepare(
    "SELECT * FROM student_notices 
     WHERE batch_id IS NULL OR batch_id = ? 
     ORDER BY created_at DESC"
);
$stmtNotices->execute([$s['joined_batch_id']]);
$notices = $stmtNotices->fetchAll();

?>

<div class="ds-stagger">
    <div class="ds-notices-head">
        <h1 class="ds-notices-title">Notice Board</h1>
        <span class="ds-notices-meta"><?= count($notices) ?> <?= count($notices) === 1 ? 'update' : 'updates' ?></span>
    </div>

    <?php if (!empty($notices)): ?>
        <div class="ds-segmented" role="tablist" aria-label="Filter notices">
            <button type="button" class="ds-seg-btn active" onclick="filterNotices('all', this)">All</button>
            <button type="button" class="ds-seg-btn" onclick="filterNotices('important', this)">Important</button>
            <button type="button" class="ds-seg-btn" onclick="filterNotices('urgent', this)">Urgent</button>
            <button type="button" class="ds-seg-btn" onclick="filterNotices('normal', this)">General</button>
        </div>

        <div class="ds-feed-group" id="dsNoticeList">
            <?php foreach ($notices as $idx => $n):
                $prio = $n['priority'] ?? 'normal';
                $delay = min(0.12, $idx * 0.02);
                $dotClass = $prio === 'urgent' ? 'is-urgent' : ($prio === 'important' ? 'is-important' : '');
            ?>
                <article class="ds-feed-row" data-priority="<?= htmlspecialchars($prio) ?>" style="animation-delay: <?= number_format($delay, 2, '.', '') ?>s;">
                    <div class="ds-feed-top">
                        <div class="ds-feed-title-wrap">
                            <span class="ds-feed-dot <?= $dotClass ?>"></span>
                            <h6 class="ds-feed-title"><?= htmlspecialchars($n['title']) ?></h6>
                        </div>
                        <span class="ds-feed-date"><?= date('d M', strtotime($n['created_at'])) ?></span>
                    </div>
                    <div class="ds-feed-body"><?= htmlspecialchars($n['content']) ?></div>
                    <?php if ($prio === 'urgent'): ?>
                        <span class="ds-feed-tag">Urgent</span>
                    <?php elseif ($prio === 'important'): ?>
                        <span class="ds-feed-tag is-important">Important</span>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>

        <div class="ds-notice-empty mt-2" id="dsNoticeEmptyFilter" style="display:none;">
            <i class="bi bi-inbox fs-3 d-block mb-2 text-muted"></i>
            <div class="fw-semibold text-dark small">આ કેટેગરીમાં કોઈ સૂચના નથી</div>
        </div>
    <?php else: ?>
        <div class="ds-notice-empty">
            <i class="bi bi-bell-slash fs-3 d-block mb-2 text-muted"></i>
            <div class="fw-semibold text-dark small">હાલ કોઈ નવી સૂચના નથી</div>
        </div>
    <?php endif; ?>
</div>

<script>
function filterNotices(priority, btn) {
    document.querySelectorAll('.ds-seg-btn').forEach(function(c) {
        c.classList.remove('active');
    });
    if (btn) btn.classList.add('active');

    var listGroup = document.getElementById('dsNoticeList');
    var items = document.querySelectorAll('#dsNoticeList .ds-feed-row');
    var visible = 0;
    items.forEach(function(item) {
        var match = (priority === 'all' || item.getAttribute('data-priority') === priority);
        item.style.animation = 'none';
        item.style.display = match ? '' : 'none';
        if (match) visible++;
    });

    if (listGroup) {
        listGroup.style.display = visible === 0 ? 'none' : 'flex';
        if (visible > 0) {
            listGroup.classList.remove('ds-feed-anim');
            requestAnimationFrame(function() {
                listGroup.classList.add('ds-feed-anim');
            });
        }
    }
    var emptyEl = document.getElementById('dsNoticeEmptyFilter');
    if (emptyEl) {
        emptyEl.style.display = visible === 0 ? 'block' : 'none';
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
