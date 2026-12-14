<?php
$pageTitle = 'કોર્સ ડિઝાઇન અને નોટ્સ - Devangi Student';
$activePage = 'learning';
require_once __DIR__ . '/includes/header.php';
require_student_login();
require_once __DIR__ . '/../../includes/services/LearningService.php';

reload_student_session();
$s = current_student();
$studentId = (int)$s['id'];

LearningService::ensureSchema();
$pdo = db();
$categories = LearningService::categories();

// Handle design selection toggle (AJAX or POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_design_id'])) {
    $designId = (int)$_POST['toggle_design_id'];
    $chk = $pdo->prepare("SELECT id FROM student_selected_designs WHERE student_id = ? AND design_id = ?");
    $chk->execute([$studentId, $designId]);
    $exists = $chk->fetchColumn();

    if ($exists) {
        $pdo->prepare("DELETE FROM student_selected_designs WHERE id = ?")->execute([$exists]);
        $selected = false;
    } else {
        $pdo->prepare("INSERT IGNORE INTO student_selected_designs (student_id, design_id) VALUES (?, ?)")->execute([$studentId, $designId]);
        $selected = true;
    }

    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'selected' => $selected]);
        exit;
    }
    redirect('public/student/learning.php');
}

$designs = $pdo->query("SELECT * FROM learning_designs WHERE is_active = 1 ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$materials = $pdo->query("SELECT * FROM learning_materials WHERE is_active = 1 ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

$selStmt = $pdo->prepare("SELECT design_id FROM student_selected_designs WHERE student_id = ?");
$selStmt->execute([$studentId]);
$selectedIds = array_map('intval', $selStmt->fetchAll(PDO::FETCH_COLUMN));
$selectedMap = array_flip($selectedIds);

$wmText = trim(($s['name'] ?? 'Student') . ' • ' . ($s['registration_no'] ?: $s['student_mobile']) . ' • © Devangi Classes');
?>

<style>
@media print {
    body { display: none !important; }
}
.ds-design-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}
.ds-design-card {
    background: var(--card-bg);
    border: 1.5px solid var(--border-color);
    border-radius: 16px;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    transition: transform 0.12s ease, border-color 0.15s ease;
}
.ds-design-card.is-picked {
    border-color: var(--primary-accent);
    box-shadow: 0 4px 14px -4px rgba(37, 99, 235, 0.22);
}
.ds-design-img {
    width: 100%;
    height: 132px;
    object-fit: cover;
    background: #e2e8f0;
}
.ds-design-body {
    padding: 10px;
    display: flex;
    flex-direction: column;
    gap: 6px;
    flex: 1;
}
.ds-pick-btn {
    width: 100%;
    border: 1px solid var(--border-color);
    background: var(--bg-color);
    color: var(--text-dark);
    border-radius: 10px;
    padding: 6px 8px;
    font-size: 0.76rem;
    font-weight: 700;
    cursor: pointer;
    margin-top: auto;
    transition: transform 0.1s ease, background-color 0.14s ease, color 0.14s ease;
}
.ds-pick-btn:active {
    transform: scale(0.97);
}
.ds-pick-btn.is-picked {
    background: var(--primary);
    border-color: var(--primary);
    color: #ffffff;
}
.ds-protected-stage {
    position: relative;
    background: #0f172a;
    border-radius: 14px;
    overflow: hidden;
    min-height: 360px;
    max-height: 74vh;
    overflow-y: auto;
    -webkit-user-select: none;
    user-select: none;
    -webkit-touch-callout: none;
}
.ds-protected-stage img,
.ds-protected-stage canvas {
    width: 100%;
    height: auto;
    display: block;
    pointer-events: none;
    -webkit-user-drag: none;
}
.ds-wm-overlay {
    position: absolute;
    inset: 0;
    pointer-events: none;
    z-index: 5;
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 36px 16px;
    padding: 24px 10px;
    align-content: space-around;
    overflow: hidden;
}
.ds-wm-item {
    font-size: 0.72rem;
    font-weight: 700;
    color: rgba(255, 255, 255, 0.24);
    text-shadow: 0 1px 2px rgba(0, 0, 0, 0.35);
    transform: rotate(-24deg);
    text-align: center;
    white-space: nowrap;
}
.ds-privacy-shield {
    position: fixed;
    inset: 0;
    z-index: 999999;
    background: #000000;
    color: #ffffff;
    display: none;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 24px;
    cursor: pointer;
}
.ds-privacy-shield.is-active {
    display: flex;
}
</style>

