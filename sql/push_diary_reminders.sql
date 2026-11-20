-- Back up the database before applying this migration.
-- Run after the push calendar-reminder category migration.
ALTER TABLE push_notification_settings
    MODIFY category ENUM('messages','calendar','online_training','athlete','payments',
                         'surveys','info_channel','gallery','calendar_reminders','diary_reminders')
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;

ALTER TABLE push_delivery_queue
    MODIFY category ENUM('messages','calendar','online_training','athlete','payments',
                         'surveys','info_channel','gallery','calendar_reminders','diary_reminders')
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;
