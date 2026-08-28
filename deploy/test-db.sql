-- Creates the database the test suite uses, separate from the dev database so
-- `php artisan test` can never wipe your seeded data.
--
--   docker exec -i mera-musafir-mysql mysql -uroot -proot < deploy/test-db.sql
--
-- CI doesn't need this: the workflow's mysql service creates the database from
-- its own MYSQL_DATABASE setting.

CREATE DATABASE IF NOT EXISTS mera_musafir_test
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

GRANT ALL PRIVILEGES ON mera_musafir_test.* TO 'mera_musafir'@'%';
FLUSH PRIVILEGES;
