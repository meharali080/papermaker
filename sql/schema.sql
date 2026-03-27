-- PaperMaker SaaS (v2 schema)
-- MySQL 8+ recommended. Charset: utf8mb4.

-- CREATE DATABASE IF NOT EXISTS `papermaker`
--   DEFAULT CHARACTER SET utf8mb4
--   DEFAULT COLLATE utf8mb4_unicode_ci;

-- USE `papermaker`;

SET FOREIGN_KEY_CHECKS=0;

DROP TABLE IF EXISTS `permissions`;
DROP TABLE IF EXISTS `school_question_banks`;
DROP TABLE IF EXISTS `question_banks`;
DROP TABLE IF EXISTS `questions`;
DROP TABLE IF EXISTS `paper_generations`;
DROP TABLE IF EXISTS `syllabus`;
DROP TABLE IF EXISTS `school_syllabus_patterns`;
DROP TABLE IF EXISTS `class_subjects`;
DROP TABLE IF EXISTS `subjects`;
DROP TABLE IF EXISTS `classes`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `schools`;
DROP TABLE IF EXISTS `global_units`;
DROP TABLE IF EXISTS `syllabus_pattern_subjects`;
DROP TABLE IF EXISTS `syllabus_pattern_classes`;
DROP TABLE IF EXISTS `syllabus_patterns`;
DROP TABLE IF EXISTS `global_class_subjects`;
DROP TABLE IF EXISTS `global_subjects`;
DROP TABLE IF EXISTS `global_classes`;
DROP TABLE IF EXISTS `series`;
DROP TABLE IF EXISTS `publishers`;

SET FOREIGN_KEY_CHECKS=1;

-- Schools (tenants)
CREATE TABLE `schools` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_name` VARCHAR(190) NOT NULL,
  `description` TEXT NULL,
  `phone` VARCHAR(50) NULL,
  `city` VARCHAR(120) NULL,
  `address` VARCHAR(255) NULL,
  `country` VARCHAR(120) NULL,

  -- New names (preferred)
  `school_logo` VARCHAR(255) NULL,
  `principal_name` VARCHAR(190) NULL,
  `principal_email` VARCHAR(190) NULL,
  `principal_signature_path` VARCHAR(255) NULL,

  -- Legacy (kept temporarily for backward compatibility)
  `logo` VARCHAR(255) NULL,

  -- Controls which question banks a school can use
  `question_bank_access` ENUM('global','own') NOT NULL DEFAULT 'global',

  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_principal_email` (`principal_email`),
  KEY `idx_schools_status` (`status`)
) ENGINE=InnoDB;

-- Publishers (global)
CREATE TABLE `publishers` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(190) NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_publisher_name` (`name`),
  KEY `idx_publisher_status` (`status`)
) ENGINE=InnoDB;

-- Series (global, belongs to a Publisher)
CREATE TABLE `series` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `publisher_id` INT UNSIGNED NOT NULL,
  `name` VARCHAR(190) NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_series_per_publisher` (`publisher_id`,`name`),
  KEY `idx_series_publisher` (`publisher_id`),
  KEY `idx_series_status` (`status`),
  CONSTRAINT `fk_series_publisher` FOREIGN KEY (`publisher_id`) REFERENCES `publishers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Users (super_admin can have NULL school_id)
CREATE TABLE `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(190) NOT NULL,
  `username` VARCHAR(190) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `role` ENUM('super_admin','school_admin','teacher') NOT NULL DEFAULT 'teacher',
  `school_id` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_username` (`username`),
  KEY `idx_users_role` (`role`),
  KEY `idx_users_school` (`school_id`),
  CONSTRAINT `fk_users_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Permissions: which school has access to which modules/tabs
CREATE TABLE `permissions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `module_key` VARCHAR(64) NOT NULL,
  `allowed` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_school_module` (`school_id`, `module_key`),
  KEY `idx_perm_school` (`school_id`),
  CONSTRAINT `fk_permissions_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Classes (per school)
CREATE TABLE `classes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `global_class_id` INT UNSIGNED NULL,
  `class_name` VARCHAR(120) NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_class_per_school` (`school_id`,`class_name`),
  KEY `idx_classes_school` (`school_id`),
  KEY `idx_classes_global` (`global_class_id`),
  CONSTRAINT `fk_classes_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Subjects (per school)
