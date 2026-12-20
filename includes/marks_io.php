<?php
/**
 * Excel/CSV export and import of marks (admin only — the pages that use this
 * call require_role('admin')).
 *
 * File layout (one row per student per subject per semester):
 *   Student ID | Full Name | Department | Grade | Group | Subject ID | Subject |
 *   Semester | <one column per MARK_FIELDS entry, e.g. "Quiz (/10)"> | Total (/100)
 *
 * Import rules:
 *  - Rows are matched by Student ID + Subject (+ Semester). Name/Department/
 *    Grade/Group are for reading only and are ignored on import.
 *  - An EMPTY mark cell leaves whatever is already stored untouched (it never
 *    wipes a mark). To clear a mark, clear it on the Marks Entry screen.
 *  - "Total" is always recalculated by the system and ignored on import.
 *  - Every row is checked against THIS institute's own students and subjects,
 *    so a tampered or wrong file can never reach another institute's data.
 *  - The import is all-or-nothing: if the database rejects any row, nothing is
 *    changed.
 */

const MARKS_EXPORT_INFO_COLUMNS = ['Student ID', 'Full Name', 'Department', 'Grade', 'Group', 'Subject ID', 'Subject', 'Semester'];

/** Header row of the Excel file, in order. */
function marks_export_columns(): array
{
    $cols = MARKS_EXPORT_INFO_COLUMNS;
    foreach (array_keys(MARK_FIELDS) as $field) {
        $cols[] = mark_field_header($field);
    }
    $cols[] = 'Total (/' . format_mark(marks_grand_max()) . ')';
    return $cols;
}

/**
 * One row per (active student × subject of that student's department) for the
 * chosen semester, with the marks entered so far (blank where none yet) — so the
 * export doubles as a ready-to-fill template. $sectionId / $subjectId = 0 means "all".
 */
function marks_export_rows(mysqli $conn, int $instituteId, string $semester, int $sectionId = 0, int $subjectId = 0): array
{
    $sql = "SELECT s.id AS student_id, s.first_name, s.second_name, s.last_name,
                   d.name AS department_name, cs.grade, cs.class_group,
                   sub.id AS subject_id, sub.name AS subject_name,
                   m.quiz_assignment, m.first_term, m.participation, m.final
            FROM students s
            JOIN class_sections cs ON cs.id = s.class_section_id
            JOIN departments d ON d.id = cs.department_id
            JOIN subjects sub ON sub.department_id = d.id
            LEFT JOIN marks m ON m.student_id = s.id AND m.subject_id = sub.id AND m.semester = ?
            WHERE s.institute_id = ? AND d.institute_id = ? AND s.is_active = 1";
    $types = 'sii';
    $params = [$semester, $instituteId, $instituteId];
    if ($sectionId > 0) {
        $sql .= ' AND cs.id = ?';
        $types .= 'i';
        $params[] = $sectionId;
    }
    if ($subjectId > 0) {
        $sql .= ' AND sub.id = ?';
        $types .= 'i';
        $params[] = $subjectId;
    }
    $sql .= ' ORDER BY d.name, cs.grade, cs.class_group, sub.name, s.first_name, s.second_name, s.last_name, s.id';

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $cols = marks_export_columns();
    $rows = [];
    foreach ($data as $r) {
        $row = [
            'Student ID' => (int)$r['student_id'],
            'Full Name'  => student_full_name($r),
            'Department' => $r['department_name'],
            'Grade'      => (string)$r['grade'],
            'Group'      => (string)$r['class_group'],
            'Subject ID' => (int)$r['subject_id'],
            'Subject'    => $r['subject_name'],
            'Semester'   => $semester,
        ];
        foreach (array_keys(MARK_FIELDS) as $field) {
            // Numbers stay numbers so Excel can sort and sum them; blank stays blank.
            $row[mark_field_header($field)] = $r[$field] === null ? '' : (float)$r[$field];
        }
        $total = marks_total($r);
        $row[$cols[count($cols) - 1]] = $total === null ? '' : $total;
        $rows[] = $row;
    }
    return $rows;
}

/** Lower-cases a header and drops everything but letters/digits, and any "(/10)"-style note,
 *  so "Quiz (/10)", "quiz" and "QUIZ" are all the same column. */
function marks_import_header_key(string $header): string
{
    $header = preg_replace('/\([^)]*\)/u', '', $header) ?? $header;
    $header = mb_strtolower(import_clean_text(normalize_import_digits($header)));
    return preg_replace('/[^\p{L}\p{N}]+/u', '', $header) ?? '';
}

/** Which internal key each recognised header means. 'info' = for humans only, ignored. */
function marks_import_header_map(): array
{
    return [
        'studentid' => 'student_id', 'id' => 'student_id',
        'subjectid' => 'subject_id',
        'subject' => 'subject', 'subjectname' => 'subject',
        'semester' => 'semester', 'term' => 'semester',
        'quiz' => 'quiz_assignment', 'quizassignment' => 'quiz_assignment',
        '1stterm' => 'first_term', 'firstterm' => 'first_term', '1stmonth' => 'first_term', 'firstmonth' => 'first_term',
        'participation' => 'participation',
        'final' => 'final', 'finalexam' => 'final',
        'fullname' => 'info', 'name' => 'info', 'studentname' => 'info', 'department' => 'info', 'grade' => 'info',
        'group' => 'info', 'class' => 'info', 'total' => 'info',
    ];
}

