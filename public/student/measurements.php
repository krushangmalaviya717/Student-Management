<?php
$pageTitle = 'મારી માપ બુક - Devangi Student';
$activePage = 'measurements';
require_once __DIR__ . '/includes/header.php';
require_student_login();
require_once __DIR__ . '/../../includes/services/MeasurementService.php';

reload_student_session();
$s = current_student();
$studentId = (int)$s['id'];

MeasurementService::ensureSchema();
$pdo = db();
$categories = MeasurementService::categories();
$fields = MeasurementService::fields();

$msg = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save_measurement') {
        $editId = (int)($_POST['measurement_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $cat = $_POST['category'] ?? 'blouse';
        if (!isset($categories[$cat])) $cat = 'other';
        $notes = trim((string)($_POST['notes'] ?? ''));

        $vals = [];
        foreach ($fields as $k => $lbl) {
            $v = trim((string)($_POST['m_' . $k] ?? ''));
            if ($v !== '') {
                $vals[$k] = $v;
            }
        }

        if ($title === '') {
            $error = 'મહેરબાની કરીને માપનું નામ લખો (દા.ત. મારો બ્લાઉઝ માપ).';
        } elseif (empty($vals)) {
            $error = 'ઓછામાં ઓછું એક માપ દાખલ કરો.';
        } else {
            $json = json_encode($vals, JSON_UNESCAPED_UNICODE);
            if ($editId > 0) {
                $stmt = $pdo->prepare("UPDATE student_measurements SET title = ?, category = ?, measurements_json = ?, notes = ? WHERE id = ? AND student_id = ?");
                $stmt->execute([$title, $cat, $json, $notes ?: null, $editId, $studentId]);
                $msg = 'માપ સફળતાપૂર્વક અપડેટ થઈ ગયું છે.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO student_measurements (student_id, title, category, measurements_json, notes) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$studentId, $title, $cat, $json, $notes ?: null]);
                $msg = 'નવું માપ તમારી માપ બુકમાં સેવ થઈ ગયું છે.';
            }
        }
    } elseif ($action === 'delete_measurement') {
        $delId = (int)($_POST['measurement_id'] ?? 0);
        if ($delId > 0) {
            $pdo->prepare("DELETE FROM student_measurements WHERE id = ? AND student_id = ?")->execute([$delId, $studentId]);
            $msg = 'માપ ડિલીટ કરવામાં આવ્યું છે.';
        }
    }
}

$stmtList = $pdo->prepare("SELECT * FROM student_measurements WHERE student_id = ? ORDER BY updated_at DESC, id DESC");
$stmtList->execute([$studentId]);
$list = $stmtList->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="ds-stagger">
    <div class="ds-notices-head">
        <h1 class="ds-notices-title">મારી માપ બુક</h1>
        <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold" onclick="openMeasModal(null);">
            <i class="bi bi-plus-lg me-1"></i> નવું માપ
        </button>
    </div>

    <?php if ($msg): ?>
        <div class="alert alert-success py-2 small rounded-3 mb-3"><?= htmlspecialchars($msg) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger py-2 small rounded-3 mb-3"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if (empty($list)): ?>
        <div class="ds-notice-empty">
            <i class="bi bi-rulers fs-2 d-block mb-2 text-muted"></i>
            <div class="fw-bold text-dark mb-1">હજુ કોઈ માપ સેવ કરેલ નથી</div>
            <div class="small text-muted mb-3">તમારા બ્લાઉઝ, કુરતી કે ચણિયા ચોળીના માપ અહીં સેવ કરી રાખો, જેથી ગમે ત્યારે જોઈ અને બદલી શકો.</div>
            <button type="button" class="btn btn-primary rounded-pill px-4 fw-bold" onclick="openMeasModal(null);">
                <i class="bi bi-plus-circle me-1"></i> પહેલું માપ ઉમેરો
            </button>
        </div>
    <?php else: ?>
        <div class="ds-feed-group">
            <?php foreach ($list as $row):
                $mData = json_decode($row['measurements_json'], true) ?: [];
                $catLbl = explode(' (', $categories[$row['category']] ?? $row['category'])[0];
                $payload = [
                    'id' => (int)$row['id'],
                    'title' => $row['title'],
                    'category' => $row['category'],
                    'notes' => $row['notes'] ?? '',
                    'values' => $mData,
                ];
            ?>
                <div class="card-app mb-2" style="padding: 15px;">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                        <div>
                            <span class="badge bg-primary-subtle text-primary mb-1"><?= htmlspecialchars($catLbl) ?></span>
                            <div class="fw-bold text-dark" style="font-size: 0.96rem;"><?= htmlspecialchars($row['title']) ?></div>
                        </div>
                        <div class="d-flex gap-1">
                            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-2 py-1"
                                    onclick='openMeasModal(<?= json_encode($payload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>
                                <i class="bi bi-pencil-square"></i> Edit
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('આ માપ ડિલીટ કરવું છે?');">
                                <input type="hidden" name="action" value="delete_measurement">
                                <input type="hidden" name="measurement_id" value="<?= (int)$row['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-2 py-1" aria-label="Delete">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="row g-2">
                        <?php foreach ($fields as $fk => $flbl):
                            if (!isset($mData[$fk]) || $mData[$fk] === '') continue;
                            $shortLbl = explode(' (', $flbl)[0];
                        ?>
                            <div class="col-4">
                                <div class="ds-bento-cell py-2 px-1">
                                    <div class="ds-bento-cell-label"><?= htmlspecialchars($shortLbl) ?></div>
                                    <div class="ds-bento-cell-val" style="font-size:0.86rem;"><?= htmlspecialchars($mData[$fk]) ?>"</div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if (!empty($row['notes'])): ?>
                        <div class="small text-muted mt-2 pt-2 border-top">
                            <i class="bi bi-sticky me-1"></i><?= htmlspecialchars($row['notes']) ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Add / Edit Measurement Modal -->