CREATE TABLE `subjects` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `global_subject_id` INT UNSIGNED NULL,
  `class_id` INT UNSIGNED NOT NULL,
  `publisher_id` INT UNSIGNED NULL,
  `series_id` INT UNSIGNED NULL,
  `subject_name` VARCHAR(120) NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  -- Prevent duplicates: Class + Subject Name + Publisher + Series (per school)
  UNIQUE KEY `uniq_subject_combo` (`school_id`,`class_id`,`publisher_id`,`series_id`,`subject_name`),
  KEY `idx_subjects_school` (`school_id`),
  KEY `idx_subjects_global` (`global_subject_id`),
  KEY `idx_subjects_class` (`class_id`),
  KEY `idx_subjects_publisher` (`publisher_id`),
  KEY `idx_subjects_series` (`series_id`),
  CONSTRAINT `fk_subjects_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_subjects_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_subjects_publisher` FOREIGN KEY (`publisher_id`) REFERENCES `publishers` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_subjects_series` FOREIGN KEY (`series_id`) REFERENCES `series` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Class ↔ Subject mapping (supports many-to-many)
CREATE TABLE `class_subjects` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `class_id` INT UNSIGNED NOT NULL,
  `subject_id` INT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_class_subject` (`school_id`,`class_id`,`subject_id`),
  KEY `idx_cs_school` (`school_id`),
  KEY `idx_cs_class` (`class_id`),
  KEY `idx_cs_subject` (`subject_id`),
  CONSTRAINT `fk_cs_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cs_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cs_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Chapters (kept as `syllabus` name to reduce code churn in v1)
CREATE TABLE `syllabus` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `class_id` INT UNSIGNED NOT NULL,
  `subject_id` INT UNSIGNED NOT NULL,
  `chapter_title` VARCHAR(190) NOT NULL,
  `chapter_no` INT UNSIGNED NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_chapter` (`school_id`,`class_id`,`subject_id`,`chapter_title`),
  KEY `idx_syllabus_school` (`school_id`),
  KEY `idx_syllabus_class` (`class_id`),
  KEY `idx_syllabus_subject` (`subject_id`),
  CONSTRAINT `fk_syllabus_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_syllabus_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_syllabus_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Global catalog (Super Admin templates)
CREATE TABLE `global_classes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_name` VARCHAR(120) NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_global_class` (`class_name`)
) ENGINE=InnoDB;

CREATE TABLE `global_subjects` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `publisher_id` INT UNSIGNED NOT NULL,
  `series_id` INT UNSIGNED NOT NULL,
  `subject_name` VARCHAR(120) NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_global_subject_combo` (`publisher_id`,`series_id`,`subject_name`),
  KEY `idx_gsub_publisher` (`publisher_id`),
  KEY `idx_gsub_series` (`series_id`),
  CONSTRAINT `fk_gsub_publisher` FOREIGN KEY (`publisher_id`) REFERENCES `publishers` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_gsub_series` FOREIGN KEY (`series_id`) REFERENCES `series` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Which global subject belongs to which global class
CREATE TABLE `global_class_subjects` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `global_class_id` INT UNSIGNED NOT NULL,
  `global_subject_id` INT UNSIGNED NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_gcs` (`global_class_id`,`global_subject_id`),
  KEY `idx_gcs_class` (`global_class_id`),
  KEY `idx_gcs_subject` (`global_subject_id`),
  CONSTRAINT `fk_gcs_class` FOREIGN KEY (`global_class_id`) REFERENCES `global_classes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_gcs_subject` FOREIGN KEY (`global_subject_id`) REFERENCES `global_subjects` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Syllabus patterns (board/year-specific structures managed by Super Admin)
CREATE TABLE `syllabus_patterns` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(190) NOT NULL,
  `board` VARCHAR(120) NULL,
  `year` VARCHAR(20) NULL,
  `description` TEXT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_syllabus_pattern_name` (`name`),
  KEY `idx_syllabus_pattern_status` (`status`)
) ENGINE=InnoDB;

-- Which syllabus patterns are available to which schools
CREATE TABLE `school_syllabus_patterns` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `pattern_id` INT UNSIGNED NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_school_pattern` (`school_id`,`pattern_id`),
  KEY `idx_ssp_school` (`school_id`),
  KEY `idx_ssp_pattern` (`pattern_id`),
  CONSTRAINT `fk_ssp_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ssp_pattern` FOREIGN KEY (`pattern_id`) REFERENCES `syllabus_patterns` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Which global classes belong to which syllabus pattern
CREATE TABLE `syllabus_pattern_classes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pattern_id` INT UNSIGNED NOT NULL,
  `global_class_id` INT UNSIGNED NOT NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pattern_class` (`pattern_id`,`global_class_id`),
  KEY `idx_spc_pattern` (`pattern_id`),
  KEY `idx_spc_class` (`global_class_id`),
  CONSTRAINT `fk_spc_pattern` FOREIGN KEY (`pattern_id`) REFERENCES `syllabus_patterns` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_spc_class` FOREIGN KEY (`global_class_id`) REFERENCES `global_classes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Which global subjects/syllabuses belong to which pattern + class
