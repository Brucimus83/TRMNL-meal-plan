#!/bin/sh
# Start the push scheduler (as www-data, so SQLite files keep the right owner),
# restarting it if it ever exits, then run Apache in the foreground.
(
  while true; do
    su www-data -s /bin/sh -c 'php /var/www/app/bin/scheduler.php'
    echo "scheduler exited; restarting in 10s" >&2
    sleep 10
  done
) &
exec apache2-foreground