<div class="modal fade" id="dsMeasModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable" style="max-width: 460px; margin: 12px auto;">
        <div class="modal-content border-0 shadow-lg ds-search-modal" style="border-radius: 20px;">
            <div class="modal-header border-0 pb-1">
                <h6 class="modal-title fw-bold" id="dsMeasModalTitle">નવું માપ ઉમેરો</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" class="modal-body pt-2">
                <input type="hidden" name="action" value="save_measurement">
                <input type="hidden" name="measurement_id" id="dsMeasId" value="0">

                <div class="mb-2">
                    <label class="form-label small fw-bold">માપનું નામ *</label>
                    <input type="text" name="title" id="dsMeasTitle" class="form-control-app" placeholder="દા.ત. મારો પ્રિન્સેસ કટ બ્લાઉઝ" required>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold">પ્રકાર</label>
                    <select name="category" id="dsMeasCat" class="form-control-app">
                        <?php foreach ($categories as $ck => $clbl): ?>
                            <option value="<?= htmlspecialchars($ck) ?>"><?= htmlspecialchars($clbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="row g-2 mb-3">
                    <?php foreach ($fields as $fk => $flbl): ?>
                        <div class="col-6">
                            <label class="form-label mb-1" style="font-size:0.76rem;"><?= htmlspecialchars($flbl) ?></label>
                            <input type="text" name="m_<?= htmlspecialchars($fk) ?>" id="dsMeas_<?= htmlspecialchars($fk) ?>" class="form-control-app py-2" placeholder="ઇંચમાં">
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold">ખાસ નોંધ (વૈકલ્પિક)</label>
                    <input type="text" name="notes" id="dsMeasNotes" class="form-control-app" placeholder="દા.ત. ગાળો ડીપ રાખવો / લૂઝ ફિટિંગ">
                </div>

                <button type="submit" class="btn-app btn-primary">
                    <i class="bi bi-check2-circle me-1"></i> માપ સેવ કરો
                </button>
            </form>
        </div>
    </div>
</div>

<script>
function openMeasModal(data) {
    var modalEl = document.getElementById('dsMeasModal');
    var titleEl = document.getElementById('dsMeasModalTitle');
    var idEl = document.getElementById('dsMeasId');
    var nameEl = document.getElementById('dsMeasTitle');
    var catEl = document.getElementById('dsMeasCat');
    var notesEl = document.getElementById('dsMeasNotes');
    var keys = <?= json_encode(array_keys($fields)) ?>;

    if (data) {
        if (titleEl) titleEl.textContent = 'માપ સુધારો (Edit)';
        if (idEl) idEl.value = data.id || 0;
        if (nameEl) nameEl.value = data.title || '';
        if (catEl) catEl.value = data.category || 'blouse';
        if (notesEl) notesEl.value = data.notes || '';
        keys.forEach(function(k) {
            var el = document.getElementById('dsMeas_' + k);
            if (el) el.value = (data.values && data.values[k]) ? data.values[k] : '';
        });
    } else {
        if (titleEl) titleEl.textContent = 'નવું માપ ઉમેરો';
        if (idEl) idEl.value = '0';
        if (nameEl) nameEl.value = '';
        if (catEl) catEl.value = 'blouse';
        if (notesEl) notesEl.value = '';
        keys.forEach(function(k) {
            var el = document.getElementById('dsMeas_' + k);
            if (el) el.value = '';
        });
    }

    if (modalEl && window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