CREATE TABLE `syllabus_pattern_subjects` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `pattern_id` INT UNSIGNED NOT NULL,
  `global_class_id` INT UNSIGNED NOT NULL,
  `global_subject_id` INT UNSIGNED NOT NULL,
  `syllabus_name` VARCHAR(190) NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pattern_class_subject` (`pattern_id`,`global_class_id`,`global_subject_id`),
  KEY `idx_sps_pattern` (`pattern_id`),
  KEY `idx_sps_class` (`global_class_id`),
  KEY `idx_sps_subject` (`global_subject_id`),
  CONSTRAINT `fk_sps_pattern` FOREIGN KEY (`pattern_id`) REFERENCES `syllabus_patterns` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sps_class` FOREIGN KEY (`global_class_id`) REFERENCES `global_classes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sps_subject` FOREIGN KEY (`global_subject_id`) REFERENCES `global_subjects` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Global Units/Chapters (Super Admin manages units for global subjects)
-- Units are class-specific: same subject in different classes can have different units
CREATE TABLE `global_units` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `global_class_id` INT UNSIGNED NOT NULL,
  `global_subject_id` INT UNSIGNED NOT NULL,
  `syllabus_pattern_id` INT UNSIGNED NULL,
  `unit_title` VARCHAR(190) NOT NULL,
  `unit_no` INT UNSIGNED NULL,
  `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_global_unit` (`global_class_id`,`global_subject_id`,`unit_title`),
  KEY `idx_global_unit_class` (`global_class_id`),
  KEY `idx_global_unit_subject` (`global_subject_id`),
  KEY `idx_global_unit_pattern` (`syllabus_pattern_id`),
  KEY `idx_global_unit_status` (`status`),
  CONSTRAINT `fk_global_unit_class` FOREIGN KEY (`global_class_id`) REFERENCES `global_classes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_global_unit_subject` FOREIGN KEY (`global_subject_id`) REFERENCES `global_subjects` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_global_unit_pattern` FOREIGN KEY (`syllabus_pattern_id`) REFERENCES `syllabus_patterns` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Question banks
-- - Global banks: owner_school_id NULL, scope='global' (created/managed by super admin)
-- - School banks: owner_school_id = school.id, scope='school'
-- Schools can access many banks via school_question_banks (enables sharing).
CREATE TABLE `question_banks` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(190) NOT NULL,
  `scope` ENUM('global','school') NOT NULL DEFAULT 'school',
  `owner_school_id` INT UNSIGNED NULL,
  `created_by_user_id` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_qb_scope` (`scope`),
  KEY `idx_qb_owner` (`owner_school_id`),
  CONSTRAINT `fk_qb_owner_school` FOREIGN KEY (`owner_school_id`) REFERENCES `schools` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_qb_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Bank access mapping (many-to-many)
