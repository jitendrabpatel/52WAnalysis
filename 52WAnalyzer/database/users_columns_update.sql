-- Adds the two admin-created-user columns to the live `users` table. Safe to run once; keeps all existing users.
ALTER TABLE `users`
  ADD COLUMN `created_by_admin_id` BIGINT UNSIGNED NULL AFTER `current_device_token`,
  ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0 AFTER `created_by_admin_id`,
  ADD CONSTRAINT `users_created_by_admin_id_foreign` FOREIGN KEY (`created_by_admin_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

-- If you run this by hand, also record the migration so `php artisan migrate` does not try it again:
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_03_024114_add_admin_created_columns_to_users_table', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`;
