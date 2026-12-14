<?php
$pageTitle = 'કોર્સ કેલેન્ડર અને રજાઓ - Devangi Student';
$activePage = 'holidays';
require_once __DIR__ . '/includes/header.php';
require_student_login();
require_once __DIR__ . '/../../includes/services/CoursePlanService.php';

reload_student_session();
$s = current_student();
$studentId = (int)$s['id'];
$pdo = db();

$isPaused = (!empty($s['is_paused']) || ($s['status'] ?? '') === 'paused');
$isJoined = !empty($s['entry_date']) || !empty($s['joined_batch_id']) || in_array($s['status'] ?? '', ['active', 'extended', 'course_completed', 'joining_confirmed', 'paused'], true);
$isCourseCompleted = (($s['status'] ?? '') === 'course_completed' || ($s['course_status'] ?? '') === 'completed');

// Exact website logic from CoursePlanService
$estimate = CoursePlanService::getRemainingBatchesEstimate($s);

// Fetch batch timing
$batchIds = [];
if (!empty($s['joined_batch_id'])) $batchIds[] = (int)$s['joined_batch_id'];
if (!empty($s['secondary_batch_id'])) $batchIds[] = (int)$s['secondary_batch_id'];
$batchIds = array_values(array_unique(array_filter($batchIds)));

