## 2026-12-06 — fix(bindings): surface stale cross-campus LINE bindings for super admins and tighten director scope (#4075)
<!-- release-notes: staff_update=staff-2026-12-06-4075-stale-line-binding-superadmin -->

- Super admins can now filter 家長 LINE 綁定 by「分校不符（轉校舊綁定）」, see the mismatch count in stats, and view each stale row's original `binding_campus_name` alongside the student's current campus before unbinding.
- Tightened multi-campus director queries in `BindingService::pageBindings()` and `listBindings()` with `whereColumn('student_line_bindings.campus_id', 'Student.CampusID')` so stale cross-campus bindings never appear in director lists.