<div class="ds-stagger">
    <div class="ds-notices-head">
        <h1 class="ds-notices-title">ડિઝાઇન અને નોટ્સ</h1>
        <span class="ds-notices-meta" id="dsPickedCount"><?= count($selectedIds) ?> પસંદ કરેલ</span>
    </div>

    <!-- Main Segmented Switch: Designs vs Protected Materials -->
    <div class="ds-segmented" role="tablist">
        <button type="button" class="ds-seg-btn active" onclick="switchLearningTab('designs', this)">ડિઝાઇન પસંદગી</button>
        <button type="button" class="ds-seg-btn" onclick="switchLearningTab('materials', this)">ચાર્ટ્સ અને PDF (<?= count($materials) ?>)</button>
    </div>

    <!-- TAB 1: DESIGN CATALOG -->
    <div id="dsTabDesigns">
        <div class="ds-chip-group mb-3" id="dsDesignCatChips">
            <button type="button" class="ds-chip-btn is-selected" onclick="filterDesignCat('all', this)">બધી</button>
            <?php foreach ($categories as $k => $lbl): ?>
                <button type="button" class="ds-chip-btn" onclick="filterDesignCat('<?= htmlspecialchars($k) ?>', this)"><?= htmlspecialchars(explode(' (', $lbl)[0]) ?></button>
            <?php endforeach; ?>
        </div>

        <?php if (empty($designs)): ?>
            <div class="ds-notice-empty">
                <i class="bi bi-images fs-2 d-block mb-2 text-muted"></i>
                હાલ કોઈ ડિઝાઇન અપલોડ કરેલ નથી.
            </div>
        <?php else: ?>
            <div class="ds-design-grid" id="dsDesignGrid">
                <?php foreach ($designs as $d):
                    $isPicked = isset($selectedMap[(int)$d['id']]);
                    $catLabel = explode(' (', $categories[$d['category']] ?? $d['category'])[0];
                ?>
                    <div class="ds-design-card <?= $isPicked ? 'is-picked' : '' ?>" data-cat="<?= htmlspecialchars($d['category']) ?>">
                        <img src="/<?= htmlspecialchars($d['image_path']) ?>" alt="<?= htmlspecialchars($d['title']) ?>" class="ds-design-img" loading="lazy">
                        <div class="ds-design-body">
                            <span class="text-muted" style="font-size:0.7rem; font-weight:700;"><?= htmlspecialchars($catLabel) ?></span>
                            <div class="fw-bold text-dark" style="font-size:0.84rem; line-height:1.3;"><?= htmlspecialchars($d['title']) ?></div>
                            <button type="button" class="ds-pick-btn <?= $isPicked ? 'is-picked' : '' ?>" onclick="toggleDesignPick(<?= (int)$d['id'] ?>, this)">
                                <?= $isPicked ? '<i class="bi bi-check-circle-fill me-1"></i> પસંદ કરેલ' : '<i class="bi bi-plus-circle me-1"></i> મારે શીખવું છે' ?>
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- TAB 2: PROTECTED CHARTS, DIAGRAMS & PDFs -->
    <div id="dsTabMaterials" style="display:none;">
        <div class="alert alert-warning py-2 px-3 small rounded-3 mb-3 d-flex align-items-center gap-2">
            <i class="bi bi-shield-lock-fill fs-5"></i>
            <span>આ ચાર્ટ્સ અને PDF ફક્ત ક્લાસના વિદ્યાર્થીઓ માટે સુરક્ષિત છે. ડાઉનલોડ, પ્રિન્ટ કે સ્ક્રીનશોટની મંજૂરી નથી (All Rights Reserved).</span>
        </div>

        <?php if (empty($materials)): ?>
            <div class="ds-notice-empty">
                <i class="bi bi-file-earmark-lock fs-2 d-block mb-2 text-muted"></i>
                હાલ કોઈ ચાર્ટ કે PDF અપલોડ કરેલ નથી.
            </div>
        <?php else: ?>
            <div class="ds-feed-group">
                <?php foreach ($materials as $m):
                    $catLabel = explode(' (', $categories[$m['category']] ?? $m['category'])[0];
                ?>
                    <div class="ds-feed-row d-flex align-items-center justify-content-between gap-2">
                        <div class="d-flex align-items-center gap-2" style="min-width:0;">
                            <div class="ds-search-item-icon">
                                <i class="bi <?= $m['material_type'] === 'pdf' ? 'bi-file-earmark-pdf-fill text-danger' : 'bi-diagram-3-fill' ?>"></i>
                            </div>
                            <div style="min-width:0;">
                                <div class="fw-bold text-dark text-truncate" style="font-size:0.9rem;"><?= htmlspecialchars($m['title']) ?></div>
                                <div class="text-muted" style="font-size:0.74rem;"><?= htmlspecialchars($catLabel) ?> • <?= $m['material_type'] === 'pdf' ? 'Protected PDF' : 'Protected Chart' ?></div>
                            </div>
                        </div>
                        <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold flex-shrink-0"
                                onclick="openProtectedMaterial(<?= (int)$m['id'] ?>, '<?= htmlspecialchars($m['material_type']) ?>', '<?= htmlspecialchars(addslashes($m['title'])) ?>')">
                            જુઓ
                        </button>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Protected Viewer Modal -->
