-- 【草稿，未執行】v4 A 波：正式站 vm05 MariaDB（10.11.14，lower_case_table_names=1，unix_socket 外掛 ACTIVE，12/26 唯讀實查）
-- 帳號：www-data@localhost，只能從本機 unix socket 以 OS 使用者 www-data（php-fpm）登入，沒有密碼、程式裡也沒有密碼。
-- 權限：只給 A 波頁面要讀的表 SELECT；不給 Member 或任何會員表、不給寫入、不給整個資料庫。
-- 執行前先：SELECT user,host FROM mysql.user WHERE user='www-data';（12/26 實查＝不存在）
-- 執行後驗：SHOW GRANTS FOR 'www-data'@'localhost'; 以及 sudo -u www-data mariadb jackpu_main -e "SELECT COUNT(*) FROM cniv_book"（應 66）、
--           sudo -u www-data mariadb jackpu_main -e "SELECT COUNT(*) FROM Member"（應被拒）
-- 還原：DROP USER 'www-data'@'localhost';

CREATE USER IF NOT EXISTS 'www-data'@'localhost' IDENTIFIED VIA unix_socket;

-- 經文、經卷（聖經閱讀、單節、每日經文、legacy.php 換算 ID）
GRANT SELECT ON jackpu_main.chinesebible TO 'www-data'@'localhost';
GRANT SELECT ON jackpu_main.cniv_book    TO 'www-data'@'localhost';
-- 每日經文
GRANT SELECT ON jackpu_main.dailyverse   TO 'www-data'@'localhost';
-- 英文單節（本機公版：KJV／ERV＝englishbible、ASV、YLT、BBE、WEB）；只讀這幾欄，但 MariaDB 欄位級權限維護麻煩，表級 SELECT 即可（都是公開經文）
GRANT SELECT ON jackpu_main.englishbible TO 'www-data'@'localhost';
GRANT SELECT ON jackpu_main.asv          TO 'www-data'@'localhost';
GRANT SELECT ON jackpu_main.ylt          TO 'www-data'@'localhost';
GRANT SELECT ON jackpu_main.bbe          TO 'www-data'@'localhost';
GRANT SELECT ON jackpu_main.web          TO 'www-data'@'localhost';

-- 每個連線另有 SET SESSION max_statement_time=5（v4/inc/db.php），可再加帳號層上限：
-- ALTER USER 'www-data'@'localhost' WITH MAX_USER_CONNECTIONS 20;