CREATE TABLE `school_question_banks` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `question_bank_id` INT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_school_bank` (`school_id`,`question_bank_id`),
  KEY `idx_sqb_school` (`school_id`),
  KEY `idx_sqb_bank` (`question_bank_id`),
  CONSTRAINT `fk_sqb_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sqb_bank` FOREIGN KEY (`question_bank_id`) REFERENCES `question_banks` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Questions (stored inside a question bank)
CREATE TABLE `questions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `question_bank_id` INT UNSIGNED NOT NULL,
  -- legacy tenant key (optional; keep for reporting/backwards compatibility)
  `school_id` INT UNSIGNED NULL,
  `class_id` INT UNSIGNED NOT NULL,
  `subject_id` INT UNSIGNED NOT NULL,
  `chapter_id` INT UNSIGNED NULL,
  -- For cross-school sharing: optional labels so schools with same names can reuse a shared bank
  `class_text` VARCHAR(120) NULL,
  `subject_text` VARCHAR(120) NULL,
  `chapter_text` VARCHAR(190) NULL,
  `question_text` TEXT NOT NULL,
  `question_text_urdu` TEXT NULL,
  `options_json` LONGTEXT NULL,
  `answer_key` VARCHAR(190) NULL,
  `marks` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `difficulty` ENUM('easy','medium','hard') NOT NULL DEFAULT 'easy',

  -- Question type: Expanded to support multiple types (MCQS, Blanks, True False, Short, Writing Skill, Story, Words Meaning, Describe Given Picture, Reading Comprehensions Paragraph, Essay, Singular Plural, Paragraph, Grammar, Long, etc.)
  `question_type` VARCHAR(50) NOT NULL DEFAULT 'Short',

  -- Legacy field (kept temporarily for backward compatibility with v1 code)
  `type` ENUM('mcq','short','long') NOT NULL DEFAULT 'short',

  `image_path` VARCHAR(255) NULL,
  `global_unit_id` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_questions_bank` (`question_bank_id`),
  KEY `idx_questions_school` (`school_id`),
  KEY `idx_questions_class` (`class_id`),
  KEY `idx_questions_subject` (`subject_id`),
  KEY `idx_questions_chapter` (`chapter_id`),
  KEY `idx_question_type` (`question_type`),
  KEY `idx_questions_global_unit` (`global_unit_id`),
  CONSTRAINT `fk_questions_bank` FOREIGN KEY (`question_bank_id`) REFERENCES `question_banks` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_questions_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_questions_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_questions_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_questions_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `syllabus` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_questions_global_unit` FOREIGN KEY (`global_unit_id`) REFERENCES `global_units` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Question types (configurable)
CREATE TABLE IF NOT EXISTS `question_types` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `label` VARCHAR(120) NOT NULL,
  `slug` VARCHAR(120) NOT NULL,
  `heading_en` VARCHAR(255) NULL,
  `heading_ur` VARCHAR(255) NULL,
  `instruction_en` TEXT NULL,
  `instruction_ur` TEXT NULL,
  `default_marks` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_qtype_slug` (`slug`)
) ENGINE=InnoDB;

-- Seed default question types
INSERT INTO `question_types` (`label`, `slug`, `default_marks`, `is_active`, `sort_order`) VALUES
('MCQS', 'mcqs', 1, 1, 10),
('Blanks', 'blanks', 1, 1, 20),
('True False', 'true_false', 1, 1, 30),
('Short', 'short', 2, 1, 40),
('Writing Skill', 'writing_skill', 5, 1, 50),
('Story', 'story', 5, 1, 60),
('Words Meaning', 'words_meaning', 1, 1, 70),
('Describe Given Picture', 'describe_picture', 3, 1, 80),
('Reading Comprehensions Paragraph', 'reading_paragraph', 5, 1, 90),
('Essay', 'essay', 8, 1, 100),
('Singular Plural', 'singular_plural', 1, 1, 110),
('Paragraph', 'paragraph', 5, 1, 120),
('Grammar', 'grammar', 1, 1, 130),
('Long', 'long', 5, 1, 140);

-- Paper generation logs (for dashboard stats + audit)
CREATE TABLE `paper_generations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `class_id` INT UNSIGNED NULL,
  `subject_id` INT UNSIGNED NULL,
  `syllabus_pattern_id` INT UNSIGNED NULL,
  `total_marks_requested` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_marks_generated` INT UNSIGNED NOT NULL DEFAULT 0,
  `question_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `mode` ENUM('manual','automatic') NOT NULL DEFAULT 'manual',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pg_school` (`school_id`),
  KEY `idx_pg_user` (`user_id`),
  KEY `idx_pg_class` (`class_id`),
  KEY `idx_pg_subject` (`subject_id`),
  KEY `idx_pg_pattern` (`syllabus_pattern_id`),
  KEY `idx_pg_created` (`created_at`),
  CONSTRAINT `fk_pg_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pg_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pg_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_pg_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_pg_pattern` FOREIGN KEY (`syllabus_pattern_id`) REFERENCES `syllabus_patterns` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Saved papers (read-only HTML snapshots of generated papers)
CREATE TABLE `saved_papers` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `generation_id` INT UNSIGNED NULL,
  `class_id` INT UNSIGNED NULL,
  `subject_id` INT UNSIGNED NULL,
  `title` VARCHAR(190) NOT NULL DEFAULT 'Manual Paper',
  `paper_html` LONGTEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_saved_school` (`school_id`),
  KEY `idx_saved_generation` (`generation_id`),
  KEY `idx_saved_class` (`class_id`),
  KEY `idx_saved_subject` (`subject_id`),
  CONSTRAINT `fk_saved_school` FOREIGN KEY (`school_id`) REFERENCES `schools` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_saved_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_saved_generation` FOREIGN KEY (`generation_id`) REFERENCES `paper_generations` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_saved_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_saved_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `contact_queries` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(190) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `phone` VARCHAR(50) NULL DEFAULT NULL,
  `message` TEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `read_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_contact_queries_read` (`read_at`),
  KEY `idx_contact_queries_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------
