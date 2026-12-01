#!/bin/bash
# EA-6 (P-01): four writer processes, 300 read-modify-write transactions each, against one SQLite file, under the
# old default (DEFERRED) and the new one (IMMEDIATE + WAL). 2026-12-01: DEFERRED failed 47-76% with "database is
# locked"; IMMEDIATE + WAL committed 1200 of 1200. Run from the repository root: bash scripts/ops/sqlite-contention.sh
for cfg in "DEFERRED delete" "DEFERRED wal" "IMMEDIATE wal"; do
  set -- $cfg; f="${TMPDIR:-/tmp}/ehail-contention-$1-$2.sqlite"; rm -f "$f"*
  php -r "\$p=new PDO('sqlite:$f');\$p->exec('create table c(id integer primary key, n integer)');\$p->exec('insert into c values (1,0)');"
  for w in 1 2 3 4; do php scripts/ops/sqlite-contention.php "$f" "$1" "$2" "$w" & done; wait
  echo "$1/$2 final n = $(php -r "echo (new PDO('sqlite:$f'))->query('select n from c')->fetchColumn();")"
done
