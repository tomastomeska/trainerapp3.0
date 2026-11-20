-- Run once after sql/diary.sql on databases where the diary tables already exist.
-- New installations already receive this column from sql/diary.sql.
ALTER TABLE diary_reminders
    ADD COLUMN repeat_daily TINYINT(1) NOT NULL DEFAULT 0 AFTER remind_at;
