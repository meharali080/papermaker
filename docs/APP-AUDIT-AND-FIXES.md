# PaperMaker App — Audit, Bugs, Fixes & Improvements

This document summarizes how the app works, issues found, fixes applied, and recommended improvements (including paper generation steps and final printing).

---

## How the app works

### Entry & routing
- **Public**: `index.php` = SEO homepage; logged-in users are redirected by role to `/admin/dashboard`, `/teacher`, or `/school`.
- **Auth**: `login.php` / `logout.php`; session stores `id`, `name`, `username`, `role`, `school_id`. Helpers in `includes/auth.php` (`require_login()`, `require_role()`, `csrf_token()`).
- **App shell**: `app.php` is the main dashboard. It reads `?page=` (or from `.htaccess` rewrite), loads the route from `includes/app_router.php`, checks `pm_app_can_access()`, then includes the route’s PHP file into `#pmContent`.
- **SPA content**: `app_content.php` is used by the front end to fetch partial HTML for a given `page` (e.g. for sidebar navigation without full reload). `.htaccess` maps `/app/content` → `app_content.php`.
- **Pretty URLs**: `.htaccess` rewrites paths like `/admin/dashboard`, `/teacher/manual-paper`, `/school/papers/saved` to `app.php?page=...`. `includes/sidebar.php` and `assets/js/app.js` use role-aware pretty links and `pathToPage` / `pageToPrettyUrl` so the address bar stays clean.

### Paper generation flow (manual)
1. **Step 1**: Select syllabus pattern (if any) and class.
2. **Step 2**: Select subject.
3. **Step 3**: Optionally select units/chapters (or continue with all).
4. **Step 4**: Configure question types (marks, counts, sections), paper layout (medium, size, font, time, term), then click “Next” to **generate**.
5. **Step 5**: Server fetches candidate questions, stores them in session; user selects which questions to include, then submits “View Paper”.
6. **Step 6**: Generated paper is shown (header, instructions, questions by section). User can **Edit**, **Print**, **Save Paper**, or **Generate Another**.

Session keeps: pattern, class, subject, chapters, total marks, exam time, paper layout, candidates, qconfig, selected questions, and (after finalize) `paper_generations.id` for linking saved papers.

### Saved papers
- **List**: `pages/saved_papers.php` (role-scoped: teacher/school see their school; super_admin sees all). Table shows class, subject, type, marks, questions, created by/date. Actions: Print (opens view in new tab), Delete (with confirmation).
- **View/print**: `saved-paper-view.php?id=<id>` shows the stored `paper_html` with print button; access is restricted by school for non–super_admins.

### Database (high level)
- Tenant: `schools`; `users` (roles: super_admin, school_admin, teacher); `permissions` per school.
- Content: `classes`, `subjects` (with optional publisher/series), `syllabus_patterns`, `global_units`, `question_banks`, `school_question_banks`, `questions`.
- Paper: `paper_generations` (log per generation), `saved_papers` (HTML snapshot, optional `generation_id`).

---

## Bugs and URL glitches found (and fixed)

### 1. **pathToPage URL glitch** (fixed)
- **Issue**: `/teacher` and `/school` were mapped to `paper_generator_demo` and `classes_subjects_demo` respectively, while `.htaccess` serves **dashboard (home)** for both. So the SPA could treat the wrong page as active (e.g. after refresh or history).
- **Fix**: In `assets/js/app.js`, `pathToPage` now returns `'home'` for paths that end with `/teacher` or `/school` only. More specific paths (e.g. `/teacher/paper-generator`, `/school/classes-and-subjects`) are still mapped to their correct pages.

### 2. **pageToPrettyUrl for “home”** (fixed)
- **Issue**: For page `'home'`, the JS always built `admin/dashboard`, so teachers/schools would get the wrong URL when navigating to dashboard.
- **Fix**: `pageToPrettyUrl('home')` is now role-aware: super_admin → `admin/dashboard`, teacher → `teacher`, school_admin → `school`.

### 3. **saved-paper-view.php CSS 404** (fixed)
- **Issue**: The view page referenced `assets/css/bootstrap.min.css`, which does not exist (Bootstrap is loaded from CDN elsewhere).
- **Fix**: `saved-paper-view.php` now uses the same CDN Bootstrap and Font Awesome as the rest of the app, plus `assets/css/app.css` and `assets/css/print.css` for consistent layout and print styling.

