#!/bin/bash
# usage: ./run.sh   (creates/drops disposable twp_counts_parity_$$ only)
export TWP_DB=twp_counts_parity_$$
P=/opt/homebrew/opt/php@8.3/bin/php; cd "$(dirname "$0")"
M="mysql -uroot -N -e"
$M "SHOW DATABASES LIKE '$TWP_DB'" | grep -q . && { echo exists; exit 9; }
trap '$M "DROP DATABASE IF EXISTS $TWP_DB"; echo "absent check: [$($M "SHOW DATABASES LIKE \"$TWP_DB\"")]"' EXIT
$M "CREATE DATABASE $TWP_DB DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_unicode_520_ci"
mysql -uroot $TWP_DB -e "
CREATE TABLE wp_posts (ID bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_type varchar(20) NOT NULL DEFAULT 'post', post_status varchar(20) NOT NULL DEFAULT 'publish', post_name varchar(200) NOT NULL DEFAULT '', post_title text NOT NULL, KEY type_status_date (post_type,post_status)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_postmeta (meta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id bigint unsigned NOT NULL DEFAULT 0, meta_key varchar(255) DEFAULT NULL, meta_value longtext, KEY post_id (post_id), KEY meta_key (meta_key(191))) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;"
echo "== all fixtures"; $P IndexQueueCountsParity.php
for f in same_dup_status dup_status_conflict dup_lang_conflict dup_lang_read_then_de dup_translated_0_100 dup_stage_push_extract neg_translated neg_cold frac_translated_0.5 frac_retranslate_0.9 serialized_array_cold junk_1abc_retrans case_Done lang_trailing_space no_meta_at_all only_status removed_lang_fr setaside_archived read_row legacy_name_dup_page trash_row other_type; do
  echo "== $f + base"; ONLY=$f $P IndexQueueCountsParity.php | grep -v '^fixtures'
done
echo "== claims"; $P IndexQueueClaimMysql.php
echo "== casts"; mysql -uroot -N $TWP_DB -e "SELECT CAST('-5' AS UNSIGNED)>0, CAST('0.5' AS UNSIGNED), CAST('0.9' AS UNSIGNED), CAST('a:1:{i:0;i:1;}' AS UNSIGNED), CAST('1abc' AS UNSIGNED), 'Done'='done', 'de '='de'" 2>&1
php_casts=$($P -r 'var_dump((int)"-5">0,(int)"0.5",(int)"0.9",(int)"1abc");'); echo "$php_casts"