<div class="modal fade" id="dsProtectedModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" style="margin: 10px auto;">
        <div class="modal-content border-0 shadow-lg ds-search-modal" style="border-radius: 20px; overflow: hidden;">
            <div class="modal-header border-0 py-2 px-3">
                <h6 class="modal-title fw-bold text-truncate" id="dsMatTitle">સુરક્ષિત સામગ્રી</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-2">
                <div class="ds-protected-stage" id="dsProtectedStage" oncontextmenu="return false;" ondragstart="return false;">
                    <div class="ds-wm-overlay" aria-hidden="true">
                        <?php for ($i = 0; $i < 8; $i++): ?>
                            <div class="ds-wm-item"><?= htmlspecialchars($wmText) ?></div>
                        <?php endfor; ?>
                    </div>
                    <div id="dsProtectedContent" class="p-1 text-center text-white small"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="ds-privacy-shield" id="dsPrivacyShield" onclick="this.classList.remove('is-active');">
    <i class="bi bi-shield-lock-fill fs-1 mb-2 text-warning"></i>
    <div class="fw-bold">સુરક્ષિત સામગ્રી છુપાવવામાં આવી છે</div>
    <div class="small opacity-75 mt-1">ફરી જોવા માટે અહીં ટૅપ કરો</div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
<script>
function switchLearningTab(tab, btn) {
    document.querySelectorAll('.ds-seg-btn').forEach(function(b) { b.classList.remove('active'); });
    if (btn) btn.classList.add('active');
    document.getElementById('dsTabDesigns').style.display = tab === 'designs' ? '' : 'none';
    document.getElementById('dsTabMaterials').style.display = tab === 'materials' ? '' : 'none';
}

function filterDesignCat(cat, btn) {
    document.querySelectorAll('#dsDesignCatChips .ds-chip-btn').forEach(function(b) { b.classList.remove('is-selected'); });
    if (btn) btn.classList.add('is-selected');
    document.querySelectorAll('#dsDesignGrid .ds-design-card').forEach(function(card) {
        card.style.display = (cat === 'all' || card.dataset.cat === cat) ? '' : 'none';
    });
}

