<?php
ob_start(); // swallow accidental output from includes so it can't corrupt the .xlsx
require __DIR__ . '/../config/db.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/xlsx_writer.php';
require __DIR__ . '/../includes/marks_io.php';
// Institute ADMIN only — managers and teachers are deliberately not allowed to export marks.
require_role('admin');

$instituteId = current_institute_id();

$semester = $_GET['semester'] ?? 'first';
if (!in_array($semester, ['first', 'second'], true)) {
    $semester = 'first';
}
$sectionId = isset($_GET['section']) ? (int)$_GET['section'] : 0;
$subjectId = isset($_GET['subject']) ? (int)$_GET['subject'] : 0;

// Whatever was asked for must belong to this institute; otherwise fall back to "all".
if ($sectionId && !class_section_belongs_to_institute($conn, $sectionId, $instituteId)) {
    $sectionId = 0;
}
if ($subjectId && !subject_belongs_to_institute($conn, $subjectId, $instituteId)) {
    $subjectId = 0;
}

$rows = marks_export_rows($conn, $instituteId, $semester, $sectionId, $subjectId);

log_activity($conn, $instituteId, 'admin', current_user_id(), current_user_name(), 'Exported marks to Excel (' . $semester . ' term, ' . count($rows) . ' rows)');

$name = 'marks-' . $semester . '-term-' . date('Y-m-d') . '.xlsx';
send_xlsx_download($name, marks_export_columns(), $rows, ['text_columns' => ['Grade', 'Group', 'Semester']]);
