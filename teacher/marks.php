<?php
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/functions.php';
require_role('teacher');

$teacherId = current_user_id();
$assignments = teacher_assignments($conn, $teacherId);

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

    // Server-side enforcement: never trust the client for the access boundary.
    if (!teacher_can_access($conn, $teacherId, $classSectionId, $subjectId)) {
        flash_set('danger', 'You are not assigned to that class/subject.');
        header('Location: ' . base_url('teacher/marks.php'));
        exit;
    }

    // Validates every row, saves what is valid, and reports honestly what was (not) stored.
    $result = process_marks_submission($conn, $classSectionId, $subjectId, $semester, $teacherId);
    if ($result['saved'] > 0) {
        log_activity($conn, current_institute_id(), 'teacher', $teacherId, current_user_name(), "Saved marks for section #$classSectionId / subject #$subjectId ($semester term)");
    }
    marks_submission_flash($result);
    header('Location: ' . base_url('teacher/marks.php') . "?section=$classSectionId&subject=$subjectId&semester=$semester");
    exit;
}

// Validate the requested section/subject is actually one of this teacher's assignments.
$activeAssignment = null;
foreach ($assignments as $a) {
    if ((int)$a['class_section_id'] === $classSectionId && (int)$a['subject_id'] === $subjectId) {
        $activeAssignment = $a;
        break;
    }
}
if ($classSectionId && $subjectId && !$activeAssignment) {
    flash_set('danger', 'You are not assigned to that class/subject.');
    $classSectionId = 0;
    $subjectId = 0;
}

$students = [];
$existingMarks = [];
if ($activeAssignment) {
    $students = students_in_section($conn, $classSectionId);
    $existingMarks = marks_for_section($conn, $classSectionId, $subjectId, $semester);
}

$pageTitle = 'Marks Entry';
$role = 'teacher';
$activePage = 'marks';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<div class="panel">
  <div class="panel-title">Select your class & subject</div>
  <?php if (!$assignments): ?>
    <div class="empty-state"><i class="bi bi-diagram-3"></i>No classes assigned to you yet. Contact your admin.</div>
  <?php else: ?>
    <form method="get" class="row g-2 align-items-end">
      <div class="col-md-6">
        <label class="form-label">Class & subject</label>
        <select name="combo" class="form-select" onchange="var v=this.value.split('|'); window.location.href='?section='+v[0]+'&subject='+v[1]+'&semester=<?= h($semester) ?>';">
          <option value="">Select...</option>
          <?php foreach ($assignments as $a): ?>
            <option value="<?= (int)$a['class_section_id'] ?>|<?= (int)$a['subject_id'] ?>"
              <?= ($classSectionId === (int)$a['class_section_id'] && $subjectId === (int)$a['subject_id']) ? 'selected' : '' ?>>
              <?= h($a['department_name']) ?> — Grade <?= h($a['grade']) ?> — Group <?= h($a['class_group']) ?> — <?= h($a['subject_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label">Semester</label>
        <select name="semester" class="form-select" onchange="if(document.querySelector('[name=combo]').value){var v=document.querySelector('[name=combo]').value.split('|'); window.location.href='?section='+v[0]+'&subject='+v[1]+'&semester='+this.value;}">
          <option value="first" <?= $semester === 'first' ? 'selected' : '' ?>>First term</option>
          <option value="second" <?= $semester === 'second' ? 'selected' : '' ?>>Second term</option>
        </select>
      </div>
    </form>
  <?php endif; ?>
</div>

<?php if ($activeAssignment): ?>
  <div class="panel">
    <div class="panel-title">
      <?= h($activeAssignment['subject_name']) ?> —
      <?= h($activeAssignment['department_name']) ?>, Grade <?= h($activeAssignment['grade']) ?>, Group <?= h($activeAssignment['class_group']) ?>
      (<?= count($students) ?> students)
    </div>
    <?php if (!$students): ?>
      <div class="empty-state"><i class="bi bi-people"></i>No students in this class yet.</div>
    <?php else: ?>
      <?php require __DIR__ . '/../includes/marks_form.php'; ?>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
