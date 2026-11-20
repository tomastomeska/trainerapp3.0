-- Back up the database before applying this migration.
-- Personal reminders are scoped to the logged-in coach or athlete.
CREATE TABLE IF NOT EXISTS diary_reminder_types (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(80) NOT NULL,
    icon_key VARCHAR(32) NOT NULL DEFAULT 'bell',
    sort_order INT NOT NULL DEFAULT 100,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_diary_reminder_type_name (name),
    KEY idx_diary_reminder_type_active_sort (is_active, sort_order, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS diary_reminders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_type ENUM('athlete','coach') NOT NULL,
    owner_id INT UNSIGNED NOT NULL,
    type_id INT UNSIGNED NULL,
    title VARCHAR(180) NOT NULL,
    remind_at DATETIME NOT NULL,
    repeat_daily TINYINT(1) NOT NULL DEFAULT 0,
    repeat_days TINYINT UNSIGNED NOT NULL DEFAULT 0,
    quantity VARCHAR(100) NULL,
    location VARCHAR(255) NULL,
    notes TEXT NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_diary_reminders_owner_schedule (owner_type, owner_id, remind_at),
    KEY idx_diary_reminders_type (type_id),
    CONSTRAINT fk_diary_reminders_type
        FOREIGN KEY (type_id) REFERENCES diary_reminder_types (id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO diary_reminder_types (name, icon_key, sort_order, is_active) VALUES
    ('Léky', 'capsules', 10, 1),
    ('Suplementy', 'seedling', 20, 1),
    ('Lékař', 'user-doctor', 30, 1),
    ('Trénink', 'dumbbell', 40, 1),
    ('Osobní', 'user', 50, 1),
    ('Ostatní', 'bell', 100, 1);
