<?php
$pageTitle = 'પ્રેક્ટિસ સ્લોટ બુકિંગ - Devangi Student';
$activePage = 'practice';
require_once __DIR__ . '/includes/header.php';
require_student_login();
require_once __DIR__ . '/../../includes/services/CoursePlanService.php';

reload_student_session();
$s = current_student();
$studentId = (int)$s['id'];

CoursePlanService::ensureSchema();
$pdo = db();
$rateCfg = CoursePlanService::getAlumniRateConfig();
$batches = CoursePlanService::getBatchAvailabilityForAlumni();

$isCompleted = ($s['status'] ?? '') === 'course_completed'
    || ($s['course_status'] ?? '') === 'completed'
    || (
        in_array($s['status'] ?? '', ['active', 'extended'], true)
        && empty($s['is_paused'])
        && !empty($s['final_expiry_date'])
        && $s['final_expiry_date'] < date('Y-m-d')
    );

$msg = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['book_practice'])) {
    if (!$isCompleted) {
        $error = 'પ્રેક્ટિસ સ્લોટ ફક્ત કોર્સ પૂર્ણ કરનાર વિદ્યાર્થીઓ માટે જ ઉપલબ્ધ છે.';
    } else {
        try {
            CoursePlanService::createAlumniWaitingBooking([
                'student_id' => $studentId,
                'student_name' => $s['name'] ?? '',
                'student_mobile' => $s['student_mobile'] ?? '',
                'batch_id' => (int)($_POST['batch_id'] ?? 0),
                'days_count' => (int)($_POST['days_count'] ?? 0),
                'notes' => trim((string)($_POST['notes'] ?? 'વિદ્યાર્થી પોર્ટલ પરથી બુક કરેલ')),
            ], 0);
            $msg = 'તમારો પ્રેક્ટિસ / રિવિઝન સ્લોટ વેઇટિંગ લિસ્ટમાં નોંધાઈ ગયો છે!';
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$stmtHist = $pdo->prepare("
    SELECT apb.*, b.name AS batch_name, b.start_time, b.end_time
    FROM alumni_practice_bookings apb
    LEFT JOIN batches b ON b.id = apb.batch_id
    WHERE apb.student_id = ?
    ORDER BY apb.id DESC
");
$stmtHist->execute([$studentId]);
$bookings = $stmtHist->fetchAll(PDO::FETCH_ASSOC);

$perDayRate = (float)($rateCfg['per_day_rate'] ?? 0);
?>

<div class="ds-stagger">
    <div class="ds-notices-head">
        <h1 class="ds-notices-title">પ્રેક્ટિસ / રિવિઝન સ્લોટ</h1>
        <span class="ds-notices-meta"><?= count($bookings) ?> બુકિંગ</span>
    </div>

    <?php if ($msg): ?>
        <div class="alert alert-success py-2 small rounded-3 mb-3"><?= htmlspecialchars($msg) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger py-2 small rounded-3 mb-3"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if (!$isCompleted): ?>
        <div class="card-app text-center py-4">
            <i class="bi bi-mortarboard fs-1 text-muted d-block mb-2"></i>
            <div class="fw-bold text-dark mb-1">કોર્સ પૂર્ણ થયા બાદ ઉપલબ્ધ</div>
            <div class="small text-muted">તમારો મુખ્ય કોર્સ પૂર્ણ થયા પછી તમે અહીંથી મશીન પ્રેક્ટિસ અને રિવિઝન માટે સ્લોટ બુક કરી શકશો.</div>
        </div>
    <?php else: ?>
        <div class="card-app mb-3">
            <div class="card-title">
                <span><i class="bi bi-calendar-plus me-2 text-primary"></i> નવો પ્રેક્ટિસ સ્લોટ બુક કરો</span>
            </div>
            <form method="POST">
                <input type="hidden" name="book_practice" value="1">
                <div class="form-group mb-3">
                    <label class="form-label small fw-bold">બેચ પસંદ કરો *</label>
                    <select name="batch_id" class="form-control-app" required>
                        <option value="">-- બેચ પસંદ કરો --</option>
                        <?php foreach ($batches as $b): ?>
                            <?php $free = max(0, (int)($b['free_seats'] ?? ($b['capacity'] - ($b['occupied_seats'] ?? 0)))); ?>
                            <option value="<?= (int)$b['id'] ?>">
                                <?= htmlspecialchars($b['name']) ?> (<?= date('h:i A', strtotime($b['start_time'])) ?> - <?= date('h:i A', strtotime($b['end_time'])) ?>) • ખાલી જગ્યા: <?= $free ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group mb-3">
                    <label class="form-label small fw-bold">કેટલા દિવસ પ્રેક્ટિસ કરવી છે? *</label>
                    <input type="number" name="days_count" id="dsPracticeDays" class="form-control-app" min="1" max="60" value="5" required oninput="dsCalcPracticeFee()">
                    <?php if ($perDayRate > 0): ?>
                        <div class="ds-days-pill" id="dsPracticeFeePill">
                            <i class="bi bi-currency-rupee"></i>
                            <span id="dsPracticeFeeText">અંદાજિત ફી: ₹<?= number_format($perDayRate * 5) ?> (₹<?= number_format($perDayRate) ?>/દિવસ)</span>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="form-group mb-3">
                    <label class="form-label small fw-bold">નોંધ / શું પ્રેક્ટિસ કરવી છે? (વૈકલ્પિક)</label>
                    <input type="text" name="notes" class="form-control-app" placeholder="દા.ત. બ્લાઉઝ કટિંગ અથવા કુરતી રિવિઝન">
                </div>

                <button type="submit" class="btn-app btn-primary">
                    <i class="bi bi-check2-circle me-1"></i> પ્રેક્ટિસ સ્લોટ બુક કરો
                </button>
            </form>
        </div>
    <?php endif; ?>

    <!-- Booking History -->
    <div class="card-app">
        <div class="card-title">
            <span><i class="bi bi-clock-history me-2 text-muted"></i> મારા પ્રેક્ટિસ બુકિંગ</span>
        </div>
        <?php if (empty($bookings)): ?>
            <div class="text-center text-muted py-3 small">હજુ સુધી કોઈ પ્રેક્ટિસ સ્લોટ બુક કરેલ નથી.</div>
        <?php else: ?>
            <div class="ds-feed-group">
                <?php foreach ($bookings as $bk):
                    $stMap = [
                        'waiting' => ['lbl' => 'વેઇટિંગ', 'cls' => 'bg-warning text-dark'],
                        'joined' => ['lbl' => 'ચાલુ (Joined)', 'cls' => 'bg-success text-white'],
                        'completed' => ['lbl' => 'પૂર્ણ', 'cls' => 'bg-primary text-white'],
                        'cancelled' => ['lbl' => 'રદ', 'cls' => 'bg-secondary text-white'],
                    ];
                    $st = $stMap[$bk['status']] ?? ['lbl' => $bk['status'], 'cls' => 'bg-secondary text-white'];
                ?>
                    <div class="p-3 rounded-3 border bg-light">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <div class="fw-bold text-dark small"><?= htmlspecialchars($bk['batch_name'] ?? 'Batch') ?></div>
                            <span class="badge <?= $st['cls'] ?>"><?= $st['lbl'] ?></span>
                        </div>
                        <div class="small text-muted">
                            દિવસો: <strong><?= (int)$bk['days_count'] ?> દિવસ</strong>
                            <?php if (!empty($bk['total_fee'])): ?> • ફી: <strong>₹<?= number_format((float)$bk['total_fee']) ?></strong><?php endif; ?>
                        </div>
                        <?php if (!empty($bk['start_date'])): ?>
                            <div class="small text-success mt-1">શરૂઆત: <?= date('d M, Y', strtotime($bk['start_date'])) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
function dsCalcPracticeFee() {
    var rate = <?= json_encode($perDayRate) ?>;
    var daysEl = document.getElementById('dsPracticeDays');
    var txtEl = document.getElementById('dsPracticeFeeText');
    if (!daysEl || !txtEl || rate <= 0) return;
    var d = Math.max(1, parseInt(daysEl.value || '1', 10));
    txtEl.textContent = 'અંદાજિત ફી: ₹' + (d * rate).toLocaleString('en-IN') + ' (₹' + rate.toLocaleString('en-IN') + '/દિવસ)';
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