/** Re-keys one raw file row by internal names. Unrecognised headers are added to $ignored. */
function marks_import_canonical_row(array $rawRow, array &$ignored = []): array
{
    $map = marks_import_header_map();
    $out = [];
    foreach ($rawRow as $header => $value) {
        $key = marks_import_header_key((string)$header);
        if ($key === '') {
            continue;
        }
        $target = $map[$key] ?? null;
        if ($target === null) {
            if (!in_array((string)$header, $ignored, true)) {
                $ignored[] = (string)$header;
            }
            continue;
        }
        if ($target !== 'info') {
            $out[$target] = (string)$value;
        }
    }
    return $out;
}

/** "first", "1", "1st term", "First term" -> 'first'; "second", "2", ... -> 'second'; else null. */
function marks_import_parse_semester(string $raw, string $default): ?string
{
    $t = mb_strtolower(import_clean_text(normalize_import_digits($raw)));
    if ($t === '') {
        return $default;
    }
    if (preg_match('/^(first|1|1st)(\b|$)/u', $t)) {
        return 'first';
    }
    if (preg_match('/^(second|2|2nd)(\b|$)/u', $t)) {
        return 'second';
    }
    return null;
}

/**
 * Checks every row of an uploaded sheet. Returns
 *   ['valid' => [...ready rows], 'errors' => [['line','name','messages'],...],
 *    'blank' => n rows with no marks at all, 'ignored' => [unrecognised headers],
 *    'total' => n data rows]   or   ['fatal' => 'message'] when the file can't work at all.
 */
