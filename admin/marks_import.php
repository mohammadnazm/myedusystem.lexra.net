<?php
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/xlsx_reader.php';
require __DIR__ . '/../includes/marks_io.php';
// Institute ADMIN only — managers and teachers are deliberately not allowed to import marks.
require_role('admin');

$instituteId = current_institute_id();
$sessionKey = 'marks_import_preview_' . $instituteId;

$step = 'upload'; // upload | preview | done
$preview = null;
$doneCount = 0;
$defaultSemester = in_array($_POST['default_semester'] ?? $_GET['semester'] ?? '', ['first', 'second'], true)
    ? ($_POST['default_semester'] ?? $_GET['semester']) : 'first';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    if ($action === 'preview') {
        if (empty($_FILES['import_file']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
            flash_set('danger', 'Please choose a .xlsx or .csv file to upload.');
        } else {
            $ext = strtolower(pathinfo($_FILES['import_file']['name'], PATHINFO_EXTENSION));
            $tmpPath = $_FILES['import_file']['tmp_name'];
            $rows = null;
            $readError = null;

            if ($ext === 'xlsx') {
                if (!xlsx_support_available()) {
                    $readError = 'This server\'s PHP is missing the ' . implode(' and ', xlsx_missing_extensions()) . ' extension, so .xlsx files can\'t be read. Enable it in php.ini, or save the sheet as "CSV UTF-8" and upload that instead.';
                } else {
                    $rawRows = read_xlsx_first_sheet($tmpPath);
                    $rows = $rawRows !== null ? xlsx_rows_to_assoc($rawRows) : null;
                    if ($rows === null) {
                        $readError = 'That .xlsx file could not be read — it may be corrupted, password-protected, or not a real Excel file.';
                    }
                }
            } elseif ($ext === 'csv') {
                $csvError = null;
                $rows = parse_csv_upload($tmpPath, $csvError);
                if ($rows === null) {
                    $readError = $csvError ?: 'That .csv file could not be read.';
                }
            } else {
                $readError = 'Please upload a .xlsx or .csv file (that file looked like a ".' . h($ext) . '").';
            }

            if ($readError) {
                flash_set('danger', $readError);
            } else {
                $preview = build_marks_import_preview($conn, $instituteId, $rows, $defaultSemester);
                if (!empty($preview['fatal'])) {
                    flash_set('danger', $preview['fatal']);
                    $preview = null;
                } elseif (!$preview['valid'] && !$preview['errors']) {
                    flash_set('warning', 'That file has no marks to import (every mark cell was empty).');
                    $preview = null;
                } else {
                    $_SESSION[$sessionKey] = ['valid' => $preview['valid'], 'generated_at' => time()];
                    $step = 'preview';
                }
            }
        }
    } elseif ($action === 'confirm') {
        $stored = $_SESSION[$sessionKey] ?? null;
        if (!$stored || empty($stored['valid']) || time() - ($stored['generated_at'] ?? 0) > 1800) {
            unset($_SESSION[$sessionKey]);
            flash_set('danger', 'Nothing to import (or the preview expired) — please upload the file again.');
        } else {
            @set_time_limit(300);
            $result = apply_marks_import($conn, $instituteId, $stored['valid']);
            unset($_SESSION[$sessionKey]);
            if (isset($result['error'])) {
                flash_set('danger', $result['error']);
            } else {
                $doneCount = $result['saved'];
                log_activity($conn, $instituteId, 'admin', current_user_id(), current_user_name(), 'Imported marks from Excel (' . $doneCount . ' rows)');
                $step = 'done';
            }
        }
    } elseif ($action === 'cancel') {
        unset($_SESSION[$sessionKey]);
        header('Location: ' . base_url('admin/marks_import.php'));
        exit;
    }
}

