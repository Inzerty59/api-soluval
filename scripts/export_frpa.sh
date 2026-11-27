#!/bin/bash
echo "$(date '+%Y-%m-%d %H:%M:%S') - Running app:export-frpa" >> /var/www/html/api-soluval/var/log/cron.log
docker exec -u www-data www-api bash -c "php bin/console app:export-frpa" >> /var/www/html/api-soluval/var/log/cron.log 2>&1
if [ $? -ne 0 ]; then
  echo "La tâche app:export-frpa a échoué le $(date '+%Y-%m-%d %H:%M:%S')" | mail -s "Echec cron app:export-frpa" dev.inzerty@groupevitaminet.com
fi