### 4. **Save Paper on Step 6 missing** (fixed)
- **Issue**: Step 6 had no “Save Paper” button or server logic. `pmSavePaper()` in `app.js` expected `#pmSavePaperBtn` and `#pmSavePaperCsrf`, which were never rendered, so the feature was dead.
- **Fix**:
  - **Backend**: In `generate_paper.php`, added an early POST handler for `save_paper`: checks CSRF, validates `paper_html`, uses session for `school_id`, `user_id`, `class_id`, `subject_id`, `pm_paper_generation_id`, builds a title (class/subject/date), and inserts into `saved_papers`. On error returns 4xx/5xx with JSON; on success returns JSON when `X-PM-PARTIAL` is set, or redirects to the correct “saved papers” list by role.
  - **Session**: When finalizing questions (Step 5 → 6), the insert into `paper_generations` now stores `lastInsertId()` in `$_SESSION['pm_paper_generation_id']` for linking the saved paper to the generation. Reset flow clears this.
  - **UI**: On Step 6, added a “Save Paper” button and a hidden CSRF input so `pmSavePaper()` can run. Saved papers then appear under Saved Papers and can be printed from there.

---

## Improvements made (paper generation & final printing)

- **Save Paper after generation**: Users can now save the generated paper (Step 6) so it appears in **Saved Papers**, with correct school/user/class/subject and optional link to `paper_generations`. Print remains available from Step 6 and from the saved paper view.
- **Clear step flow**: Steps 1–6 are unchanged in purpose; the only behavioral change is that Step 6 now supports saving and uses the same print styling as the rest of the app (including `saved-paper-view.php`).

---

## Recommended improvements (not yet done)

### Security & robustness
- **CSRF**: Ensure every state-changing POST (e.g. delete, mark read, save) uses and verifies `csrf_token()` (most already do).
- **Input validation**: Consistently validate and bound all GET/POST (e.g. IDs, limits) and enforce `school_id` / ownership wherever needed.
- **uploads/**: If you add file uploads, keep them in a dedicated directory with execution disabled (e.g. `.htaccess` or server config).

### URLs & routing
- **Organization profile**: Sidebar link for “Organization Profile” still goes to `app.php?page=org_profile_demo`. Consider a pretty URL (e.g. `/school/profile`) and a matching rewrite rule.
- **Saved paper view**: You could add a rewrite like `/saved-paper/<id>` → `saved-paper-view.php?id=<id>` for cleaner links.
- **app/content**: Ensure all client-side fetches use the same base (e.g. `base_url('app/content')` or your app base) so it works in subdirectories; `pages/classes_subjects_demo.php` had a hardcoded `app_content.php` reference that may need to use the app base.

### Paper generation & print
- **Total marks on Step 4**: The “Total Marks” display is computed from question-type config; you could optionally validate that it matches or is close to the intended exam total and show a warning if not.
- **PDF export**: Add an optional “Download PDF” from Step 6 or saved view (e.g. via a PHP PDF library or browser print-to-PDF) if required.
- **Print styles**: `assets/css/print.css` is included where needed; keep refining (margins, page breaks, headers) for best A4/Letter output.

### Data & schema
- **saved_papers**: Already has `generation_id`; ensure it’s set whenever a paper is saved from the generator so reports and “re-generate similar” features can use it later if you add them.
- **config.php**: `includes/config.php` holds DB credentials; keep it out of version control or use env vars in production.

### UX
- **Step 5 “Auto Select”**: Already randomizes and selects by config; you could add a “Shuffle and auto-select again” to get a different set without going back to Step 4.
- **Success message after Save**: The JS already shows “Saved” on success; you could add a short toast or link (“View in Saved Papers”) for clarity.

---

## File change summary

| File | Change |
|------|--------|
| `assets/js/app.js` | pathToPage: `/teacher` and `/school` → `'home'`; pageToPrettyUrl: `'home'` role-aware. |
| `saved-paper-view.php` | Bootstrap/Font Awesome via CDN; added `print.css`; removed missing `bootstrap.min.css`. |
| `generate_paper.php` | Save Paper: early POST handler, CSRF + validation, insert into `saved_papers`; store `pm_paper_generation_id` on finalize; reset clears it; Step 6: Save button + hidden CSRF. |

---

## Quick test checklist

- [ ] Login as teacher → dashboard at `/teacher`; sidebar “Manual Paper” → Steps 1–6; at Step 6 use **Save Paper** then open **Saved Papers** and print from there.
- [ ] Login as school_admin → same flow from `/school/manual-paper`; confirm saved paper is school-scoped.
- [ ] Login as super_admin → select school then generate/save; confirm saved paper appears under admin saved papers.
- [ ] Open a saved paper via “Print” from Saved Papers list → check layout and that print CSS loads (no 404).
- [ ] After “Generate Another”, generate again and save → confirm new row in Saved Papers and correct class/subject/title.

This completes the audit, bug fixes, and the extension of paper generation steps with a proper **Save Paper** and reliable **final printing** from both Step 6 and Saved Papers.
