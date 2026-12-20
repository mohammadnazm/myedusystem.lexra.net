<?php
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/functions.php';
require_role('student');

$studentId = current_user_id();
$semester = $_GET['semester'] ?? 'first';
if (!in_array($semester, ['first', 'second'], true)) {
    $semester = 'first';
}

$stmt = $conn->prepare(
    "SELECT sub.name AS subject_name, m.quiz_assignment, m.participation, m.first_term, m.final
     FROM subjects sub
     JOIN students st ON st.class_section_id IN (SELECT class_section_id FROM class_sections WHERE department_id = sub.department_id)
     LEFT JOIN marks m ON m.subject_id = sub.id AND m.student_id = st.id AND m.semester = ?
     WHERE st.id = ?
     ORDER BY sub.name"
);
$stmt->bind_param('si', $semester, $studentId);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Only show subjects that actually have at least one mark entered for this student.
$rows = array_values(array_filter($rows, function ($r) {
    foreach (array_keys(MARK_FIELDS) as $f) {
        if ($r[$f] !== null) return true;
    }
    return false;
}));

$pageTitle = 'My Marks';
$role = 'student';
$activePage = 'dashboard';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<div class="panel content-fill">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div class="panel-title mb-0">Welcome, <?= h(current_user_name()) ?></div>
    <form method="get">
      <select name="semester" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="first" <?= $semester === 'first' ? 'selected' : '' ?>>First term</option>
        <option value="second" <?= $semester === 'second' ? 'selected' : '' ?>>Second term</option>
      </select>
    </form>
  </div>

  <?php if (!$rows): ?>
    <div class="empty-state"><i class="bi bi-journal-bookmark"></i>No marks have been added for this term yet.</div>
  <?php else: ?>
    <div class="table-scroll">
    <table class="table">
      <thead>
        <tr>
          <th>Subject</th>
          <?php foreach (MARK_FIELDS as $field => $meta): ?>
            <th><?= h(mark_field_header($field)) ?></th>
          <?php endforeach; ?>
          <th>Total (/<?= h(format_mark(marks_grand_max())) ?>)</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $total = marks_total($r);
        ?>
          <tr>
            <td class="fw-semibold"><?= h($r['subject_name']) ?></td>
            <?php foreach (MARK_FIELDS as $field => $meta): ?>
              <td><?= $r[$field] !== null ? h(format_mark($r[$field])) : '—' ?></td>
            <?php endforeach; ?>
            <td class="fw-bold"><?= $total !== null ? h(format_mark($total)) : '—' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
