<?php
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/functions.php';
require_role('admin', 'manager');

$instituteId = current_institute_id();

$sections = all_class_sections($conn, $instituteId);
$departments = all_departments($conn, $instituteId);

$classSectionId = isset($_GET['section']) ? (int)$_GET['section'] : 0;
$subjectId = isset($_GET['subject']) ? (int)$_GET['subject'] : 0;
$semester = $_GET['semester'] ?? 'first';
if (!in_array($semester, ['first', 'second'], true)) {
    $semester = 'first';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $classSectionId = (int)($_POST['class_section_id'] ?? 0);
    $subjectId = (int)($_POST['subject_id'] ?? 0);
    $semester = in_array($_POST['semester'] ?? '', ['first', 'second'], true) ? $_POST['semester'] : 'first';

    if (!class_section_belongs_to_institute($conn, $classSectionId, $instituteId)
        || !subject_belongs_to_institute($conn, $subjectId, $instituteId)
        || !subject_in_class_section($conn, $subjectId, $classSectionId)) {
        flash_set('danger', 'Class section or subject not found.');
        header('Location: ' . base_url('admin/marks.php'));
        exit;
    }

    // Validates every row, saves what is valid, and reports honestly what was (not) stored.
    $result = process_marks_submission($conn, $classSectionId, $subjectId, $semester, null);
    if ($result['saved'] > 0) {
        log_activity($conn, $instituteId, 'admin', current_user_id(), current_user_name(), "Saved marks for section #$classSectionId / subject #$subjectId ($semester term)");
    }
    marks_submission_flash($result);
    header('Location: ' . base_url('admin/marks.php') . "?section=$classSectionId&subject=$subjectId&semester=$semester");
    exit;
}

$students = [];
$existingMarks = [];
$subjectsForSection = [];
$selectedSectionDept = null;

if ($classSectionId && class_section_belongs_to_institute($conn, $classSectionId, $instituteId)) {
    foreach ($sections as $s) {
        if ((int)$s['id'] === $classSectionId) {
            $selectedSectionDept = (int)$s['department_id'];
            break;
        }
    }
    if ($selectedSectionDept) {
        $subjectsForSection = subjects_for_department($conn, $selectedSectionDept, $instituteId);
    }
    $students = students_in_section($conn, $classSectionId);
    if ($subjectId && subject_belongs_to_institute($conn, $subjectId, $instituteId)) {
        $existingMarks = marks_for_section($conn, $classSectionId, $subjectId, $semester);
    }
} else {
    $classSectionId = 0;
}

$pageTitle = 'Marks Entry';
$role = 'admin';
$activePage = 'marks';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<div class="panel">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
    <div class="panel-title mb-0">Select class, subject & semester</div>
    <?php if (current_role() === 'admin'): // Excel export/import is for the institute admin only — not managers or teachers. ?>
      <div class="d-flex gap-2 flex-wrap">
        <a href="<?= base_url('admin/marks_export.php') ?>?<?= h(http_build_query(['section' => $classSectionId ?: null, 'subject' => $subjectId ?: null, 'semester' => $semester])) ?>"
           class="btn btn-sm btn-outline-secondary"><i class="bi bi-file-earmark-excel me-1"></i>Export to Excel</a>
        <a href="<?= base_url('admin/marks_import.php') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-upload me-1"></i>Import from Excel</a>
      </div>
    <?php endif; ?>
  </div>
  <form method="get" class="row g-2 align-items-end">
    <div class="col-md-4">
      <label class="form-label">Class section</label>
      <select name="section" id="section_select" class="form-select" onchange="this.form.submit()" required>
        <option value="">Select...</option>
        <?php foreach ($sections as $s): ?>
          <option value="<?= (int)$s['id'] ?>" <?= $classSectionId === (int)$s['id'] ? 'selected' : '' ?>><?= h(class_section_label($s)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-4">
      <label class="form-label">Subject</label>
      <select name="subject" class="form-select" onchange="this.form.submit()" <?= $classSectionId ? '' : 'disabled' ?>>
        <option value="">Select...</option>
        <?php foreach ($subjectsForSection as $sub): ?>
          <option value="<?= (int)$sub['id'] ?>" <?= $subjectId === (int)$sub['id'] ? 'selected' : '' ?>><?= h($sub['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <label class="form-label">Semester</label>
      <select name="semester" class="form-select" onchange="this.form.submit()">
        <option value="first" <?= $semester === 'first' ? 'selected' : '' ?>>First term</option>
        <option value="second" <?= $semester === 'second' ? 'selected' : '' ?>>Second term</option>
      </select>
    </div>
  </form>
</div>

<?php if ($classSectionId && $subjectId): ?>
  <div class="panel">
    <div class="panel-title">Enter marks (<?= count($students) ?> students)</div>
    <?php if (!$students): ?>
      <div class="empty-state"><i class="bi bi-people"></i>No students in this class section yet.</div>
    <?php else: ?>
      <?php require __DIR__ . '/../includes/marks_form.php'; ?>
    <?php endif; ?>
  </div>
<?php elseif ($classSectionId): ?>
  <div class="panel"><div class="empty-state"><i class="bi bi-journal-bookmark"></i>Choose a subject to enter marks.</div></div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
