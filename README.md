# PaperMaker — Multi‑Tenant School Management & Automated Paper Generator (PHP + MySQL)

This project is a **multi‑tenant (school-wise)** school management foundation plus an **automated paper generator**.

It is built for:
- **PHP**: 8.2+
- **DB**: MySQL 8+
- **UI**: Bootstrap 5 + FontAwesome
- **Printing**: A4 print CSS via `@media print`

---

## What the current web app is doing (Current Features)

### Authentication (Working)
- **Login** (`login.php`)
  - Uses **PDO** to query users table.
  - Uses **bcrypt** verification with `password_verify()`.
  - Stores minimal session data: `id, name, username, role, school_id`.
- **Logout** (`logout.php`)
  - Destroys session and redirects to login.
- **Role check helpers**
  - Implemented in `includes/auth.php` (`require_login()`, `require_role([...])`).

### Dashboard (Working)
- **Dashboard** (`dashboard.php`)
  - Shows a role-aware landing page:
    - `super_admin`: placeholder message for school management module
    - `school_admin`: placeholder setup checklist
    - `teacher`: quick link to generator
  - If user has `school_id`, it fetches and displays the school name.

### Paper Generator + Print Preview (Working)
- **Generate Paper** (`generate_paper.php`)
  - For roles: **teacher** and **school_admin** only.
  - Allows selecting:
    - **Class**
    - **Subject**
    - **Chapters (optional)**
    - **Total Marks**
  - Logic:
    - Fetches **tenant-scoped** questions (`school_id` filter).
    - Randomizes using PHP `shuffle()` (avoids `ORDER BY RAND()`).
    - Picks questions until it reaches the requested total marks (or as close as possible).
  - **Preview & Print**
    - A4 format via `assets/css/print.css`
    - Dynamic header:
      - School logo (or placeholder)
      - School name + address
      - Paper meta (class, subject, marks, date)
    - Questions are numbered; marks appear on the right.

---

## Database (What’s implemented)

### SQL Schema
- File: `sql/schema.sql`

### Tables created
- **`schools`**: tenant info (name, logo path, address)
- **`users`**: login accounts with roles (`super_admin`, `school_admin`, `teacher`)
- **`classes`**: per school
- **`subjects`**: per school + class
- **`syllabus`**: chapters per school + class + subject
- **`questions`**: question bank per school + class + subject (+ optional chapter)

### Multi-tenant behavior
- Tenant tables contain **`school_id`** and queries are designed to be scoped by `school_id`.
- `super_admin` can have **`school_id = NULL`** (global).

---

## File structure (Current)

```
papermaker/
  admin/
    index.php
  assets/
    css/
      style.css
      print.css
    images/
      logo-placeholder.svg
    js/
      app.js
  includes/
    db_connect.php
    auth.php
    functions.php
    header.php
    footer.php
  sql/
    schema.sql
  teacher/
    index.php
  index.php
  login.php
  logout.php
  dashboard.php
  generate_paper.php
```

Notes:
- All navigation uses **relative paths** (works in `localhost/project` and `public_html/`).
- `admin/index.php` and `teacher/index.php` are placeholders that redirect to the main pages.

---

## What files/modules were added (Implemented)

### Core pages
- `index.php`
- `login.php`
- `logout.php`
- `dashboard.php`
- `generate_paper.php`

### Shared includes
- `includes/db_connect.php` (PDO connection)
- `includes/auth.php` (session/auth/role utilities)
- `includes/functions.php` (escaping + relative url helpers)
- `includes/header.php`, `includes/footer.php` (Bootstrap layout + SEO title/meta)

### Assets
- `assets/css/style.css` (basic UI polish)
- `assets/css/print.css` (A4 print layout)
- `assets/images/logo-placeholder.svg` (fallback logo)
- `assets/js/app.js` (reserved for future)

### Database
- `sql/schema.sql`

---

## What is left to build (Pending Work)

### 1) Super Admin: Manage Schools (Not built yet)
- Create school (name, logo, address)
- Auto-create a **school_admin** account when school is registered
- CRUD list/edit/delete schools

Suggested location:
- `/admin/` (e.g., `admin/schools.php`, `admin/create_school.php`)

### 2) School Admin: School Setup + Staff (Not built yet)
- Upload school logo (store in `assets/images/` or `uploads/`)
- Add/manage:
  - classes
  - subjects
  - syllabus chapters
  - questions bank
- Create staff (teachers)

Suggested location:
- `/school/`

### 3) Teacher: Better generator controls (Enhancement)
- Question distribution by **type** (mcq/short/long)
- Difficulty mix (easy/medium/hard)
- Avoid duplicates across sections / ensure exact marks target
- Paper templates (midterm/final/custom)

### 4) Security + Hardening (Recommended)
- Add an `uploads/` folder and restrict direct execution
- Add input validation + ownership checks everywhere (school_id scoping)
- Optionally add CSRF for non-GET actions (when admin modules are added)

---

## Setup Instructions

1. Ensure **Apache** + **MySQL** are running on your web server.
2. Open phpMyAdmin or your preferred MySQL client.
3. Import schema:
   - Import `sql/schema.sql` into database `papermaker`.
4. Configure database connection:
   - Update `includes/db_connect.php` with your database credentials.
5. Create your first user manually (since the installer was removed):
   - Create a `super_admin` user by inserting into `users` with a **bcrypt hash**.
   - Recommended: we will re-add a safe one-time installer page later.

---

## Note about removed files

These files were previously part of the scaffold but are **currently deleted in your workspace**:
- `install/setup.php` (one-time installer / demo data creator)
- `school/index.php` (school admin placeholder landing)

If you want, I can **re-create them** safely (and add a “delete this folder after use” warning).


