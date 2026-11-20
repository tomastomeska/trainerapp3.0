-- Run once on databases where sql/diary.sql was applied before icon support.
ALTER TABLE diary_reminder_types
    ADD COLUMN icon_key VARCHAR(32) NOT NULL DEFAULT 'bell' AFTER name;

UPDATE diary_reminder_types
SET icon_key = CASE name
    WHEN 'Léky' THEN 'capsules'
    WHEN 'Suplementy' THEN 'seedling'
    WHEN 'Lékař' THEN 'user-doctor'
    WHEN 'Trénink' THEN 'dumbbell'
    WHEN 'Osobní' THEN 'user'
    ELSE 'bell'
END;
