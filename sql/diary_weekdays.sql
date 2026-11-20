-- Run once after sql/diary_daily_repeat.sql on databases where diary tables already exist.
-- New installations already receive this column from sql/diary.sql.
ALTER TABLE diary_reminders
    ADD COLUMN repeat_days TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER repeat_daily;
