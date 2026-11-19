-- Back up the database first. Check the current category definitions before running.
-- Adds a dedicated preference for one-hour calendar reminders.
ALTER TABLE push_notification_settings
    MODIFY category ENUM('messages','calendar','online_training','athlete','payments',
                         'surveys','info_channel','gallery','calendar_reminders')
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;

ALTER TABLE push_delivery_queue
    MODIFY category ENUM('messages','calendar','online_training','athlete','payments',
                         'surveys','info_channel','gallery','calendar_reminders')
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;