-- Seed (optional demo data)
-- -------------------------
-- Default password for seeded users is: admin123
-- IMPORTANT: change passwords immediately after first login.

SET @admin_hash = '$2y$10$7uFNzFqGrmN1/XAvI8E.wOcGP23HkltG/JR.iidVT8DmWheDAGhua';

-- 1) Super Admin
INSERT INTO `users` (`name`, `username`, `password`, `role`, `school_id`)
VALUES ('Super Admin', 'superadmin', @admin_hash, 'super_admin', NULL);

-- -- 2) Demo School (tenant) + demo users + minimal demo content
-- INSERT INTO `schools` (`school_name`, `logo`, `address`, `status`)
-- VALUES ('Demo School', NULL, 'Demo Address', 'active');
-- SET @demo_school_id = LAST_INSERT_ID();

-- INSERT INTO `users` (`name`, `username`, `password`, `role`, `school_id`)
-- VALUES ('Demo Admin', 'demo_admin', @admin_hash, 'school_admin', @demo_school_id);
-- SET @demo_admin_id = LAST_INSERT_ID();

-- INSERT INTO `users` (`name`, `username`, `password`, `role`, `school_id`)
-- VALUES ('Demo Teacher', 'demo_teacher', @admin_hash, 'teacher', @demo_school_id);
-- SET @demo_teacher_id = LAST_INSERT_ID();

-- -- Demo class + subject
-- INSERT INTO `classes` (`school_id`, `global_class_id`, `class_name`, `status`)
-- VALUES (@demo_school_id, NULL, 'Class 10', 'active');
-- SET @demo_class_id = LAST_INSERT_ID();

-- INSERT INTO `subjects` (`school_id`, `global_subject_id`, `class_id`, `publisher_id`, `series_id`, `subject_name`, `status`)
-- VALUES (@demo_school_id, NULL, @demo_class_id, NULL, NULL, 'Mathematics', 'active');
-- SET @demo_subject_id = LAST_INSERT_ID();

-- INSERT INTO `class_subjects` (`school_id`, `class_id`, `subject_id`)
-- VALUES (@demo_school_id, @demo_class_id, @demo_subject_id);

-- -- Demo question bank + access mapping
-- INSERT INTO `question_banks` (`name`, `scope`, `owner_school_id`, `created_by_user_id`)
-- VALUES ('Demo Bank', 'school', @demo_school_id, @demo_admin_id);
-- SET @demo_bank_id = LAST_INSERT_ID();

-- INSERT INTO `school_question_banks` (`school_id`, `question_bank_id`)
-- VALUES (@demo_school_id, @demo_bank_id);

-- -- Demo questions (no units required; units selection is optional)
-- INSERT INTO `questions`
--   (`question_bank_id`, `school_id`, `class_id`, `subject_id`, `chapter_id`, `class_text`, `subject_text`, `chapter_text`,
--    `question_text`, `marks`, `difficulty`, `question_type`, `type`)
-- VALUES
--   (@demo_bank_id, @demo_school_id, @demo_class_id, @demo_subject_id, NULL, 'Class 10', 'Mathematics', NULL, 'Solve for x: 2x + 5 = 17', 2, 'easy', 'Short', 'short'),
--   (@demo_bank_id, @demo_school_id, @demo_class_id, @demo_subject_id, NULL, 'Class 10', 'Mathematics', NULL, 'Factorize: x^2 - 9', 2, 'easy', 'Short', 'short'),
--   (@demo_bank_id, @demo_school_id, @demo_class_id, @demo_subject_id, NULL, 'Class 10', 'Mathematics', NULL, 'Prove: (a+b)^2 = a^2 + 2ab + b^2', 5, 'medium', 'Long', 'long'),
--   (@demo_bank_id, @demo_school_id, @demo_class_id, @demo_subject_id, NULL, 'Class 10', 'Mathematics', NULL, 'If y = 3x - 2, find y when x = 4.', 1, 'easy', 'Short', 'short'),
--   (@demo_bank_id, @demo_school_id, @demo_class_id, @demo_subject_id, NULL, 'Class 10', 'Mathematics', NULL, 'Simplify: (x^2y)(3xy^2)', 2, 'medium', 'Short', 'short');