$pageTitle = 'Import Marks';
$role = 'admin';
$activePage = 'marks';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/sidebar.php';
?>
<div class="panel content-fill">
  <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div class="panel-title mb-0">Import marks from Excel</div>
    <a href="<?= base_url('admin/marks.php') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to marks entry</a>
  </div>

  <?php if ($step === 'upload'): ?>
    <p class="text-muted small mb-2">
      Upload a <code>.xlsx</code> or <code>.csv</code> file in the same layout as the export. The easiest way is to
      <strong>export the marks</strong> from the Marks Entry page (the file already lists every student and subject,
      with marks that are already entered), fill in or fix the mark columns, and upload it here.
    </p>
    <ul class="text-muted small mb-3">
      <li>Rows are matched by <strong>Student ID</strong> and <strong>Subject ID</strong> (or the Subject name) — don't change those columns.</li>
      <li>Allowed marks: <?php foreach (MARK_FIELDS as $f => $m): ?><strong><?= h($m['label']) ?></strong> 0–<?= (int)$m['max'] ?>; <?php endforeach; ?>
        total <?= h(format_mark(marks_grand_max())) ?>. Kurdish/Arabic digits (٠١٢٣) and decimal commas are accepted.</li>
      <li>An <strong>empty mark cell leaves the existing mark unchanged</strong> — it never erases anything. The <strong>Total</strong> column is recalculated by the system.</li>
      <li>You see a preview first; nothing is saved until you confirm, and if anything fails nothing is changed.</li>
    </ul>

    <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="preview">
      <div class="col-sm-5">
        <label class="form-label">File</label>
        <input type="file" name="import_file" accept=".xlsx,.csv" class="form-control" required>
      </div>
      <div class="col-sm-3">
        <label class="form-label">Semester (if the file has no Semester column)</label>
        <select name="default_semester" class="form-select">
          <option value="first" <?= $defaultSemester === 'first' ? 'selected' : '' ?>>First term</option>
          <option value="second" <?= $defaultSemester === 'second' ? 'selected' : '' ?>>Second term</option>
        </select>
      </div>
      <div class="col-sm-3">
        <button type="submit" class="btn btn-brand"><i class="bi bi-upload me-1"></i>Upload &amp; preview</button>
      </div>
    </form>

  <?php elseif ($step === 'preview'): ?>
    <?php $valid = $preview['valid']; $errors = $preview['errors']; $ignoredCols = $preview['ignored'] ?? []; ?>
    <div class="alert alert-<?= $errors ? 'warning' : 'success' ?> py-2 mb-3">
      <?= count($valid) ?> row(s) ready to import.
      <?php if ($errors): ?><?= count($errors) ?> row(s) have problems and will be skipped.<?php endif; ?>
      <?php if (!empty($preview['blank'])): ?><?= (int)$preview['blank'] ?> row(s) had no marks filled in and are ignored.<?php endif; ?>
    </div>

    <?php if ($ignoredCols): ?>
      <div class="alert alert-info py-2 small mb-3">
        These columns weren't recognised and will be ignored: <strong><?= h(implode(', ', $ignoredCols)) ?></strong>.
      </div>
    <?php endif; ?>

    <?php if ($errors): ?>
      <div class="mb-3">
        <div class="fw-semibold small mb-1 text-warning-emphasis">Rows that will be skipped</div>
        <div class="table-scroll table-scroll-sm">
          <table class="table table-sm">
            <thead><tr><th>Line</th><th>Student</th><th>Problem</th></tr></thead>
            <tbody>
              <?php foreach ($errors as $e): ?>
                <tr><td><?= (int)$e['line'] ?></td><td><?= h($e['name']) ?></td><td class="text-danger small"><?= h(implode('; ', $e['messages'])) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($valid): ?>
      <div class="fw-semibold small mb-1">Rows ready to import</div>
      <div class="table-scroll mb-3">
        <table class="table table-sm">
          <thead>
            <tr>
              <th>Student</th><th>Subject</th><th>Semester</th>
              <?php foreach (array_keys(MARK_FIELDS) as $f): ?><th><?= h(mark_field_header($f)) ?></th><?php endforeach; ?>
              <th>Total in file</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($valid as $r): ?>
              <tr>
                <td><?= h($r['student_name']) ?></td>
                <td class="small"><?= h($r['subject_name']) ?></td>
                <td class="small text-muted"><?= $r['semester'] === 'first' ? 'First term' : 'Second term' ?></td>
                <?php foreach (array_keys(MARK_FIELDS) as $f): ?>
                  <td><?= $r['marks'][$f] !== null ? h(format_mark($r['marks'][$f])) : '<span class="text-muted">unchanged</span>' ?></td>
                <?php endforeach; ?>
                <td class="fw-bold"><?= $r['total'] !== null ? h(format_mark($r['total'])) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <form method="post" class="d-flex gap-2">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="confirm">
        <button type="submit" class="btn btn-brand"><i class="bi bi-check2-circle me-1"></i>Confirm — import <?= count($valid) ?> row(s)</button>
        <button type="submit" name="action" value="cancel" class="btn btn-outline-secondary" formnovalidate>Cancel</button>
      </form>
    <?php else: ?>
      <form method="post">
        <?= csrf_field() ?>
        <button type="submit" name="action" value="cancel" class="btn btn-outline-secondary">Start over</button>
      </form>
    <?php endif; ?>

  <?php elseif ($step === 'done'): ?>
    <div class="alert alert-success py-2 mb-3"><?= (int)$doneCount ?> row(s) of marks imported.</div>
    <a href="<?= base_url('admin/marks.php') ?>" class="btn btn-brand">Go to marks entry</a>
    <a href="<?= base_url('admin/marks_import.php') ?>" class="btn btn-outline-secondary">Import another file</a>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>