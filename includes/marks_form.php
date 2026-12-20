<?php
/**
 * The marks-entry table, shared by admin/marks.php and teacher/marks.php so the
 * two screens always look and behave the same.
 *
 * Expects: $students, $existingMarks, $classSectionId, $subjectId, $semester
 * (all prepared by the page that includes this file).
 *
 * Columns come from MARK_FIELDS (includes/functions.php) and add up to 100.
 * A "Total" column is calculated live as marks are typed, and again from the
 * saved values whenever the page is opened.
 *
 * Mark boxes are plain text boxes (not type="number") on purpose: a number box
 * silently throws away digits typed on a Kurdish/Arabic keyboard (٧ ٨ ٩) and
 * decimal commas, which made marks look "saved" while arriving empty. The
 * script below converts those to normal digits as the person types.
 */
$grandMax = marks_grand_max();
?>
<form method="post" id="marks-form" autocomplete="off">
  <?= csrf_field() ?>
  <input type="hidden" name="class_section_id" value="<?= (int)$classSectionId ?>">
  <input type="hidden" name="subject_id" value="<?= (int)$subjectId ?>">
  <input type="hidden" name="semester" value="<?= h($semester) ?>">
  <div class="table-responsive table-scroll">
    <table class="table marks-table">
      <thead>
        <tr>
          <th>Student</th>
          <?php foreach (MARK_FIELDS as $field => $meta): ?>
            <th><?= h(mark_field_header($field)) ?></th>
          <?php endforeach; ?>
          <th>Total (/<?= h(format_mark($grandMax)) ?>)</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($students as $st):
          $existing = $existingMarks[$st['id']] ?? null; ?>
          <tr class="marks-row">
            <td class="fw-semibold">
              <?= h(student_full_name($st)) ?>
              <input type="hidden" name="student_id[]" value="<?= (int)$st['id'] ?>">
            </td>
            <?php foreach (MARK_FIELDS as $field => $meta): ?>
              <td>
                <input type="text" inputmode="decimal" autocomplete="off" dir="ltr"
                       class="form-control form-control-sm mark-input"
                       data-max="<?= (int)$meta['max'] ?>" data-col="<?= h($field) ?>"
                       name="<?= h($field) ?>[<?= (int)$st['id'] ?>]"
                       value="<?= $existing && $existing[$field] !== null ? h(format_mark($existing[$field])) : '' ?>">
              </td>
            <?php endforeach; ?>
            <td class="fw-bold mark-total-cell"><span class="mark-total">—</span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div id="marks-form-error" class="text-danger small mt-2" style="display:none;">
    Some marks are not valid numbers or are higher than the maximum — fix the red boxes, then save.
  </div>
  <button type="submit" class="btn btn-brand mt-2"><i class="bi bi-save me-1"></i>Save all marks</button>
</form>
<script>
(function () {
  var form = document.getElementById('marks-form');
  if (!form) return;

  // Kurdish/Arabic/Persian digits and decimal marks -> plain "0-9" and ".".
  var DIGITS = {'٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9',
                '۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9',
                '٫':'.','،':'.',',':'.'};
  function clean(v) {
    v = v.replace(/[٠-٩۰-۹٫،,]/g, function (c) { return DIGITS[c]; });
    return v.replace(/[^0-9.]/g, '').replace(/^(\d*\.\d*).*$/, '$1'); // digits + a single dot only
  }
  function fmt(n) { return (Math.round(n * 100) / 100).toString(); }

  function isBad(input) {
    if (input.value === '') return false;
    var n = parseFloat(input.value);
    return isNaN(n) || n > parseFloat(input.getAttribute('data-max'));
  }

  function refreshRow(row) {
    var sum = 0, any = false;
    row.querySelectorAll('.mark-input').forEach(function (inp) {
      var bad = isBad(inp);
      inp.classList.toggle('is-invalid', bad);
      if (inp.value !== '' && !bad) { sum += parseFloat(inp.value); any = true; }
    });
    row.querySelector('.mark-total').textContent = any ? fmt(sum) : '—';
  }

  var rows = form.querySelectorAll('.marks-row');
  rows.forEach(refreshRow);

  form.addEventListener('input', function (e) {
    if (!e.target.classList.contains('mark-input')) return;
    var cleaned = clean(e.target.value);
    if (cleaned !== e.target.value) e.target.value = cleaned;
    refreshRow(e.target.closest('.marks-row'));
  });

  // Enter = go to the same column on the next student (instead of submitting the whole form).
  form.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' || !e.target.classList.contains('mark-input')) return;
    e.preventDefault();
    var col = e.target.getAttribute('data-col');
    var row = e.target.closest('.marks-row').nextElementSibling;
    while (row && !row.classList.contains('marks-row')) row = row.nextElementSibling;
    var next = row ? row.querySelector('.mark-input[data-col="' + col + '"]') : null;
    if (next) { next.focus(); next.select(); }
  });

  form.addEventListener('submit', function (e) {
    var bad = form.querySelector('.mark-input.is-invalid');
    document.getElementById('marks-form-error').style.display = bad ? 'block' : 'none';
    if (bad) { e.preventDefault(); bad.focus(); }
  });
})();
</script>