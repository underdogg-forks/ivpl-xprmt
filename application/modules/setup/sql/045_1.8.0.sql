-- Add a per-user authentication version. It goes up on every password change,
-- and a session with an older version ends on its next request.
ALTER TABLE `ip_users`
    ADD COLUMN `user_auth_version` INT(10) UNSIGNED NOT NULL DEFAULT 1;