function toggleDesignPick(designId, btn) {
    btn.disabled = true;
    var fd = new FormData();
    fd.append('toggle_design_id', String(designId));
    fetch('/public/student/learning.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd
    }).then(function(r) { return r.json(); })
      .then(function(res) {
          btn.disabled = false;
          if (!res || !res.ok) return;
          var card = btn.closest('.ds-design-card');
          if (res.selected) {
              btn.classList.add('is-picked');
              if (card) card.classList.add('is-picked');
              btn.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> પસંદ કરેલ';
          } else {
              btn.classList.remove('is-picked');
              if (card) card.classList.remove('is-picked');
              btn.innerHTML = '<i class="bi bi-plus-circle me-1"></i> મારે શીખવું છે';
          }
          var total = document.querySelectorAll('#dsDesignGrid .ds-pick-btn.is-picked').length;
          var badge = document.getElementById('dsPickedCount');
          if (badge) badge.textContent = total + ' પસંદ કરેલ';
      }).catch(function() { btn.disabled = false; });
}

function openProtectedMaterial(id, type, title) {
    var modalEl = document.getElementById('dsProtectedModal');
    var titleEl = document.getElementById('dsMatTitle');
    var box = document.getElementById('dsProtectedContent');
    var shield = document.getElementById('dsPrivacyShield');
    if (shield) shield.classList.remove('is-active');
    if (titleEl) titleEl.textContent = title;
    if (!box) return;

    var srcUrl = '/public/student/material_view.php?id=' + encodeURIComponent(id) + '&t=' + Date.now();
    if (type === 'image') {
        box.innerHTML = '<img src="' + srcUrl + '" alt="Protected Chart" draggable="false">';
    } else {
        box.innerHTML = '<div class="py-5">PDF લોડ થઈ રહી છે...</div>';
        function renderPdfDoc() {
            pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
            pdfjsLib.getDocument({ url: srcUrl, withCredentials: true }).promise.then(function(pdf) {
                box.innerHTML = '';
                for (var p = 1; p <= pdf.numPages; p++) {
                    (function(pageNum) {
                        pdf.getPage(pageNum).then(function(page) {
                            var viewport = page.getViewport({ scale: 1.5 });
                            var canvas = document.createElement('canvas');
                            canvas.width = viewport.width;
                            canvas.height = viewport.height;
                            canvas.style.marginBottom = '8px';
                            box.appendChild(canvas);
                            page.render({ canvasContext: canvas.getContext('2d'), viewport: viewport });
                        });
                    })(p);
                }
            }).catch(function() {
                box.innerHTML = '<div class="py-4 text-warning">PDF લોડ કરવામાં સમસ્યા આવી.</div>';
            });
        }
        if (window.pdfjsLib) {
            renderPdfDoc();
        } else {
            var s = document.createElement('script');
            s.src = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js';
            s.onload = renderPdfDoc;
            s.onerror = function() {
                box.innerHTML = '<div class="py-4 text-warning">PDF વ્યૂઅર લોડ થઈ શક્યો નથી.</div>';
            };
            document.head.appendChild(s);
        }
    }

    if (modalEl && window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
}

(function() {
    function shieldOn() {
        var modal = document.getElementById('dsProtectedModal');
        var shield = document.getElementById('dsPrivacyShield');
        if (modal && modal.classList.contains('show') && shield) {
            shield.classList.add('is-active');
        }
    }
    document.addEventListener('visibilitychange', function() {
        if (document.hidden) shieldOn();
    });
    window.addEventListener('blur', shieldOn);
    document.addEventListener('touchstart', function(e) {
        if (e.touches && e.touches.length >= 3) {
            shieldOn();
        }
    }, { passive: true });
    document.addEventListener('touchmove', function(e) {
        if (e.touches && e.touches.length >= 3) {
            shieldOn();
        }
    }, { passive: true });
    document.addEventListener('keydown', function(e) {
        var modal = document.getElementById('dsProtectedModal');
        if (!modal || !modal.classList.contains('show')) return;
        if (e.key === 'PrintScreen' || e.key === 'F12' || (e.ctrlKey && ['s', 'p', 'u', 'c'].indexOf(e.key.toLowerCase()) !== -1) || (e.ctrlKey && e.shiftKey && ['i', 'j', 's'].indexOf(e.key.toLowerCase()) !== -1)) {
            e.preventDefault();
            shieldOn();
        }
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
