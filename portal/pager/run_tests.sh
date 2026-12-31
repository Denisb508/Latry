#!/bin/bash
set -euo pipefail

cd "$(dirname "$0")"

LAB="svxportal_pager_test_$(date +%Y%m%d%H%M%S)_$$"

mysql --no-defaults -u root -e "
CREATE DATABASE \`$LAB\` CHARACTER SET utf8mb4;
"

trap 'mysql --no-defaults -u root -e "DROP DATABASE \`$LAB\`;"' EXIT

for TABLE in app_users app_tokens app_user_controls \
             hidden_tg_permissions Talkgroup users app_groups app_group_members; do

    mysql --no-defaults -u root "$LAB" -e "
        CREATE TABLE \`$TABLE\` LIKE svxportal.\`$TABLE\`;
    "
done

mysql --no-defaults -u root "$LAB" < schema.sql
mysql --no-defaults -u root "$LAB" < schema_portal.sql
mysql --no-defaults -u root "$LAB" < schema_bridge.sql
mysql --no-defaults -u root "$LAB" < schema_bridge_outbox.sql

php test_pager.php "$LAB"

php test_bridge_outbox.php "$LAB"