function build_marks_import_preview(mysqli $conn, int $instituteId, array $rows, string $defaultSemester): array
{
    $ignored = [];
    $probe = marks_import_canonical_row($rows[0] ?? [], $ignored);
    $missing = [];
    if (!array_key_exists('student_id', $probe)) {
        $missing[] = 'Student ID';
    }
    if (!array_key_exists('subject_id', $probe) && !array_key_exists('subject', $probe)) {
        $missing[] = 'Subject ID (or Subject)';
    }
    $hasMarkColumn = false;
    foreach (array_keys(MARK_FIELDS) as $f) {
        if (array_key_exists($f, $probe)) {
            $hasMarkColumn = true;
        }
    }
    if (!$hasMarkColumn) {
        $missing[] = 'at least one mark column (' . implode(', ', array_map('mark_field_header', array_keys(MARK_FIELDS))) . ')';
    }
    if ($rows && $missing) {
        return ['fatal' => 'The first row of your file must contain the column headers. Missing: ' . implode('; ', $missing)
            . '. The easiest way to get the right file is to use "Export to Excel" on the Marks Entry page and edit that.'];
    }

    // This institute's students and subjects, loaded once (no per-row queries).
    $students = [];
    $stmt = $conn->prepare(
        "SELECT s.id, s.first_name, s.second_name, s.last_name, s.is_active, cs.department_id
         FROM students s JOIN class_sections cs ON cs.id = s.class_section_id
         WHERE s.institute_id = ?"
    );
    $stmt->bind_param('i', $instituteId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $students[(int)$r['id']] = ['name' => student_full_name($r), 'department_id' => (int)$r['department_id'], 'active' => (int)$r['is_active'] === 1];
    }
    $stmt->close();

    $subjectsById = [];
    $subjectsByName = []; // "deptId|lowercase name" => [subject ids]
    $stmt = $conn->prepare(
        "SELECT sub.id, sub.name, sub.department_id FROM subjects sub
         JOIN departments d ON d.id = sub.department_id WHERE d.institute_id = ?"
    );
    $stmt->bind_param('i', $instituteId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $subjectsById[(int)$r['id']] = ['name' => $r['name'], 'department_id' => (int)$r['department_id']];
        $subjectsByName[(int)$r['department_id'] . '|' . mb_strtolower(import_clean_text($r['name']))][] = (int)$r['id'];
    }
    $stmt->close();

    $valid = [];
    $errors = [];
    $blank = 0;
    $seen = []; // "student|subject|semester" => first line number

    foreach ($rows as $i => $rawRow) {
        $line = $i + 2; // header is line 1
        $row = marks_import_canonical_row($rawRow);
        $msgs = [];

        $studentId = (int)normalize_import_digits(import_clean_text($row['student_id'] ?? ''));
        $student = $studentId > 0 ? ($students[$studentId] ?? null) : null;
        if ($studentId <= 0) {
            $msgs[] = 'Student ID is missing or not a number';
        } elseif (!$student) {
            $msgs[] = "Student ID $studentId is not a student of this institute";
        }
        $displayName = $student['name'] ?? ('Student #' . $studentId);

        // Subject: by ID when given, otherwise by name inside the student's own department.
        $subjectId = 0;
        $rawSubjectId = import_clean_text($row['subject_id'] ?? '');
        $rawSubject = import_clean_text($row['subject'] ?? '');
        if ($rawSubjectId !== '') {
            $subjectId = (int)normalize_import_digits($rawSubjectId);
            if (!isset($subjectsById[$subjectId])) {
                $msgs[] = "Subject ID $rawSubjectId does not exist in this institute";
                $subjectId = 0;
            }
        } elseif ($rawSubject !== '' && $student) {
            $hits = $subjectsByName[$student['department_id'] . '|' . mb_strtolower($rawSubject)] ?? [];
            if (count($hits) === 1) {
                $subjectId = $hits[0];
            } elseif (count($hits) > 1) {
                $msgs[] = "Subject \"$rawSubject\" is ambiguous in this student's department — use the Subject ID column";
            } else {
                $msgs[] = "Subject \"$rawSubject\" was not found in this student's department";
            }
        } elseif ($rawSubject === '') {
            $msgs[] = 'Subject ID (or Subject) is required';
        }
        if ($subjectId && $student && $subjectsById[$subjectId]['department_id'] !== $student['department_id']) {
            $msgs[] = 'That subject does not belong to this student\'s department';
            $subjectId = 0;
        }

        $semester = marks_import_parse_semester($row['semester'] ?? '', $defaultSemester);
        if ($semester === null) {
            $msgs[] = 'Semester "' . import_clean_text($row['semester'] ?? '') . '" must be "first" or "second"';
        }

        $marks = [];
        $anyMark = false;
        foreach (MARK_FIELDS as $field => $meta) {
            [$value, $error] = parse_mark_checked($row[$field] ?? null, (float)$meta['max']);
            if ($error !== null) {
                $msgs[] = $meta['label'] . ' "' . import_clean_text($row[$field] ?? '') . '" ' . $error;
            }
            if ($value !== null) {
                $anyMark = true;
            }
            $marks[$field] = $value;
        }

        if (!$msgs && !$anyMark) {
            $blank++; // nothing to import on this row — not an error
            continue;
        }

        if (!$msgs) {
            $key = "$studentId|$subjectId|$semester";
            if (isset($seen[$key])) {
                $msgs[] = "Same student, subject and semester already appears on line {$seen[$key]}";
            } else {
                $seen[$key] = $line;
            }
        }

        if ($msgs) {
            $errors[] = ['line' => $line, 'name' => $displayName, 'messages' => $msgs];
            continue;
        }

        $valid[] = [
            'line' => $line,
            'student_id' => $studentId,
            'student_name' => $displayName,
            'subject_id' => $subjectId,
            'subject_name' => $subjectsById[$subjectId]['name'],
            'semester' => $semester,
            'marks' => $marks,
            'total' => marks_total($marks),
        ];
    }

    return ['valid' => $valid, 'errors' => $errors, 'blank' => $blank, 'ignored' => $ignored, 'total' => count($rows)];
}

/**
 * Writes the validated rows, all-or-nothing. Student/subject ownership is checked
 * AGAIN here (the preview sat in the session between the two steps), so a stale or
 * tampered preview can still never touch another institute.
 * Returns ['saved' => n] or ['error' => 'message'] (and nothing was changed).
 */
function apply_marks_import(mysqli $conn, int $instituteId, array $validRows): array
{
    $stmt = $conn->prepare(
        "SELECT s.id AS sid, sub.id AS subid
         FROM students s
         JOIN class_sections cs ON cs.id = s.class_section_id
         JOIN subjects sub ON sub.department_id = cs.department_id
         JOIN departments d ON d.id = cs.department_id
         WHERE s.institute_id = ? AND d.institute_id = ?"
    );
    $stmt->bind_param('ii', $instituteId, $instituteId);
    $stmt->execute();
    $allowed = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $allowed[(int)$r['sid'] . '|' . (int)$r['subid']] = true;
    }
    $stmt->close();

    try {
        $conn->begin_transaction();
        $saved = 0;
        foreach ($validRows as $row) {
            if (!isset($allowed[$row['student_id'] . '|' . $row['subject_id']])) {
                throw new RuntimeException('Line ' . (int)$row['line'] . ' no longer matches a student/subject of this institute.');
            }
            if (!in_array($row['semester'], ['first', 'second'], true)) {
                throw new RuntimeException('Line ' . (int)$row['line'] . ' has an invalid semester.');
            }
            if (!save_student_marks_keep_blanks($conn, (int)$row['student_id'], (int)$row['subject_id'], $row['semester'], $row['marks'])) {
                throw new RuntimeException('Line ' . (int)$row['line'] . ' could not be saved.');
            }
            $saved++;
        }
        $conn->commit();
        return ['saved' => $saved];
    } catch (Throwable $e) {
        $conn->rollback();
        return ['error' => 'Nothing was imported: ' . $e->getMessage()];
    }
}