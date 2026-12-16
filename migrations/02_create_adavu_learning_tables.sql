-- Migration 02: Guided Adavu Learning, Teacher Criteria, Progress & Feedback System
-- Database: nritya_hub
-- Preserves all existing homework, homework_submissions, homework_reviews, ai_movement_analyses, and reference_videos tables.

CREATE TABLE IF NOT EXISTS `adavus` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `sequence_order` INT(11) NOT NULL,
  `slug` VARCHAR(80) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `description` TEXT NULL,
  `reference_id` INT(11) NULL,
  `min_stars_to_unlock` TINYINT(3) UNSIGNED NOT NULL DEFAULT 4,
  `is_active` TINYINT(1) NOT NULL DEFAULT 0,
  `activation_status` ENUM('DRAFT','AWAITING_REFERENCE','AWAITING_CRITERIA','ACTIVE','INACTIVE') NOT NULL DEFAULT 'DRAFT',
  `created_by` INT(11) NULL,
  `approved_by` INT(11) NULL,
  `approved_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_adavus_sequence` (`sequence_order`),
  UNIQUE KEY `uq_adavus_slug` (`slug`),
  KEY `idx_adavus_ref` (`reference_id`),
  KEY `idx_adavus_active_seq` (`is_active`, `sequence_order`),
  CONSTRAINT `fk_adavus_reference` FOREIGN KEY (`reference_id`) REFERENCES `reference_videos` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_adavus_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_adavus_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `adavu_steps` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `adavu_id` INT(11) NOT NULL,
  `step_number` INT(11) NOT NULL,
  `title` VARCHAR(150) NOT NULL,
  `instruction` TEXT NOT NULL,
  `sollukattu` VARCHAR(255) NULL,
  `ref_start_sec` DECIMAL(7,2) NULL,
  `ref_end_sec` DECIMAL(7,2) NULL,
  `practice_guidance` TEXT NULL,
  `created_by` INT(11) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_adavu_step` (`adavu_id`, `step_number`),
  CONSTRAINT `fk_adavu_steps_adavu` FOREIGN KEY (`adavu_id`) REFERENCES `adavus` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_adavu_steps_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `adavu_evaluation_criteria` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `adavu_id` INT(11) NOT NULL,
  `criterion_key` VARCHAR(64) NOT NULL,
  `criterion_name` VARCHAR(150) NOT NULL,
  `metric_unit` VARCHAR(32) NULL,
  `min_value` DECIMAL(8,3) NULL,
  `max_value` DECIMAL(8,3) NULL,
  `target_value` DECIMAL(8,3) NULL,
  `weight` DECIMAL(5,2) NOT NULL DEFAULT 1.00,
  `display_order` INT(11) NOT NULL DEFAULT 1,
  `positive_feedback` TEXT NOT NULL,
  `corrective_feedback` TEXT NOT NULL,
  `suggested_next_action` TEXT NULL,
  `uncertain_feedback` TEXT NULL,
  `approval_status` ENUM('PENDING','APPROVED','ARCHIVED') NOT NULL DEFAULT 'PENDING',
  `approved_by` INT(11) NULL,
  `approved_at` DATETIME NULL,
  `created_by` INT(11) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_adavu_criterion_key` (`adavu_id`, `criterion_key`),
  KEY `idx_aec_adavu_approval` (`adavu_id`, `approval_status`, `display_order`),
  CONSTRAINT `fk_aec_adavu` FOREIGN KEY (`adavu_id`) REFERENCES `adavus` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_aec_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_aec_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `student_adavu_progress` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `student_id` INT(11) NOT NULL,
  `adavu_id` INT(11) NOT NULL,
  `best_stars` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
  `latest_stars` TINYINT(3) UNSIGNED NULL,
  `attempts_count` INT(11) NOT NULL DEFAULT 0,
  `last_assessment_status` ENUM('NOT_STARTED','EVALUATED','UNCERTAIN','NEEDS_PRACTICE','UNLOCKED_NEXT') NOT NULL DEFAULT 'NOT_STARTED',
  `first_unlocked_at` DATETIME NULL,
  `mastered_at` DATETIME NULL,
  `last_practiced_at` DATETIME NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_student_adavu` (`student_id`, `adavu_id`),
  KEY `idx_sap_adavu` (`adavu_id`),
  CONSTRAINT `fk_sap_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sap_adavu` FOREIGN KEY (`adavu_id`) REFERENCES `adavus` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `adavu_practice_attempts` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `student_id` INT(11) NOT NULL,
  `adavu_id` INT(11) NOT NULL,
  `reference_id` INT(11) NULL,
  `attempt_number` INT(11) NOT NULL DEFAULT 1,
  `source_mode` ENUM('GUIDED_CAMERA','VIDEO_REVIEW','MANUAL_TEST') NOT NULL DEFAULT 'GUIDED_CAMERA',
  `assessment_status` ENUM('EVALUATED','UNCERTAIN','REJECTED_UNAPPROVED') NOT NULL,
  `stars_awarded` TINYINT(3) UNSIGNED NULL,
  `overall_score` DECIMAL(5,2) NULL,
  `detection_confidence` DECIMAL(5,3) NULL,
  `confidence_status` ENUM('HIGH','MEDIUM','LOW','UNCERTAIN') NOT NULL DEFAULT 'UNCERTAIN',
  `overall_feedback` TEXT NOT NULL,
  `suggested_next_action` TEXT NULL,
  `unlocked_next_adavu` TINYINT(1) NOT NULL DEFAULT 0,
  `raw_metrics_json` LONGTEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_apa_student_adavu_time` (`student_id`, `adavu_id`, `created_at`),
  KEY `idx_apa_reference` (`reference_id`),
  CONSTRAINT `fk_apa_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_apa_adavu` FOREIGN KEY (`adavu_id`) REFERENCES `adavus` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_apa_reference` FOREIGN KEY (`reference_id`) REFERENCES `reference_videos` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `adavu_attempt_criteria_results` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `attempt_id` INT(11) NOT NULL,
  `criterion_id` INT(11) NOT NULL,
  `criterion_name` VARCHAR(150) NOT NULL,
  `meets_criterion` TINYINT(1) NULL,
  `detection_status` ENUM('DETECTED','PARTIAL','UNCERTAIN') NOT NULL DEFAULT 'UNCERTAIN',
  `confidence_score` DECIMAL(5,3) NULL,
  `observed_value` DECIMAL(8,3) NULL,
  `feedback_type` ENUM('POSITIVE','CORRECTIVE','UNCERTAIN') NOT NULL,
  `feedback_comment` TEXT NOT NULL,
  `suggested_next_action` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_aacr_attempt` (`attempt_id`),
  KEY `idx_aacr_criterion` (`criterion_id`),
  CONSTRAINT `fk_aacr_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `adavu_practice_attempts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_aacr_criterion` FOREIGN KEY (`criterion_id`) REFERENCES `adavu_evaluation_criteria` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed initial Tatta Adavu catalogue entry ONLY when reference_videos ID 3 exists and is Active.
-- Kept in AWAITING_CRITERIA (is_active = 0) until teacher-approved criteria are explicitly added & approved.
INSERT INTO `adavus` (
  `sequence_order`,
  `slug`,
  `name`,
  `description`,
  `reference_id`,
  `min_stars_to_unlock`,
  `is_active`,
  `activation_status`,
  `created_by`
)
SELECT
  1,
  'tatta-adavu',
  'Tatta Adavu',
  NULLIF(TRIM(rv.description), ''),
  rv.id,
  4,
  0,
  'AWAITING_CRITERIA',
  rv.created_by
FROM `reference_videos` rv
WHERE rv.id = 3
  AND rv.status = 'Active'
  AND NOT EXISTS (SELECT 1 FROM `adavus` WHERE `slug` = 'tatta-adavu' OR `sequence_order` = 1);