// Fetch ONLY class-declared holidays for student's batch(es)
$holidays = [];
$holidayMap = [];
if (!empty($batchIds)) {
    $placeholders = implode(',', array_fill(0, count($batchIds), '?'));
    $stmtH = $pdo->prepare("
        SELECT h.holiday_date, MAX(h.reason) AS reason
        FROM holidays h
        WHERE h.batch_id IN ($placeholders)
        GROUP BY h.holiday_date
        ORDER BY h.holiday_date ASC
    ");
    $stmtH->execute($batchIds);
    $holidays = $stmtH->fetchAll(PDO::FETCH_ASSOC);
    foreach ($holidays as $h) {
        $holidayMap[$h['holiday_date']] = $h['reason'] ?: 'સંસ્થા તરફથી રજા';
    }
}

// Count class holidays that fall within the student's course window
$courseHolidaysCount = 0;
if (!empty($s['entry_date'])) {
    $endRef = $s['final_expiry_date'] ?: $s['base_expiry_date'] ?: date('Y-m-d');
    foreach ($holidayMap as $hDate => $r) {
        if ($hDate >= $s['entry_date'] && $hDate <= $endRef) {
            $courseHolidaysCount++;
        }
    }
}

// Total extension days
$totalExtensionDays = 0;
try {
    $stmtExt = $pdo->prepare("SELECT COALESCE(SUM(extension_days), 0) FROM extensions WHERE student_id = ?");
    $stmtExt->execute([$studentId]);
    $totalExtensionDays = (int)$stmtExt->fetchColumn();
} catch (Throwable $e) {}

// Calendar month navigation
$reqYm = trim((string)($_GET['ym'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-\d{2}$/', $reqYm)) {
    $reqYm = date('Y-m');
}
$monthStart = new DateTime($reqYm . '-01');
$prevYm = (clone $monthStart)->modify('-1 month')->format('Y-m');
$nextYm = (clone $monthStart)->modify('+1 month')->format('Y-m');
$daysInMonth = (int)$monthStart->format('t');
$firstWeekday = (int)$monthStart->format('w'); // 0 = Sun .. 6 = Sat

$todayStr = date('Y-m-d');
$entryStr = !empty($s['entry_date']) ? date('Y-m-d', strtotime($s['entry_date'])) : '';
$finalEndStr = !empty($s['final_expiry_date']) ? date('Y-m-d', strtotime($s['final_expiry_date'])) : '';
$pausedAtStr = !empty($s['paused_at']) ? date('Y-m-d', strtotime($s['paused_at'])) : '';
$resumeStr = !empty($s['resume_ready_date']) ? date('Y-m-d', strtotime($s['resume_ready_date'])) : '';

$gujMonths = [
    '01' => 'જાન્યુઆરી', '02' => 'ફેબ્રુઆરી', '03' => 'માર્ચ', '04' => 'એપ્રિલ',
    '05' => 'મે', '06' => 'જૂન', '07' => 'જુલાઈ', '08' => 'ઓગસ્ટ',
    '09' => 'સપ્ટેમ્બર', '10' => 'ઓક્ટોબર', '11' => 'નોવેમ્બર', '12' => 'ડિસેમ્બર'
];
$monthTitle = ($gujMonths[$monthStart->format('m')] ?? $monthStart->format('F')) . ' ' . $monthStart->format('Y');

$upcomingHolidays = array_values(array_filter($holidays, function($h) use ($todayStr) {
    return $h['holiday_date'] >= $todayStr;
}));
?>

<style>
.ds-cal-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
}
.ds-cal-nav {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    border: 1px solid var(--border-color);
    background: var(--bg-color);
    color: var(--text-dark);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
}
.ds-cal-grid {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 5px;
    text-align: center;
}
.ds-cal-dow {
    font-size: 0.7rem;
    font-weight: 700;
    color: var(--text-muted);
    padding-bottom: 4px;
}
.ds-cal-cell {
    aspect-ratio: 1 / 1;
    border-radius: 10px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    font-size: 0.8rem;
    font-weight: 600;
    background: var(--bg-color);
    color: var(--text-dark);
    position: relative;
}
.ds-cal-cell.is-empty {
    background: transparent;
}
.ds-cal-cell.is-sun {
    color: var(--text-muted);
    opacity: 0.65;
}
.ds-cal-cell.is-holiday {
    background: #fee2e2;
    color: #b91c1c;
    font-weight: 800;
    border: 1px solid #fca5a5;
}
.ds-cal-cell.is-start {
    background: #dcfce7;
    color: #15803d;
    font-weight: 800;
    border: 1px solid #86efac;
}
.ds-cal-cell.is-end {
    background: #dbeafe;
    color: #1d4ed8;
    font-weight: 800;
    border: 1px solid #93c5fd;
}
.ds-cal-cell.is-pause {
    background: #fef3c7;
    color: #b45309;
    font-weight: 800;
    border: 1px solid #fcd34d;
}
.ds-cal-cell.is-today {
    outline: 2px solid var(--primary-accent);
    outline-offset: -2px;
}
.ds-cal-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 12px;
    font-size: 0.72rem;
    color: var(--text-muted);
}
.ds-leg-dot {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 3px;
    margin-right: 4px;
    vertical-align: middle;
}
</style>

<div class="ds-stagger">
    <div class="ds-notices-head">
        <h1 class="ds-notices-title">કોર્સ કેલેન્ડર અને રજાઓ</h1>
        <span class="ds-notices-meta">ક્લાસ મુજબ</span>
    </div>

    <!-- Pause ("Push") Timeline Card -->
    <?php if ($isPaused || $pausedAtStr): ?>
    <div class="card-app mb-3" style="border: 1.5px solid #fcd34d; background: #fffbeb;">
        <div class="card-title mb-2" style="color: #92400e;">
            <span><i class="bi bi-pause-circle-fill me-2"></i>કોર્સ Pause (રોકેલ) વિગત</span>
        </div>
        <div class="info-row">
            <span class="info-label">ક્યારથી આવ્યા</span>
            <span class="info-value"><?= $entryStr ? date('d M, Y', strtotime($entryStr)) : 'N/A' ?></span>
        </div>
        <div class="info-row">
            <span class="info-label">ક્યારે Pause કર્યું</span>
            <span class="info-value"><?= $pausedAtStr ? date('d M, Y', strtotime($pausedAtStr)) : 'N/A' ?></span>
        </div>
        <div class="info-row">
            <span class="info-label">કેટલું ચાલ્યું (પૂર્ણ)</span>
            <span class="info-value text-success"><?= (int)$estimate['batches_used'] ?> / <?= (int)$estimate['total_batches'] ?> બેચ</span>
        </div>
        <div class="info-row">
            <span class="info-label">કેટલું Pause (બાકી)</span>
            <span class="info-value fw-bold" style="color:#b45309;"><?= (int)$estimate['remaining_batches'] ?> બેચ સુરક્ષિત</span>
        </div>
        <div class="info-row">
            <span class="info-label">ક્યારે ફરી શરૂ કરશે</span>
            <span class="info-value fw-bold text-primary">
                <?= $resumeStr ? date('d M, Y', strtotime($resumeStr)) : 'તારીખ સેટ નથી' ?>
            </span>
        </div>
        <?php if ($isPaused && !$resumeStr): ?>
            <div class="mt-2">
                <a href="/public/student/dashboard.php" class="btn btn-sm btn-warning fw-bold w-100 rounded-3">
                    ફરી શરૂ કરવાની તારીખ સેટ કરો
                </a>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Course End Date Summary (Using Exact Site Logic) -->
    <?php if ($isJoined): ?>
    <div class="card-app mb-3">
        <div class="card-title mb-2">
            <span><i class="bi bi-calendar-check me-2 text-primary"></i>અંતિમ તારીખ (End Date) ગણતરી</span>
        </div>
        <div class="info-row">
            <span class="info-label">કોર્સ શરૂઆત</span>
            <span class="info-value"><?= $entryStr ? date('d M, Y', strtotime($entryStr)) : 'N/A' ?></span>
        </div>
        <div class="info-row">
            <span class="info-label">મૂળ અંતિમ તારીખ</span>
            <span class="info-value"><?= !empty($s['base_expiry_date']) ? date('d M, Y', strtotime($s['base_expiry_date'])) : 'N/A' ?></span>
        </div>
        <div class="info-row">
            <span class="info-label">ક્લાસ તરફથી રજાઓ</span>
            <span class="info-value text-danger">+<?= $courseHolidaysCount ?> દિવસ</span>
        </div>
        <?php if ($totalExtensionDays > 0): ?>
        <div class="info-row">
            <span class="info-label">મંજૂર એક્સટેન્શન</span>
            <span class="info-value text-warning">+<?= $totalExtensionDays ?> દિવસ</span>
        </div>
        <?php endif; ?>
        <div class="info-row">
            <span class="info-label fw-bold text-dark">અંતિમ તારીખ (Final End Date)</span>
            <span class="info-value fw-bold text-primary">
                <?= $isPaused ? 'Pause (ફરી શરૂ થયે નક્કી થશે)' : ($finalEndStr ? date('d M, Y', strtotime($finalEndStr)) : 'N/A') ?>
            </span>
        </div>
    </div>
    <?php endif; ?>

    <!-- Monthly Calendar Grid -->
    <div class="card-app mb-3">
        <div class="ds-cal-head">
            <a href="?ym=<?= urlencode($prevYm) ?>" class="ds-cal-nav" aria-label="Previous Month"><i class="bi bi-chevron-left"></i></a>
            <div class="fw-bold text-dark"><?= htmlspecialchars($monthTitle) ?></div>
            <a href="?ym=<?= urlencode($nextYm) ?>" class="ds-cal-nav" aria-label="Next Month"><i class="bi bi-chevron-right"></i></a>
        </div>

        <div class="ds-cal-grid">
            <div class="ds-cal-dow">રવિ</div>
            <div class="ds-cal-dow">સોમ</div>
            <div class="ds-cal-dow">મંગળ</div>
            <div class="ds-cal-dow">બુધ</div>
            <div class="ds-cal-dow">ગુરુ</div>
            <div class="ds-cal-dow">શુક્ર</div>
            <div class="ds-cal-dow">શનિ</div>

            <?php for ($i = 0; $i < $firstWeekday; $i++): ?>
                <div class="ds-cal-cell is-empty"></div>
            <?php endfor; ?>

            <?php for ($day = 1; $day <= $daysInMonth; $day++):
                $dateStr = $reqYm . '-' . str_pad((string)$day, 2, '0', STR_PAD_LEFT);
                $dow = ($firstWeekday + $day - 1) % 7;
                $cls = ['ds-cal-cell'];
                $titleAttr = '';
                if ($dateStr === $todayStr) $cls[] = 'is-today';
                if (isset($holidayMap[$dateStr])) {
                    $cls[] = 'is-holiday';
                    $titleAttr = $holidayMap[$dateStr];
                } elseif ($dateStr === $entryStr) {
                    $cls[] = 'is-start';
                    $titleAttr = 'કોર્સ શરૂઆત';
                } elseif ($dateStr === $finalEndStr && !$isPaused) {
                    $cls[] = 'is-end';
                    $titleAttr = 'અંતિમ તારીખ';
                } elseif ($dateStr === $pausedAtStr || $dateStr === $resumeStr) {
                    $cls[] = 'is-pause';
                    $titleAttr = $dateStr === $pausedAtStr ? 'Pause તારીખ' : 'ફરી શરૂ કરવાની તારીખ';
                } elseif ($dow === 0) {
                    $cls[] = 'is-sun';
                }
            ?>
                <div class="<?= implode(' ', $cls) ?>" <?= $titleAttr ? 'title="' . htmlspecialchars($titleAttr) . '"' : '' ?>>
                    <span><?= $day ?></span>
                </div>
            <?php endfor; ?>
        </div>

        <div class="ds-cal-legend">
            <span><span class="ds-leg-dot" style="background:#fee2e2;border:1px solid #fca5a5;"></span>ક્લાસ રજા</span>
            <span><span class="ds-leg-dot" style="background:#dcfce7;border:1px solid #86efac;"></span>શરૂઆત</span>
            <span><span class="ds-leg-dot" style="background:#dbeafe;border:1px solid #93c5fd;"></span>અંતિમ તારીખ</span>
            <?php if ($pausedAtStr || $resumeStr): ?>
                <span><span class="ds-leg-dot" style="background:#fef3c7;border:1px solid #fcd34d;"></span>Pause / Resume</span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Class Holidays List -->
    <div class="card-app">
        <div class="card-title">
            <span><i class="bi bi-calendar-x me-2 text-danger"></i>ક્લાસ તરફથી જાહેર રજાઓ</span>
            <span class="text-muted small"><?= count($upcomingHolidays) ?> આગામી</span>
        </div>
        <?php if (empty($holidays)): ?>
            <div class="text-center text-muted py-3 small">તમારી બેચ માટે હાલ કોઈ રજા નોંધાયેલ નથી.</div>
        <?php else: ?>
            <div class="ds-feed-group">
                <?php foreach (array_reverse($holidays) as $h):
                    $isUp = $h['holiday_date'] >= $todayStr;
                ?>
                    <div class="p-2 px-3 rounded-3 border d-flex justify-content-between align-items-center" style="<?= $isUp ? 'border-color:#fca5a5 !important;' : '' ?>">
                        <div>
                            <div class="fw-bold text-dark small"><?= date('d M, Y', strtotime($h['holiday_date'])) ?></div>
                            <div class="text-muted" style="font-size:0.76rem;"><?= htmlspecialchars($h['reason'] ?: 'સંસ્થા તરફથી રજા') ?></div>
                        </div>
                        <span class="badge <?= $isUp ? 'bg-danger' : 'bg-secondary' ?>"><?= $isUp ? 'આગામી' : 'પૂર્ણ' ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
