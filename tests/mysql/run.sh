#!/bin/bash
# usage: bash tests/mysql/run.sh   (creates and drops a disposable twp_counts_parity_$$ only)
# PHP, TWP_DB_HOST and MYSQL_PWD (read by the mysql client and the PHP checks) select the binary, host and root password.
export TWP_DB=twp_counts_parity_$$
P=${PHP:-php}; cd "$(dirname "$0")"
MYSQL="mysql -uroot -h ${TWP_DB_HOST:-localhost}"
M="$MYSQL -N -e"
$M "SHOW DATABASES LIKE '$TWP_DB'" | grep -q . && { echo exists; exit 9; }
trap '$M "DROP DATABASE IF EXISTS $TWP_DB"; echo "absent check: [$($M "SHOW DATABASES LIKE \"$TWP_DB\"")]"' EXIT
$M "CREATE DATABASE $TWP_DB DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_unicode_520_ci" || exit 2
$MYSQL $TWP_DB -e "
CREATE TABLE wp_posts (ID bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_type varchar(20) NOT NULL DEFAULT 'post', post_status varchar(20) NOT NULL DEFAULT 'publish', post_name varchar(200) NOT NULL DEFAULT '', post_title text NOT NULL, KEY type_status_date (post_type,post_status)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_postmeta (meta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id bigint unsigned NOT NULL DEFAULT 0, meta_key varchar(255) DEFAULT NULL, meta_value longtext, KEY post_id (post_id), KEY meta_key (meta_key(191))) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;" || exit 2
failed=0
echo "== all fixtures"; $P IndexQueueCountsParity.php || failed=1
for f in $(LIST=1 $P IndexQueueCountsParity.php); do
  echo "== $f + base"; ONLY=$f $P IndexQueueCountsParity.php | grep -v '^fixtures'; [ "${PIPESTATUS[0]}" = 0 ] || failed=1
done
echo "== claims"; $P IndexQueueClaimMysql.php || failed=1
echo "== casts"; $MYSQL -N $TWP_DB -e "SELECT CAST('-5' AS UNSIGNED)>0, CAST('0.5' AS UNSIGNED), CAST('0.9' AS UNSIGNED), CAST('a:1:{i:0;i:1;}' AS UNSIGNED), CAST('1abc' AS UNSIGNED), 'Done'='done', 'de '='de'" 2>&1
$P -r 'var_dump((int)"-5">0,(int)"0.5",(int)"0.9",(int)"1abc");'
[ "$failed" = 0 ] && echo "MYSQL CHECKS OK" || echo "MYSQL CHECKS FAILED"
exit $failed
